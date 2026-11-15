import test from 'node:test'
import assert from 'node:assert/strict'
import { createHmac } from 'node:crypto'
import { askAtlas } from '../src/askAtlas.js'

test('posts a signed JSON body to the internal ask endpoint and returns the JSON', async () => {
  let seen
  const fetch = async (url, init) => {
    seen = { url, init }
    return { ok: true, status: 200, json: async () => ({ answer: 'ok' }) }
  }
  const out = await askAtlas({ baseUrl: 'https://mis.example', secret: 's3', userId: 5, sessionId: 'sid', question: 'hi', fetch, now: () => 1_700_000_000_000 })

  assert.deepEqual(out, { answer: 'ok' })
  assert.equal(seen.url, 'https://mis.example/api/internal/dyna/voice/ask')
  const body = seen.init.body
  assert.deepEqual(JSON.parse(body), { user_id: 5, session_id: 'sid', question: 'hi' })
  const ts = seen.init.headers['X-Dyna-Timestamp']
  assert.equal(ts, '1700000000')
  assert.equal(seen.init.headers['X-Dyna-Signature'], createHmac('sha256', 's3').update(`${ts}.${body}`).digest('hex'))
})

test('turns a non-2xx response into a spoken-friendly error', async () => {
  const fetch = async () => ({ ok: false, status: 429, json: async () => ({ message: "You've reached today's limit." }) })
  const out = await askAtlas({ baseUrl: 'https://x', secret: 's', userId: 1, sessionId: 'a', question: 'q', fetch })
  assert.deepEqual(out, { error: "You've reached today's limit." })
})

test('turns a network failure into a generic error', async () => {
  const fetch = async () => { throw new Error('ECONNRESET') }
  const out = await askAtlas({ baseUrl: 'https://x', secret: 's', userId: 1, sessionId: 'a', question: 'q', fetch })
  assert.deepEqual(out, { error: "I couldn't reach Atlas just now." })
})
