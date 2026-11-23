import { test } from 'node:test'
import assert from 'node:assert/strict'
import { runChecks } from '../src/checks.js'

const NOW = new Date('2026-11-23T01:00:00.000Z')

const config = {
  baseUrl: 'https://mis.example.test',
  probeSecret: 's3cret',
  components: [
    { id: 'web', kind: 'http', path: '/health', expect: 200, tls: true },
    { id: 'signin', kind: 'http', path: '/login', expect: 200, probeKeys: ['database', 'redis'] },
    { id: 'realtime', kind: 'http', path: '/app/status', expect: 426 },
    { id: 'storage', kind: 'probe', probeKeys: ['storage'] },
  ],
}

// Fake dependencies. `routes` maps path -> response or Error.
function deps(routes = {}, over = {}) {
  const calls = []
  const base = {
    now: () => NOW,
    resolveDns: async () => ['1.2.3.4'],
    certExpiry: async () => new Date(NOW.getTime() + 90 * 86400000),
    fetch: async (url, opts = {}) => {
      calls.push({ url, opts })
      const path = new URL(url).pathname
      const r = routes[path]
      if (r instanceof Error) throw r
      return r ?? { status: 200, text: '{}' }
    },
  }
  return Object.assign(base, over, { calls })
}

const byId = (results, id) => results.find(r => r.id === id)
const goodProbe = { status: 200, text: JSON.stringify({ database: 'ok', redis: 'ok', queue: 'ok', storage: 'ok' }) }
const allOk = { '/health': { status: 200, text: '{"status":"ok"}' }, '/login': { status: 200, text: '' }, '/app/status': { status: 426, text: '' }, '/api/_probe': goodProbe }

test('200 on the expected path is ok and carries latency and timestamp', async () => {
  const r = byId(await runChecks(config, deps(allOk)), 'web')
  assert.equal(r.ok, true)
  assert.equal(typeof r.latencyMs, 'number')
  assert.equal(r.at, NOW.toISOString())
})

test('a non-expected status code such as 426 for Soketi is judged against its own expectation', async () => {
  const results = await runChecks(config, deps(allOk))
  assert.equal(byId(results, 'realtime').ok, true)
})

test('5xx and network timeout give ok:false with cause app', async () => {
  const r5 = await runChecks(config, deps({ ...allOk, '/health': { status: 502, text: '' } }))
  assert.equal(byId(r5, 'web').ok, false)
  assert.equal(byId(r5, 'web').cause, 'app')
  const rt = await runChecks(config, deps({ ...allOk, '/health': new Error('timeout') }))
  assert.equal(byId(rt, 'web').ok, false)
  assert.equal(byId(rt, 'web').cause, 'app')
})

test('403 or a Cloudflare challenge body is blocked, never a failure', async () => {
  const r403 = await runChecks(config, deps({ ...allOk, '/health': { status: 403, text: '' } }))
  assert.equal(byId(r403, 'web').blocked, true)
  assert.notEqual(byId(r403, 'web').ok, false)
  const rch = await runChecks(config, deps({ ...allOk, '/health': { status: 200, text: '<title>Just a moment...</title>' } }))
  assert.equal(byId(rch, 'web').blocked, true)
})

test('a blocked result records WHY: the HTTP status for a 403', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/health': { status: 403, text: '' } })), 'web')
  assert.equal(r.blocked, true)
  assert.equal(r.httpStatus, 403)
  assert.equal(r.reason, 'http-403')
})

test('a blocked result records WHY: a challenge page body', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/health': { status: 200, text: '<title>Just a moment...</title>' } })), 'web')
  assert.equal(r.reason, 'challenge-page')
  assert.equal(r.httpStatus, 200)
})

test('a Cloudflare mitigation header marks the request blocked even on a 200, and is recorded', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/health': { status: 200, text: '{}', mitigated: 'challenge' } })), 'web')
  assert.equal(r.blocked, true)
  assert.equal(r.reason, 'cf-mitigated:challenge')
})

test('a blocked result carries the Cloudflare Ray ID so DOST can look the request up', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/health': { status: 403, text: '', ray: '9a1b2c3d4e5f6071-NRT' } })), 'web')
  assert.equal(r.ray, '9a1b2c3d4e5f6071-NRT')
})

test('a blocked /api/_probe carries its Ray ID on the probe components', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/api/_probe': { status: 403, text: '', ray: 'aaaabbbbccccdddd-SIN' } })), 'storage')
  assert.equal(r.ray, 'aaaabbbbccccdddd-SIN')
})

test('a blocked /api/_probe is explained too, on the probe components', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/api/_probe': { status: 403, text: '' } })), 'storage')
  assert.equal(r.blocked, true)
  assert.equal(r.reason, 'probe-http-403')
})

test('a probe 404 (wrong or missing secret) is explained as a secret problem, not a WAF block', async () => {
  const r = byId(await runChecks(config, deps({ ...allOk, '/api/_probe': { status: 404, text: '' } })), 'storage')
  assert.equal(r.blocked, true)
  assert.equal(r.reason, 'probe-secret-rejected')
})

test('DNS failure marks every http component ok:false with cause dns and skips fetching', async () => {
  const d = deps(allOk, { resolveDns: async () => { throw new Error('ENOTFOUND') } })
  const results = await runChecks(config, d)
  for (const id of ['web', 'signin', 'realtime']) {
    assert.equal(byId(results, id).ok, false)
    assert.equal(byId(results, id).cause, 'dns')
  }
  assert.equal(d.calls.length, 0)
})

test('a certificate expiring in under 14 days degrades web only', async () => {
  const soon = new Date(NOW.getTime() + 10 * 86400000)
  const results = await runChecks(config, deps(allOk, { certExpiry: async () => soon }))
  assert.equal(byId(results, 'web').degraded, true)
  assert.notEqual(byId(results, 'signin').degraded, true)
})

test('probe database:fail fails only the components that depend on it', async () => {
  const bad = { status: 200, text: JSON.stringify({ database: 'fail', redis: 'ok', storage: 'ok' }) }
  const results = await runChecks(config, deps({ ...allOk, '/api/_probe': bad }))
  assert.equal(byId(results, 'signin').ok, false)
  assert.equal(byId(results, 'signin').cause, 'app')
  assert.equal(byId(results, 'web').ok, true)
  assert.equal(byId(results, 'storage').ok, true)
})

test('probe storage:fail fails the storage component', async () => {
  const bad = { status: 200, text: JSON.stringify({ database: 'ok', redis: 'ok', storage: 'fail' }) }
  const results = await runChecks(config, deps({ ...allOk, '/api/_probe': bad }))
  assert.equal(byId(results, 'storage').ok, false)
})

test('a 404 from /_probe (wrong or missing secret) makes probe components blocked, not down', async () => {
  const results = await runChecks(config, deps({ ...allOk, '/api/_probe': { status: 404, text: '' } }))
  assert.equal(byId(results, 'storage').blocked, true)
  assert.equal(byId(results, 'signin').ok, true)
})

test('a 5xx or a network error from /api/_probe means the app is unhealthy: probe components and dependents fail', async () => {
  for (const bad of [{ status: 503, text: '' }, new Error('timeout')]) {
    const results = await runChecks(config, deps({ ...allOk, '/api/_probe': bad }))
    assert.equal(byId(results, 'storage').ok, false)
    assert.equal(byId(results, 'storage').cause, 'app')
    assert.equal(byId(results, 'signin').ok, false)
    assert.equal(byId(results, 'web').ok, true)
  }
})

test('the http checks run concurrently so one hanging endpoint cannot starve the rest of the minute', async () => {
  let inflight = 0
  let peak = 0
  const d = deps(allOk, {
    fetch: async (url) => {
      inflight++
      peak = Math.max(peak, inflight)
      await new Promise(r => setTimeout(r, 15))
      inflight--
      const path = new URL(url).pathname
      return allOk[path] ?? { status: 200, text: '{}' }
    },
  })
  await runChecks(config, d)
  assert.ok(peak >= 3, `expected concurrent requests, saw a peak of ${peak}`)
})

test('every request carries the identification header so a single WAF rule can allow the prober', async () => {
  const d = deps(allOk)
  await runChecks(config, d)
  assert.ok(d.calls.length >= 4)
  for (const call of d.calls) assert.equal(call.opts.headers['X-Atlas-Probe'], 's3cret', call.url)
})

test('the probe request sends the secret header and the secret is never in a result', async () => {
  const d = deps(allOk)
  const results = await runChecks(config, d)
  const probeCall = d.calls.find(c => c.url.endsWith('/api/_probe'))
  assert.equal(probeCall.opts.headers['X-Atlas-Probe'], 's3cret')
  assert.equal(JSON.stringify(results).includes('s3cret'), false)
})
