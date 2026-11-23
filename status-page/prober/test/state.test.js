import { test } from 'node:test'
import assert from 'node:assert/strict'
import { evaluate, initialState } from '../src/state.js'

const T0 = '2026-11-23T01:00:00.000Z'
const T1 = '2026-11-23T01:01:00.000Z'
const T2 = '2026-11-23T01:02:00.000Z'

const ok = (at, latencyMs = 200) => ({ id: 'web', ok: true, latencyMs, at })
const fail = (at, extra = {}) => ({ id: 'web', ok: false, latencyMs: 0, at, ...extra })

test('one failed minute keeps the component operational', () => {
  const s = evaluate(initialState(T0), fail(T1))
  assert.equal(s.status, 'operational')
  assert.equal(s.consecutiveFails, 1)
})

test('two consecutive failed minutes give major_outage', () => {
  const s1 = evaluate(initialState(T0), fail(T1))
  const s2 = evaluate(s1, fail(T2))
  assert.equal(s2.status, 'major_outage')
  assert.equal(s2.consecutiveFails, 2)
  assert.equal(s2.since, T2)
})

test('a success resets consecutiveFails to 0 and restores operational', () => {
  const s1 = evaluate(initialState(T0), fail(T1))
  const s2 = evaluate(s1, ok(T2))
  assert.equal(s2.status, 'operational')
  assert.equal(s2.consecutiveFails, 0)
})

test('blocked result gives probe_blocked and never increments fails', () => {
  const s1 = evaluate(initialState(T0), { id: 'web', ok: null, blocked: true, latencyMs: 0, at: T1 })
  const s2 = evaluate(s1, { id: 'web', ok: null, blocked: true, latencyMs: 0, at: T2 })
  assert.equal(s2.status, 'probe_blocked')
  assert.equal(s2.consecutiveFails, 0)
})

test('cause is preserved on a confirmed outage', () => {
  const s1 = evaluate(initialState(T0), fail(T1, { cause: 'dns' }))
  const s2 = evaluate(s1, fail(T2, { cause: 'dns' }))
  assert.equal(s2.status, 'major_outage')
  assert.equal(s2.cause, 'dns')
})

test('a slow but successful result over the threshold gives degraded', () => {
  const s = evaluate(initialState(T0), ok(T1, 4001))
  assert.equal(s.status, 'degraded')
  assert.equal(s.consecutiveFails, 0)
})

test('an explicit degraded flag on a successful check gives degraded', () => {
  const s = evaluate(initialState(T0), { id: 'web', ok: true, degraded: true, latencyMs: 100, at: T1 })
  assert.equal(s.status, 'degraded')
})

test('status since only changes when the status changes', () => {
  const s1 = evaluate(initialState(T0), ok(T1))
  const s2 = evaluate(s1, ok(T2))
  assert.equal(s2.since, T0)
})
