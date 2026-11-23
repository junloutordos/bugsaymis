import { test } from 'node:test'
import assert from 'node:assert/strict'
import { buildDays, buildStatusJson, summarize } from '../src/uptime.js'

// Manila is UTC+8, so 2026-11-23T00:00 PHT == 2026-11-22T16:00Z
const NOW = new Date('2026-11-23T04:00:00.000Z') // 12:00 PHT on 2026-11-23

const minute = (iso, status) => ({ ts: iso, status })
const run = (startIso, count, status) =>
  Array.from({ length: count }, (_, i) => minute(new Date(Date.parse(startIso) + i * 60000).toISOString(), status))

const day = (days, date) => days.find(d => d.date === date)

test('returns exactly 90 days ending today in Asia/Manila', () => {
  const days = buildDays([], [], NOW)
  assert.equal(days.length, 90)
  assert.equal(days.at(-1).date, '2026-11-23')
  assert.equal(days[0].date, '2026-08-26')
})

test('a day with zero minutes is nodata with null uptime', () => {
  const days = buildDays([], [], NOW)
  assert.equal(day(days, '2026-11-22').state, 'nodata')
  assert.equal(day(days, '2026-11-22').uptime, null)
})

test('uptime is up minutes over counted minutes; down minutes make the day down', () => {
  const mins = [...run('2026-11-22T00:00:00.000Z', 90, 'up'), ...run('2026-11-22T01:30:00.000Z', 10, 'down')]
  const d = day(buildDays(mins, [], NOW), '2026-11-22')
  assert.equal(d.uptime, 90)
  assert.equal(d.state, 'down')
})

test('degraded minutes count as up but mark the day degraded', () => {
  const mins = [...run('2026-11-22T00:00:00.000Z', 50, 'up'), ...run('2026-11-22T00:50:00.000Z', 50, 'degraded')]
  const d = day(buildDays(mins, [], NOW), '2026-11-22')
  assert.equal(d.uptime, 100)
  assert.equal(d.state, 'degraded')
})

test('maintenance minutes are excluded from numerator and denominator', () => {
  const mins = [...run('2026-11-22T00:00:00.000Z', 50, 'up'), ...run('2026-11-22T00:50:00.000Z', 50, 'down')]
  const maint = [{ startsAt: '2026-11-22T00:50:00.000Z', endsAt: '2026-11-22T01:40:00.000Z' }]
  const d = day(buildDays(mins, maint, NOW), '2026-11-22')
  assert.equal(d.uptime, 100)
})

test('a day with only maintenance minutes is maintenance with null uptime', () => {
  const mins = run('2026-11-22T00:00:00.000Z', 30, 'down')
  const maint = [{ startsAt: '2026-11-22T00:00:00.000Z', endsAt: '2026-11-22T01:00:00.000Z' }]
  const d = day(buildDays(mins, maint, NOW), '2026-11-22')
  assert.equal(d.state, 'maintenance')
  assert.equal(d.uptime, null)
})

test('blocked minutes are no data, not downtime', () => {
  const mins = [...run('2026-11-22T00:00:00.000Z', 10, 'up'), ...run('2026-11-22T00:10:00.000Z', 10, 'blocked')]
  const d = day(buildDays(mins, [], NOW), '2026-11-22')
  assert.equal(d.uptime, 100)
  assert.equal(d.state, 'up')
})

test('Manila day boundary: 23:59 PHT and 00:00 PHT land on different days', () => {
  const mins = [minute('2026-11-22T15:59:00.000Z', 'up'), minute('2026-11-22T16:00:00.000Z', 'down')]
  const days = buildDays(mins, [], NOW)
  assert.equal(day(days, '2026-11-22').state, 'up')
  assert.equal(day(days, '2026-11-23').state, 'down')
})

test('summarize ignores nodata and maintenance days', () => {
  const days = [
    { date: 'a', uptime: 100, state: 'up' },
    { date: 'b', uptime: 98, state: 'down' },
    { date: 'c', uptime: null, state: 'nodata' },
    { date: 'd', uptime: null, state: 'maintenance' },
  ]
  assert.equal(summarize(days, 30), 99)
  assert.equal(summarize([{ date: 'x', uptime: null, state: 'nodata' }], 30), null)
})

test('overall is the worst component status and ignores probe_blocked', () => {
  const comp = (id, status) => ({ id, name: id, group: 'g', status, days: [], latency: [] })
  const sj = buildStatusJson(
    [comp('a', 'operational'), comp('b', 'major_outage'), comp('c', 'probe_blocked')],
    NOW,
  )
  assert.equal(sj.overall, 'major_outage')
  const sj2 = buildStatusJson([comp('a', 'operational'), comp('c', 'probe_blocked')], NOW)
  assert.equal(sj2.overall, 'operational')
  assert.equal(sj2.generatedAt, NOW.toISOString())
})

test('buildStatusJson uses an explicit generatedAt when given', () => {
  const sj = buildStatusJson([], NOW, { generatedAt: '2026-11-23T03:50:00.000Z' })
  assert.equal(sj.generatedAt, '2026-11-23T03:50:00.000Z')
})

test('overall is unknown, never operational, when no component could be checked', () => {
  const comp = (id, status) => ({ id, name: id, group: 'g', status, days: [], latency: [] })
  assert.equal(buildStatusJson([comp('a', 'probe_blocked'), comp('b', 'probe_blocked')], NOW).overall, 'unknown')
  assert.equal(buildStatusJson([], NOW).overall, 'unknown')
  assert.equal(buildStatusJson([comp('a', 'probe_blocked'), comp('b', 'operational')], NOW).overall, 'operational')
})
