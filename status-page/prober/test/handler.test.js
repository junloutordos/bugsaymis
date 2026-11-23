import { test } from 'node:test'
import assert from 'node:assert/strict'
import { minuteStatus } from '../src/handler.js'

test('a single failed minute is recorded as up (held by the 2-minute rule)', () => {
  assert.equal(minuteStatus({ ok: false }, { status: 'operational' }), 'up')
})

test('a failed minute once the component is major_outage is down', () => {
  assert.equal(minuteStatus({ ok: false }, { status: 'major_outage' }), 'down')
})

test('blocked is recorded as blocked, never down', () => {
  assert.equal(minuteStatus({ ok: null, blocked: true }, { status: 'probe_blocked' }), 'blocked')
})

test('degraded flag or degraded state is recorded as degraded', () => {
  assert.equal(minuteStatus({ ok: true, degraded: true }, { status: 'degraded' }), 'degraded')
  assert.equal(minuteStatus({ ok: true }, { status: 'degraded' }), 'degraded')
  assert.equal(minuteStatus({ ok: true }, { status: 'operational' }), 'up')
})
