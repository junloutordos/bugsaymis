import { test } from 'node:test'
import assert from 'node:assert/strict'
import { buildBars, typeFamily } from '../../resources/js/Composables/leaveTimeline.js'

// Window: Fri 2026-12-18 .. Fri 2027-01-08 (22 days is enough for these cases)
const days = Array.from({ length: 22 }, (_, i) => new Date(Date.UTC(2026, 11, 18 + i)).toISOString().slice(0, 10))

test('a run of consecutive dates is one bar with its start column and span', () => {
  const bars = buildBars({ window_dates: ['2026-12-21', '2026-12-22', '2026-12-23'], recalled_dates: [] }, days)
  assert.deepEqual(bars, [{ start: 3, span: 3, recalled: false }])
})

test('a weekend between two leave dates does not split the bar', () => {
  const bars = buildBars({ window_dates: ['2026-12-18', '2026-12-21'], recalled_dates: [] }, days)
  assert.deepEqual(bars, [{ start: 0, span: 4, recalled: false }])
})

test('a gap of working days splits the bar', () => {
  const bars = buildBars({ window_dates: ['2026-12-21', '2026-12-23'], recalled_dates: [] }, days)
  assert.deepEqual(bars, [{ start: 3, span: 1, recalled: false }, { start: 5, span: 1, recalled: false }])
})

test('recalled dates become their own flagged segment next to the leave that stays', () => {
  const bars = buildBars({ window_dates: ['2026-12-21', '2026-12-23'], recalled_dates: ['2026-12-22'] }, days)
  assert.deepEqual(bars, [
    { start: 3, span: 1, recalled: false },
    { start: 4, span: 1, recalled: true },
    { start: 5, span: 1, recalled: false },
  ])
})

test('dates outside the window are ignored; a leave fully outside gives no bars', () => {
  assert.deepEqual(buildBars({ window_dates: ['2027-02-01'], recalled_dates: [] }, days), [])
  assert.deepEqual(buildBars({ window_dates: ['2026-12-10', '2026-12-18'], recalled_dates: [] }, days), [{ start: 0, span: 1, recalled: false }])
})

test('type families group vacation, sick and the rest', () => {
  assert.equal(typeFamily('VL'), 'vacation')
  assert.equal(typeFamily('FL'), 'vacation')
  assert.equal(typeFamily('SL'), 'sick')
  assert.equal(typeFamily('SL-VAWC'), 'sick')
  assert.equal(typeFamily('ML'), 'other')
  assert.equal(typeFamily(null), 'other')
})
