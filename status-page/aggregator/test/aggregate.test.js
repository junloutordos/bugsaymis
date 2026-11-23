import { test } from 'node:test'
import assert from 'node:assert/strict'
import { runAggregation } from '../src/aggregate.js'

const NOW = new Date('2026-11-23T04:00:00.000Z') // 12:00 PHT, 2026-11-23
const components = [{ id: 'web', name: 'Atlas Web (MIS)', group: 'Core' }]

function fakeDeps(over = {}) {
  const written = { rollups: [], status: null }
  return {
    written,
    components,
    now: () => NOW,
    readStates: async () => ({ web: { status: 'operational' } }),
    readTodayMinutes: async () => [{ ts: '2026-11-23T00:00:00.000Z', status: 'up' }],
    readRollups: async () => [{ date: '2026-11-22', uptime: 99.5, state: 'down' }],
    readMaintenances: async () => [],
    readLatency: async () => [{ t: '2026-11-23T03:59:00.000Z', ms: 120 }],
    writeRollup: async (id, day) => { written.rollups.push({ id, day }) },
    putStatus: async (json) => { written.status = json },
    ...over,
  }
}

test('publishes status.json with 90 days, past days from rollups and today recomputed', async () => {
  const d = fakeDeps()
  await runAggregation(d)
  const web = d.written.status.components[0]
  assert.equal(web.days.length, 90)
  assert.equal(web.days.at(-1).date, '2026-11-23')
  assert.equal(web.days.at(-1).state, 'up')
  assert.deepEqual(web.days.find(x => x.date === '2026-11-22'), { date: '2026-11-22', uptime: 99.5, state: 'down' })
  assert.equal(web.status, 'operational')
  assert.equal(web.latency.length, 1)
})

test('writes today\'s rollup back so tomorrow can read it', async () => {
  const d = fakeDeps()
  await runAggregation(d)
  assert.equal(d.written.rollups.length, 1)
  assert.equal(d.written.rollups[0].id, 'web')
  assert.equal(d.written.rollups[0].day.date, '2026-11-23')
})

test('if reading fails the previous status.json is left alone (no write, error propagates)', async () => {
  const d = fakeDeps({ readStates: async () => { throw new Error('dynamo down') } })
  await assert.rejects(() => runAggregation(d), /dynamo down/)
  assert.equal(d.written.status, null)
})

test('a component with no state yet is reported operational with nodata days', async () => {
  const d = fakeDeps({ readStates: async () => ({}), readTodayMinutes: async () => [], readRollups: async () => [] })
  await runAggregation(d)
  const web = d.written.status.components[0]
  assert.equal(web.status, 'operational')
  assert.equal(web.days.at(-1).state, 'nodata')
})
