import test from 'node:test'
import assert from 'node:assert/strict'
import { createBuffer, sanitizeRequest, sanitizeClick, sanitizeJsError, statusFromInertia, isBenignError } from '../../resources/js/Utils/errors/activityBuffer.js'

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
  const b = createBuffer(20, () => 7)
  b.push({ t: 'offline' })
  b.push({ t: 'click', label: 'a' })
  b.drop((e) => e.t === 'offline')
  assert.deepEqual(b.snapshot(), [{ t: 'click', label: 'a', at: 7 }])
})

test('push stamps each event with the time it happened, keeping one that already has it', () => {
  const b = createBuffer(5, () => 1000)
  b.push({ t: 'click', label: 'a' })
  b.push({ t: 'click', label: 'b', at: 5 })
  assert.deepEqual(b.snapshot().map((e) => e.at), [1000, 5])
})

test('statusFromInertia reads the flashed server payload so a 403 is not recorded as a 500', () => {
  assert.equal(statusFromInertia({ flashed: { status: 403 }, errors: { _error: 'x' } }), 403)
  assert.equal(statusFromInertia({ flashed: { status: 429 } }), 429)
  assert.equal(statusFromInertia({ errors: { _error: 'Something went wrong' } }), 500)
  assert.equal(statusFromInertia({ errors: { start_date: ['bad'] } }), 422)
  assert.equal(statusFromInertia({}), 200)
})

test('isBenignError ignores browser noise that is not a fault in the page', () => {
  assert.equal(isBenignError('ResizeObserver loop completed with undelivered notifications.'), true)
  assert.equal(isBenignError(new Error('ResizeObserver loop limit exceeded')), true)
  assert.equal(isBenignError('Script error.'), true)
  assert.equal(isBenignError(new Error('x is not defined')), false)
  assert.equal(isBenignError(undefined), false)
})

test('sanitizeClick never reads the text of a rich-text editor', () => {
  const editor = { tagName: 'P', isContentEditable: true, getAttribute: () => null, textContent: 'my private draft about a student' }
  assert.equal(sanitizeClick(editor).label, 'editor')
  const inside = { tagName: 'SPAN', getAttribute: () => null, textContent: 'secret words', closest: (sel) => (sel.includes('contenteditable') ? {} : null) }
  assert.equal(sanitizeClick(inside).label, 'editor')
  assert.ok(!JSON.stringify([sanitizeClick(editor), sanitizeClick(inside)]).includes('secret'))
})
