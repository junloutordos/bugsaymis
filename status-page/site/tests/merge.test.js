import { describe, it, expect } from 'vitest'
import { mergeFeed } from '../src/data/merge.js'

const NOW = new Date('2026-11-23T04:00:00.000Z')
const iso = (minutesAgo) => new Date(NOW.getTime() - minutesAgo * 60000).toISOString()

const comp = (id, status = 'operational') => ({ id, name: id, group: 'Core', status, uptime30: 100, uptime90: 100, days: [], latency: [] })
const status = (over = {}) => ({ generatedAt: iso(1), overall: 'operational', components: [comp('web'), comp('signin')], ...over })
const incident = (over = {}) => ({
  id: 'i1', title: 'Slow sign-in', status: 'investigating', impact: 'major', componentIds: ['signin'],
  startedAt: iso(30), resolvedAt: null, auto: false, updates: [{ status: 'investigating', body: 'Looking into it', at: iso(30) }], ...over,
})
const feed = (over = {}) => ({ generatedAt: iso(1), incidents: [], maintenances: [], ...over })

describe('mergeFeed', () => {
  it('is stale when status.json is older than 5 minutes', () => {
    expect(mergeFeed(status({ generatedAt: iso(6) }), feed(), null, NOW).stale).toBe(true)
    expect(mergeFeed(status({ generatedAt: iso(4) }), feed(), null, NOW).stale).toBe(false)
  })

  it('when stale, no component is shown as operational (no false green)', () => {
    const vm = mergeFeed(status({ generatedAt: iso(30) }), feed(), null, NOW)
    expect(vm.stale).toBe(true)
    expect(vm.components.every(c => c.status === 'probe_blocked')).toBe(true)
  })

  it('when stale, an active incident still shows its worse status', () => {
    const vm = mergeFeed(status({ generatedAt: iso(30) }), feed({ incidents: [incident({ impact: 'critical' })] }), null, NOW)
    expect(vm.components.find(c => c.id === 'signin').status).toBe('major_outage')
    expect(vm.components.find(c => c.id === 'web').status).toBe('probe_blocked')
  })

  it('still renders status when incidents.json is unreachable, and flags it', () => {
    const vm = mergeFeed(status(), null, null, NOW)
    expect(vm.components).toHaveLength(2)
    expect(vm.activeIncidents).toEqual([])
    expect(vm.incidentsUnavailable).toBe(true)
  })

  it('an unreachable status.json is treated as stale with no components', () => {
    const vm = mergeFeed(null, feed(), null, NOW)
    expect(vm.stale).toBe(true)
    expect(vm.components).toEqual([])
  })

  it('an active incident raises the displayed status of its components', () => {
    const vm = mergeFeed(status(), feed({ incidents: [incident({ impact: 'major' })] }), null, NOW)
    expect(vm.components.find(c => c.id === 'signin').status).toBe('partial_outage')
    expect(vm.components.find(c => c.id === 'web').status).toBe('operational')
    expect(vm.overall).toBe('partial_outage')
    expect(vm.activeIncidents).toHaveLength(1)
  })

  it('a resolved incident does not change statuses and is listed as past', () => {
    const resolved = incident({ status: 'resolved', resolvedAt: iso(10) })
    const vm = mergeFeed(status(), feed({ incidents: [resolved] }), null, NOW)
    expect(vm.overall).toBe('operational')
    expect(vm.pastIncidents).toHaveLength(1)
  })

  it('resolved incidents older than 14 days go to the archive list', () => {
    const old = incident({ id: 'old', status: 'resolved', startedAt: iso(20 * 1440), resolvedAt: iso(20 * 1440 - 60) })
    const vm = mergeFeed(status(), feed({ incidents: [old] }), null, NOW)
    expect(vm.pastIncidents).toHaveLength(0)
    expect(vm.archivedIncidents).toHaveLength(1)
  })

  it('a break-glass override becomes an active incident and lifts overall for major or critical', () => {
    const override = { message: 'MIS is down, we are on it', impact: 'critical', postedAt: iso(2), componentIds: [] }
    const vm = mergeFeed(status(), feed(), override, NOW)
    expect(vm.activeIncidents).toHaveLength(1)
    expect(vm.activeIncidents[0].title).toBe('MIS is down, we are on it')
    expect(vm.overall).toBe('major_outage')
  })

  it('a minor override only reaches degraded', () => {
    const override = { message: 'Slow', impact: 'minor', postedAt: iso(2), componentIds: [] }
    expect(mergeFeed(status(), feed(), override, NOW).overall).toBe('degraded')
  })

  it('an in-progress maintenance marks its operational components as maintenance', () => {
    const m = { id: 'm1', title: 'DB upgrade', body: '', componentIds: ['web'], startsAt: iso(10), endsAt: new Date(NOW.getTime() + 3600000).toISOString(), status: 'in_progress' }
    const vm = mergeFeed(status(), feed({ maintenances: [m] }), null, NOW)
    expect(vm.components.find(c => c.id === 'web').status).toBe('maintenance')
    expect(vm.maintenances).toHaveLength(1)
  })

  it('probe_blocked components never turn the overall banner red', () => {
    const vm = mergeFeed(status({ components: [comp('web', 'probe_blocked'), comp('signin')] }), feed(), null, NOW)
    expect(vm.overall).toBe('operational')
  })
})
