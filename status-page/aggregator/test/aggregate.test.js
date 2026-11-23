import { test } from 'node:test'
import assert from 'node:assert/strict'
import { runAggregation } from '../src/aggregate.js'

const NOW = new Date('2026-11-23T04:00:00.000Z') // 12:00 PHT, 2026-11-23
const components = [{ id: 'web', name: 'Atlas Web (MIS)', group: 'Core' }]
const ago = (min) => new Date(NOW.getTime() - min * 60000).toISOString()

function fakeDeps(over = {}) {
  const written = { rollups: [], status: null }
  return {
    written,
    components,
    now: () => NOW,
    readStates: async () => ({ web: { status: 'operational', checkedAt: ago(1) } }),
    readTodayMinutes: async () => [{ ts: '2026-11-23T00:00:00.000Z', status: 'up' }],
    readRollups: async () => [{ date: '2026-11-22', uptime: 99.5, state: 'down' }],
    readMaintenances: async () => [],
    readLatency: async () => [{ t: '2026-11-23T03:59:00.000Z', ms: 120 }],
    writeRollup: async (id, day) => { written.rollups.push({ id, day }) },
    putStatus: async (json) => { written.status = json },
    ...over,
  }
}

test('publishes status.json with 90 days, past days from rollups and today recomputed', async () => {
  const d = fakeDeps()
  await runAggregation(d)
  const web = d.written.status.components[0]
  assert.equal(web.days.length, 90)
  assert.equal(web.days.at(-1).date, '2026-11-23')
  assert.equal(web.days.at(-1).state, 'up')
  assert.deepEqual(web.days.find(x => x.date === '2026-11-22'), { date: '2026-11-22', uptime: 99.5, state: 'down' })
  assert.equal(web.status, 'operational')
  assert.equal(web.latency.length, 1)
})

test('writes today\'s rollup back so tomorrow can read it', async () => {
  const d = fakeDeps()
  await runAggregation(d)
  assert.equal(d.written.rollups.length, 1)
  assert.equal(d.written.rollups[0].id, 'web')
  assert.equal(d.written.rollups[0].day.date, '2026-11-23')
})

test('if reading fails the previous status.json is left alone (no write, error propagates)', async () => {
  const d = fakeDeps({ readStates: async () => { throw new Error('dynamo down') } })
  await assert.rejects(() => runAggregation(d), /dynamo down/)
  assert.equal(d.written.status, null)
})

test('publishes feed.xml built from the incidents document', async () => {
  const fed = []
  const d = fakeDeps({
    readIncidents: async () => [{ id: '1', title: 'Slow', status: 'resolved', impact: 'minor', componentIds: [], startedAt: ago(60), resolvedAt: ago(30), auto: false, updates: [{ status: 'resolved', body: 'Fixed', at: ago(30) }] }],
    putFeed: async (xml) => { fed.push(xml) },
  })
  await runAggregation(d)
  assert.equal(fed.length, 1)
  assert.match(fed[0], /<entry>/)
  assert.match(fed[0], /Slow/)
})

test('no incidents document yet means no feed is written', async () => {
  const fed = []
  await runAggregation(fakeDeps({ readIncidents: async () => null, putFeed: async (x) => { fed.push(x) } }))
  assert.equal(fed.length, 0)
})

test('a feed failure never stops the status.json and rollups from being published', async () => {
  const d = fakeDeps({ readIncidents: async () => [], putFeed: async () => { throw new Error('s3 feed fail') } })
  await runAggregation(d)
  assert.ok(d.written.status)
  assert.equal(d.written.rollups.length, 1)
})

test('a component with no state yet is reported as unavailable (never operational) with nodata days', async () => {
  const d = fakeDeps({ readStates: async () => ({}), readTodayMinutes: async () => [], readRollups: async () => [] })
  await runAggregation(d)
  const web = d.written.status.components[0]
  assert.equal(web.status, 'probe_blocked')
  assert.equal(web.days.at(-1).state, 'nodata')
})

test('a state last checked more than 3 minutes ago is published as unavailable, not as its old status', async () => {
  const d = fakeDeps({ readStates: async () => ({ web: { status: 'operational', checkedAt: ago(10) } }) })
  await runAggregation(d)
  assert.equal(d.written.status.components[0].status, 'probe_blocked')
})

test('a fresh state keeps its status', async () => {
  const d = fakeDeps({ readStates: async () => ({ web: { status: 'major_outage', checkedAt: ago(2) } }) })
  await runAggregation(d)
  assert.equal(d.written.status.components[0].status, 'major_outage')
})

test('generatedAt is the OLDEST check time so the page can tell when the prober has stopped', async () => {
  const two = [{ id: 'web', name: 'Web', group: 'Core' }, { id: 'signin', name: 'Sign-in', group: 'Core' }]
  const d = fakeDeps({
    components: two,
    readStates: async () => ({ web: { status: 'operational', checkedAt: ago(1) }, signin: { status: 'operational', checkedAt: ago(9) } }),
    readRollups: async () => [],
  })
  await runAggregation(d)
  assert.equal(d.written.status.generatedAt, ago(9))
})

test('with no state at all generatedAt is now', async () => {
  const d = fakeDeps({ readStates: async () => ({}) })
  await runAggregation(d)
  assert.equal(d.written.status.generatedAt, NOW.toISOString())
})

test('a failing maintenance read never blocks status.json', async () => {
  const d = fakeDeps({ readMaintenances: async () => { throw new Error('AccessDenied') } })
  await runAggregation(d)
  assert.ok(d.written.status)
  assert.equal(d.written.rollups.length, 1)
})

test('maintenance only excludes minutes for the components it names (empty list means all)', async () => {
  const two = [{ id: 'web', name: 'Web', group: 'Core' }, { id: 'storage', name: 'Storage', group: 'Services' }]
  const down = Array.from({ length: 30 }, (_, i) => ({ ts: new Date(Date.parse('2026-11-23T01:00:00.000Z') + i * 60000).toISOString(), status: 'down' }))
  const window = { startsAt: '2026-11-23T00:00:00.000Z', endsAt: '2026-11-23T03:00:00.000Z', componentIds: ['storage'] }
  const d = fakeDeps({
    components: two,
    readStates: async () => ({ web: { status: 'operational', checkedAt: ago(1) }, storage: { status: 'operational', checkedAt: ago(1) } }),
    readTodayMinutes: async () => down,
    readMaintenances: async () => [window],
    readRollups: async () => [],
  })
  await runAggregation(d)
  const [web, storage] = d.written.status.components
  assert.equal(web.days.at(-1).state, 'down')
  assert.equal(storage.days.at(-1).state, 'maintenance')

  const all = fakeDeps({ components: two, readStates: d.readStates, readTodayMinutes: async () => down, readMaintenances: async () => [{ ...window, componentIds: [] }], readRollups: async () => [] })
  await runAggregation(all)
  assert.equal(all.written.status.components[0].days.at(-1).state, 'maintenance')
})
