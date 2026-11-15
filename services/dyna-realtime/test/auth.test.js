import test from 'node:test'
import assert from 'node:assert/strict'
import { createHmac } from 'node:crypto'
import { verifyToken } from '../src/auth.js'

const secret = 'test-secret'
const b64 = (b) => Buffer.from(b).toString('base64url')
const sign = (payload, key = secret) => {
  const body = b64(JSON.stringify(payload))
  return `${body}.${createHmac('sha256', key).update(body).digest('base64url')}`
}
const now = 1_800_000_000_000

test('accepts a valid token and returns the user and session', () => {
  const out = verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30 }), secret, now)
  assert.deepEqual(out, { userId: 7, sessionId: 'abc', exp: now / 1000 + 30, maxMinutes: undefined, voiceId: undefined })
})

test('returns the session time limit the administrator set, when the token carries one', () => {
  const out = verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30, mx: 12 }), secret, now)
  assert.equal(out.maxMinutes, 12)
  assert.equal(verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30 }), secret, now).maxMinutes, undefined)
})

test('rejects an expired token', () => {
  assert.throws(() => verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 - 1 }), secret, now), /expired/)
})

test('rejects a token signed with another key', () => {
  assert.throws(() => verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30 }, 'other'), secret, now), /signature/)
})

test('rejects a tampered payload', () => {
  const good = sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30 })
  const [, sig] = good.split('.')
  const forged = `${b64(JSON.stringify({ uid: 1, sid: 'abc', exp: now / 1000 + 30 }))}.${sig}`
  assert.throws(() => verifyToken(forged, secret, now), /signature/)
})

test('rejects malformed input', () => {
  for (const bad of ['', 'nodot', 'a.b.c', null, undefined]) assert.throws(() => verifyToken(bad, secret, now), /malformed|signature/)
})

test('returns the voice the token carries', () => {
  assert.equal(verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30, vc: 'tiffany' }), secret, now).voiceId, 'tiffany')
  assert.equal(verifyToken(sign({ uid: 7, sid: 'abc', exp: now / 1000 + 30, vc: 42 }), secret, now).voiceId, undefined)
})
