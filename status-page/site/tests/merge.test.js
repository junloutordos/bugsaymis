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

  it('only says incident details are missing while the service status itself is fresh', () => {
    expect(mergeFeed(status(), null, null, NOW).incidentsNotice).toBe(true)
    expect(mergeFeed(status({ generatedAt: iso(30) }), null, null, NOW).incidentsNotice).toBe(false)
    expect(mergeFeed(null, null, null, NOW).incidentsNotice).toBe(false)
    expect(mergeFeed(status(), feed(), null, NOW).incidentsNotice).toBe(false)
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

  it('maintenance state comes from the clock, not from the status frozen at publish time', () => {
    const published = { id: 'm1', title: 'DB upgrade', body: '', componentIds: ['web'], startsAt: iso(10), endsAt: new Date(NOW.getTime() + 3600000).toISOString(), status: 'scheduled' }
    const vm = mergeFeed(status(), feed({ maintenances: [published] }), null, NOW)
    expect(vm.maintenances[0].status).toBe('in_progress')
    expect(vm.components.find(c => c.id === 'web').status).toBe('maintenance')
  })

  it('a window that has already ended is dropped even if it was published as scheduled', () => {
    const ended = { id: 'm2', title: 'Old', body: '', componentIds: ['web'], startsAt: iso(300), endsAt: iso(60), status: 'scheduled' }
    const vm = mergeFeed(status(), feed({ maintenances: [ended] }), null, NOW)
    expect(vm.maintenances).toHaveLength(0)
    expect(vm.components.find(c => c.id === 'web').status).toBe('operational')
  })

  it('a future window stays scheduled and does not change any component', () => {
    const later = { id: 'm3', title: 'Later', body: '', componentIds: ['web'], startsAt: new Date(NOW.getTime() + 86400000).toISOString(), endsAt: new Date(NOW.getTime() + 90000000).toISOString(), status: 'in_progress' }
    const vm = mergeFeed(status(), feed({ maintenances: [later] }), null, NOW)
    expect(vm.maintenances[0].status).toBe('scheduled')
    expect(vm.components.find(c => c.id === 'web').status).toBe('operational')
  })

  it('planned maintenance overrides an outage on its components (planned work is not an incident)', () => {
    const m = { id: 'm4', title: 'DB upgrade', body: '', componentIds: ['web'], startsAt: iso(10), endsAt: new Date(NOW.getTime() + 3600000).toISOString(), status: 'in_progress' }
    const vm = mergeFeed(status({ components: [comp('web', 'major_outage'), comp('signin')] }), feed({ maintenances: [m] }), null, NOW)
    expect(vm.components.find(c => c.id === 'web').status).toBe('maintenance')
    expect(vm.overall).toBe('maintenance')
  })

  it('when every component is unavailable the overall status is unknown, never operational', () => {
    const vm = mergeFeed(status({ components: [comp('web', 'probe_blocked'), comp('signin', 'probe_blocked')] }), feed(), null, NOW)
    expect(vm.overall).toBe('unknown')
    expect(vm.blockedCount).toBe(2)
  })

  it('with no status data at all the overall status is unknown', () => {
    expect(mergeFeed(null, feed(), null, NOW).overall).toBe('unknown')
  })

  it('some unavailable components are counted so the banner cannot claim everything is checked', () => {
    const vm = mergeFeed(status({ components: [comp('web', 'probe_blocked'), comp('signin')] }), feed(), null, NOW)
    expect(vm.overall).toBe('operational')
    expect(vm.blockedCount).toBe(1)
  })

  it('a confirmed outage with no incident gets a live automatic incident', () => {
    const vm = mergeFeed(status({ components: [comp('web', 'major_outage'), comp('signin')] }), feed(), null, NOW)
    expect(vm.activeIncidents).toHaveLength(1)
    expect(vm.activeIncidents[0]).toMatchObject({ auto: true, title: 'web is unavailable', componentIds: ['web'], impact: 'major' })
  })

  it('no automatic incident when an active incident already covers that component', () => {
    const vm = mergeFeed(status({ components: [comp('web', 'major_outage')] }), feed({ incidents: [incident({ componentIds: ['web'] })] }), null, NOW)
    expect(vm.activeIncidents).toHaveLength(1)
    expect(vm.activeIncidents[0].auto).toBe(false)
  })

  it('no automatic incident for degraded or partial outages, for stale data, or during maintenance', () => {
    expect(mergeFeed(status({ components: [comp('web', 'degraded'), comp('signin', 'partial_outage')] }), feed(), null, NOW).activeIncidents).toHaveLength(0)
    expect(mergeFeed(status({ generatedAt: iso(30), components: [comp('web', 'major_outage')] }), feed(), null, NOW).activeIncidents).toHaveLength(0)
    const m = { id: 'm5', title: 'x', body: '', componentIds: ['web'], startsAt: iso(10), endsAt: new Date(NOW.getTime() + 3600000).toISOString(), status: 'in_progress' }
    expect(mergeFeed(status({ components: [comp('web', 'major_outage')] }), feed({ maintenances: [m] }), null, NOW).activeIncidents).toHaveLength(0)
  })

  it('probe_blocked components never turn the overall banner red', () => {
    const vm = mergeFeed(status({ components: [comp('web', 'probe_blocked'), comp('signin')] }), feed(), null, NOW)
    expect(vm.overall).toBe('operational')
  })
})
