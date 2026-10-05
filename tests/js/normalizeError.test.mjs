import test from 'node:test'
import assert from 'node:assert/strict'
import { normalizeError, isGloballyShown } from '../../resources/js/Utils/errors/normalizeError.js'

test('passes through a server payload', () => {
  const p = { status: 500, code: 'server_error', title: 't', message: 'm', fixes: ['a'], reference: 'ERR-1' }
  assert.equal(normalizeError({ response: { status: 500, data: p } }).reference, 'ERR-1')
})

test('network failure (no response) becomes a retryable offline payload', () => {
  const p = normalizeError({ message: 'Network Error', config: {} })
  assert.equal(p.code, 'network')
  assert.equal(p.status, 0)
  assert.ok(p.fixes.length > 0)
  assert.ok(p.reference.startsWith('ERR-'))
})

test('HTML body from a proxy (e.g. Cloudflare 502) does not leak markup', () => {
  const p = normalizeError({ response: { status: 502, data: '<html><body>bad gateway</body></html>' } })
  assert.equal(p.status, 502)
  assert.ok(!p.message.includes('<'))
})

test('legacy {message} body keeps its message', () => {
  const p = normalizeError({ response: { status: 422, data: { message: 'Only draft activities can be edited.' } } })
  assert.equal(p.message, 'Only draft activities can be edited.')
})

test('422 {errors} becomes fields summary', () => {
  const p = normalizeError({ response: { status: 422, data: { message: 'x', errors: { end_date: ['The end date must be after start.'], title: ['Required.'] } } } })
  assert.deepEqual(p.fields, { end_date: 'The end date must be after start.', title: 'Required.' })
  assert.equal(p.code, 'invalid')
})

test('Inertia errors bag becomes an invalid payload', () => {
  const p = normalizeError({ errors: { venue: 'Venue is required.' } })
  assert.equal(p.status, 422)
  assert.deepEqual(p.fields, { venue: 'Venue is required.' })
})


test('isGloballyShown limits Phase 1 to offline and server errors (callers own 4xx UI)', () => {
  assert.equal(isGloballyShown(0), true)
  assert.equal(isGloballyShown(500), true)
  assert.equal(isGloballyShown(502), true)
  assert.equal(isGloballyShown(403), false)
  assert.equal(isGloballyShown(404), false)
  assert.equal(isGloballyShown(429), false)
})

test('fallback replaces the generic message when the server sent none', () => {
  const p = normalizeError({ response: { status: 500, data: '<html>x</html>' } }, { fallback: 'Failed to save attendance.' })
  assert.equal(p.message, 'Failed to save attendance.')
})

test('fallback never overrides a server-provided message', () => {
  const p = normalizeError({ response: { status: 422, data: { message: 'Only draft activities can be edited.' } } }, { fallback: 'Failed.' })
  assert.equal(p.message, 'Only draft activities can be edited.')
})

test('fallback never overrides a full server payload', () => {
  const payload = { status: 500, code: 'server_error', title: 't', message: 'catalog', fixes: [], reference: 'ERR-9' }
  assert.equal(normalizeError({ response: { status: 500, data: payload } }, { fallback: 'x' }).message, 'catalog')
})
