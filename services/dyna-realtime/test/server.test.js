import test from 'node:test'
import assert from 'node:assert/strict'
import { createHmac } from 'node:crypto'
import { EventEmitter } from 'node:events'
import WebSocket from 'ws'
import { createGateway } from '../src/server.js'

const secret = 's3cret'
const token = (uid, sid = 'sid' + Math.random(), mx, vc) => {
  const body = Buffer.from(JSON.stringify({ uid, sid, exp: Math.floor(Date.now() / 1000) + 30, mx, vc })).toString('base64url')
  return `${body}.${createHmac('sha256', secret).update(body).digest('base64url')}`
}

class FakeNova extends EventEmitter {
  constructor() { super(); this.audio = []; this.interrupted = 0 }
  async start() {}
  audioIn(b) { this.audio.push(b) }
  toolResult() {}
  interrupt() { this.interrupted++ }
  async renew() {}
  async close() {}
}

async function boot(over = {}) {
  const novas = []
  const gateway = createGateway({
    secret, baseUrl: 'http://laravel.test', allowedOrigins: ['https://mis.example'], maxSessions: 2,
    novaFactory: () => { const n = new FakeNova(); novas.push(n); return n },
    askAtlas: async () => ({ answer: 'hi' }),
    ...over,
  })
  await new Promise((r) => gateway.server.listen(0, r))
  return { gateway, novas, port: gateway.server.address().port }
}
const open = (port, tok, origin = 'https://mis.example', path = '/ws') => new Promise((resolve) => {
  const ws = new WebSocket(`ws://localhost:${port}${path}?token=${tok}`, { headers: { Origin: origin } })
  const frames = []
  ws.on('message', (d, isBinary) => frames.push(isBinary ? d : d.toString()))
  ws.on('open', () => resolve({ ws, frames, status: 'open' }))
  ws.on('unexpected-response', (_req, res) => resolve({ ws, frames, status: res.statusCode }))
  ws.on('error', () => {})
})
const wait = (ms = 30) => new Promise((r) => setTimeout(r, ms))

test('health answers ok', async () => {
  const { gateway, port } = await boot()
  const res = await fetch(`http://localhost:${port}/health`)
  assert.equal(res.status, 200)
  gateway.close()
})

test('a valid token opens a session that starts listening and relays microphone audio to Nova', async () => {
  const { gateway, novas, port } = await boot()
  const c = await open(port, token(7))
  assert.equal(c.status, 'open')
  await wait()
  assert.deepEqual(JSON.parse(c.frames[0]), { type: 'state', state: 'listening' })

  c.ws.send(Buffer.from([1, 2, 3]))
  await wait()
  assert.deepEqual(novas[0].audio[0], Buffer.from([1, 2, 3]))
  c.ws.close()
  gateway.close()
})

test('a bad token is refused with 401', async () => {
  const { gateway, port } = await boot()
  assert.equal((await open(port, 'garbage')).status, 401)
  gateway.close()
})

test('a page from another origin is refused with 403', async () => {
  const { gateway, port } = await boot()
  assert.equal((await open(port, token(7), 'https://evil.example')).status, 403)
  gateway.close()
})

test('the interrupt message reaches Nova', async () => {
  const { gateway, novas, port } = await boot()
  const c = await open(port, token(7))
  c.ws.send(JSON.stringify({ type: 'interrupt' }))
  await wait()
  assert.equal(novas[0].interrupted, 1)
  c.ws.close()
  gateway.close()
})

test('a second session for the same person replaces the first', async () => {
  const { gateway, port } = await boot()
  const a = await open(port, token(7, 'one'))
  const closed = new Promise((r) => a.ws.on('close', r))
  const b = await open(port, token(7, 'two'))
  await closed
  assert.equal(b.ws.readyState, WebSocket.OPEN)
  b.ws.close()
  gateway.close()
})

test('the gateway refuses new sessions when it is full', async () => {
  const { gateway, port } = await boot({ maxSessions: 1 })
  const a = await open(port, token(1))
  assert.equal((await open(port, token(2))).status, 503)
  a.ws.close()
  gateway.close()
})

test('the public path /dyna-ws works too, so the load balancer can forward it unchanged', async () => {
  const { gateway, port } = await boot()
  const c = await open(port, token(7), 'https://mis.example', '/dyna-ws')
  assert.equal(c.status, 'open')
  c.ws.close()
  gateway.close()
})

test('a malformed or oversized frame closes only that session and the gateway keeps running', async () => {
  const { gateway, port } = await boot()
  const bad = await open(port, token(1))
  const good = await open(port, token(2))
  const closed = new Promise((r) => bad.ws.on('close', r))

  bad.ws.send(Buffer.alloc(200_000)) // far larger than any audio frame
  await closed

  assert.equal(good.ws.readyState, WebSocket.OPEN)
  assert.equal((await fetch(`http://localhost:${port}/health`)).status, 200)
  good.ws.close()
  gateway.close()
})

test('a token can start only one session, so a copied token is useless', async () => {
  const { gateway, port } = await boot()
  const tok = token(7, 'one-time')
  const first = await open(port, tok)
  assert.equal(first.status, 'open')
  first.ws.close()
  await wait()
  assert.equal((await open(port, tok)).status, 401)
  gateway.close()
})

test('the administrator session limit in the token ends the session on time', async () => {
  const { gateway, port } = await boot({ maxMs: 60_000 })
  const c = await open(port, token(7, 'limited', 0.0005)) // 0.0005 min = 30 ms
  const closed = await new Promise((r) => c.ws.on('close', (code, reason) => r(reason.toString())))
  assert.equal(closed, 'max_duration')
  gateway.close()
})

test('the gateway pings idle connections so the load balancer does not drop them', async () => {
  const { gateway, port } = await boot({ pingMs: 30 })
  const c = await open(port, token(7))
  let pings = 0
  c.ws.on('ping', () => { pings++ })
  await wait(120)
  assert.ok(pings >= 2, `expected pings, got ${pings}`)
  c.ws.close()
  gateway.close()
})

test('a connection that stops answering pings is closed', async () => {
  const { gateway, port } = await boot({ pingMs: 30 })
  const ws = new WebSocket(`ws://localhost:${port}/ws?token=${token(8)}`, { headers: { Origin: 'https://mis.example' }, autoPong: false })
  await new Promise((r) => ws.on('open', r))
  const closed = new Promise((r) => ws.on('close', r))
  await Promise.race([closed, wait(400).then(() => { throw new Error('connection was not closed') })])
  gateway.close()
})

test('the session speaks with the voice in the token, and falls back to the default for an unknown one', async () => {
  const seen = []
  const { gateway, port } = await boot({
    voiceId: 'tiffany', maxSessions: 5,
    novaFactory: (voiceId) => { seen.push(voiceId); return new FakeNova() },
  })
  const clients = [
    await open(port, token(1, undefined, undefined, 'amy')),
    await open(port, token(2, undefined, undefined, 'not-a-voice')),
    await open(port, token(3)),
  ]
  await wait()
  assert.deepEqual(seen, ['amy', 'tiffany', 'tiffany'])
  clients.forEach((c) => c.ws.close())
  gateway.close()
})
