import test from 'node:test'
import assert from 'node:assert/strict'
import { createBuffer, sanitizeRequest, sanitizeClick, sanitizeJsError } from '../../resources/js/Utils/errors/activityBuffer.js'

test('buffer keeps only the newest 20 events', () => {
  const b = createBuffer(20)
  for (let i = 0; i < 25; i++) b.push({ t: 'click', label: `c${i}` })
  const snap = b.snapshot()
  assert.equal(snap.length, 20)
  assert.equal(snap[0].label, 'c5')
  assert.equal(snap[19].label, 'c24')
})

test('snapshot is a copy: mutating it does not change the buffer', () => {
  const b = createBuffer(5)
  b.push({ t: 'click', label: 'a' })
  b.snapshot().pop()
  assert.equal(b.snapshot().length, 1)
})

test('sanitizeRequest strips the query string, drops the body and keeps only validation field names', () => {
  const evt = sanitizeRequest({
    method: 'post', url: 'https://mis.crc.pshs.edu.ph/hr/leave?token=abc&name=Juan', status: 422, ms: 123.7,
    requestId: 'req-1', data: { message: 'secret text', errors: { start_date: ['bad'], reason: ['bad'] } },
  })
  assert.deepEqual(evt, { t: 'request', method: 'POST', path: '/hr/leave', status: 422, ms: 124, requestId: 'req-1', fields: ['start_date', 'reason'] })
  assert.ok(!JSON.stringify(evt).includes('abc'))
  assert.ok(!JSON.stringify(evt).includes('secret'))
})

test('sanitizeRequest tolerates a network failure with no response', () => {
  const evt = sanitizeRequest({ method: 'get', url: '/x', status: 0, ms: 5 })
  assert.equal(evt.status, 0)
  assert.deepEqual(evt.fields, [])
  assert.equal(evt.requestId, null)
})

test('sanitizeClick uses the label and never an input value', () => {
  const input = { tagName: 'INPUT', value: 'my-secret-password', getAttribute: (n) => (n === 'aria-label' ? 'Password' : null), textContent: '' }
  const evt = sanitizeClick(input)
  assert.equal(evt.label, 'Password')
  assert.ok(!JSON.stringify(evt).includes('my-secret-password'))
})

test('sanitizeClick trims visible text to 60 characters and ignores inputs without a label', () => {
  const btn = { tagName: 'BUTTON', getAttribute: () => null, textContent: '   ' + 'x'.repeat(100) }
  assert.equal(sanitizeClick(btn).label.length, 60)
  const bare = { tagName: 'INPUT', value: 'abc', getAttribute: () => null, textContent: '' }
  assert.equal(sanitizeClick(bare).label, 'input')
})

test('sanitizeJsError caps the message at 200 characters', () => {
  assert.equal(sanitizeJsError(new Error('y'.repeat(500))).message.length, 200)
  assert.equal(sanitizeJsError('plain string').message, 'plain string')
  assert.equal(sanitizeJsError(undefined).t, 'js_error')
})

test('drop removes events matching a predicate (used to forget "offline" once back online)', () => {
  const b = createBuffer(20)
  b.push({ t: 'offline' })
  b.push({ t: 'click', label: 'a' })
  b.drop((e) => e.t === 'offline')
  assert.deepEqual(b.snapshot(), [{ t: 'click', label: 'a' }])
})
