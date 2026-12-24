import test from 'node:test'
import assert from 'node:assert/strict'
import { countdownParts } from '../../resources/js/Utils/holidayCountdown.mjs'

const text = (ms) => countdownParts(ms)?.map((p) => `${p.value} ${p.label}`).join(' ') ?? null
const MIN = 60000

test('shows days, hours and minutes, dropping leading zeros', () => {
  assert.equal(text((3 * 1440 + 5 * 60 + 42) * MIN), '3 days 5 hours 42 minutes')
  assert.equal(text(1441 * MIN), '1 day 0 hours 1 minute')
  assert.equal(text(61 * MIN), '1 hour 1 minute')
})

test('counts the last minute in seconds and then stops', () => {
  assert.equal(text(MIN), '1 minute')
  assert.equal(text(59500), '60 seconds')
  assert.equal(text(900), '1 second')
  assert.equal(text(0), null)
  assert.equal(text(-5), null)
})
