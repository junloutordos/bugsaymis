import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import UptimeBar from '../src/components/UptimeBar.vue'
import StatusBanner from '../src/components/StatusBanner.vue'
import IncidentCard from '../src/components/IncidentCard.vue'
import StaleNotice from '../src/components/StaleNotice.vue'
import ArchiveList from '../src/components/ArchiveList.vue'
import ComponentList from '../src/components/ComponentList.vue'

const days = Array.from({ length: 90 }, (_, i) => ({
  date: new Date(Date.UTC(2026, 7, 26 + i)).toISOString().slice(0, 10),
  uptime: i === 89 ? 98.2 : 100,
  state: i === 89 ? 'down' : 'up',
}))

describe('UptimeBar', () => {
  it('renders 90 segments, each labelled with its date, state and uptime', () => {
    const w = mount(UptimeBar, { props: { days } })
    const segs = w.findAll('li')
    expect(segs).toHaveLength(90)
    const last = segs[89].attributes('aria-label')
    expect(last).toContain('Nov 23, 2026')
    expect(last).toContain('98.2%')
    expect(last.toLowerCase()).toContain('outage')
  })

  it('labels nodata and maintenance days in words, not just color', () => {
    const w = mount(UptimeBar, { props: { days: [
      { date: '2026-11-20', uptime: null, state: 'nodata' },
      { date: '2026-11-21', uptime: null, state: 'maintenance' },
    ] } })
    const labels = w.findAll('li').map(l => l.attributes('aria-label').toLowerCase())
    expect(labels[0]).toContain('no data')
    expect(labels[1]).toContain('maintenance')
  })
})

describe('StatusBanner', () => {
  it('states the overall status as a sentence', () => {
    expect(mount(StatusBanner, { props: { overall: 'operational', stale: false, generatedAt: '2026-11-23T04:00:00.000Z' } }).text())
      .toContain('Atlas is running normally')
    expect(mount(StatusBanner, { props: { overall: 'major_outage', stale: false, generatedAt: '2026-11-23T04:00:00.000Z' } }).text())
      .toContain('Atlas is currently unavailable')
  })

  it('never claims everything is fine when the data is stale', () => {
    const t = mount(StatusBanner, { props: { overall: 'operational', stale: true, generatedAt: '2026-11-23T04:00:00.000Z' } }).text()
    expect(t).not.toContain('running normally')
    expect(t).toContain('may be out of date')
  })

  it('unknown status is neutral and never says everything is fine', () => {
    const t = mount(StatusBanner, { props: { overall: 'unknown', stale: false, generatedAt: '2026-11-23T04:00:00.000Z' } }).text()
    expect(t).toContain("We can't confirm the current status")
    expect(t).not.toContain('running normally')
    expect(t).not.toContain('operational')
  })

  it('when some services cannot be checked it does not claim every service is operational', () => {
    const t = mount(StatusBanner, { props: { overall: 'operational', stale: false, generatedAt: '2026-11-23T04:00:00.000Z', blockedCount: 2 } }).text()
    expect(t).not.toContain('Every service is operational')
    expect(t).not.toContain('running normally')
    expect(t).toContain("can't be checked")
  })

  it('shows the update time in Philippine time', () => {
    const t = mount(StatusBanner, { props: { overall: 'operational', stale: false, generatedAt: '2026-11-23T04:00:00.000Z' } }).text()
    expect(t).toContain('12:00')
    expect(t).toContain('PHT')
  })
})

describe('IncidentCard', () => {
  const incident = {
    id: 'i1', title: 'Slow <b>sign-in</b>', status: 'investigating', impact: 'major', componentIds: ['signin'],
    startedAt: '2026-11-23T03:00:00.000Z', resolvedAt: null, auto: false,
    updates: [{ status: 'investigating', body: '<script>alert(1)</script> we are looking', at: '2026-11-23T03:00:00.000Z' }],
  }

  it('renders incident text as plain text, never as HTML', () => {
    const w = mount(IncidentCard, { props: { incident, componentNames: { signin: 'Sign-in' } } })
    expect(w.find('script').exists()).toBe(false)
    expect(w.find('b').exists()).toBe(false)
    expect(w.text()).toContain('<script>alert(1)</script> we are looking')
    expect(w.text()).toContain('Sign-in')
  })
})

describe('ArchiveList', () => {
  const old = (n) => ({
    id: `o${n}`, title: `Old incident ${n}`, status: 'resolved', impact: 'minor', componentIds: [],
    startedAt: '2026-10-01T03:00:00.000Z', resolvedAt: '2026-10-01T04:00:00.000Z', auto: false,
    updates: [{ status: 'resolved', body: 'Done.', at: '2026-10-01T04:00:00.000Z' }],
  })

  it('renders nothing when there are no older incidents', () => {
    expect(mount(ArchiveList, { props: { incidents: [] } }).find('details').exists()).toBe(false)
  })

  it('collapses older incidents behind a summary that shows the count', () => {
    const w = mount(ArchiveList, { props: { incidents: [old(1), old(2)] } })
    expect(w.find('details').exists()).toBe(true)
    expect(w.find('summary').text()).toContain('Older incidents (2)')
    expect(w.find('details').attributes('open')).toBeUndefined()
    expect(w.text()).toContain('Old incident 1')
  })
})

describe('StaleNotice', () => {
  it('tells people the data may be out of date and when it was last updated', () => {
    const t = mount(StaleNotice, { props: { generatedAt: '2026-11-23T03:50:00.000Z' } }).text()
    expect(t).toContain('may be out of date')
    expect(t).toContain('11:50')
  })

  it('copes with no data at all', () => {
    expect(mount(StaleNotice, { props: { generatedAt: null } }).text()).toContain('may be out of date')
  })
})

describe('ComponentList', () => {
  const components = [
    { id: 'web', name: 'Atlas Web (MIS)', group: 'Core', status: 'operational', uptime30: 100, uptime90: 99.98, days, latency: [] },
    { id: 'storage', name: 'File storage', group: 'Services', status: 'partial_outage', uptime30: 97.1, uptime90: 99.1, days, latency: [] },
  ]

  it('groups components, shows status in words and uptime with two decimals', () => {
    const t = mount(ComponentList, { props: { components } }).text()
    expect(t).toContain('Core')
    expect(t).toContain('Services')
    expect(t).toContain('Operational')
    expect(t).toContain('Partial outage')
    expect(t).toContain('99.98%')
  })

  const oneDay = days.map((d, i) => (i === 89 ? { ...d, uptime: 100, state: 'up' } : { ...d, uptime: null, state: 'nodata' }))

  it('does not imply 90 days of history when only some days have data: says "since" the first day', () => {
    const young = [{ ...components[0], uptime30: 100, uptime90: 100, days: oneDay }]
    const t = mount(ComponentList, { props: { components: young } }).text()
    expect(t).toContain('100% uptime since Nov 23')
    expect(t).not.toMatch(/100% uptime(?! since)/)
  })

  it('keeps the plain "uptime" wording once a full 90 days of data exist', () => {
    const t = mount(ComponentList, { props: { components } }).text()
    expect(t).toContain('99.98% uptime')
    expect(t).not.toContain('since')
  })

  it('in the expanded detail, shows one "Since" row instead of claiming 30 and 90 days for a young service', async () => {
    const young = [{ ...components[0], uptime30: 100, uptime90: 100, days: oneDay }]
    const w = mount(ComponentList, { props: { components: young } })
    await w.find('button').trigger('click')
    const t = w.text()
    expect(t).toContain('Since Nov 23')
    expect(t).not.toContain('Last 30 days')
    expect(t).not.toContain('Last 90 days')
  })

  it('shows both 30 and 90 day rows when there is enough history', async () => {
    const w = mount(ComponentList, { props: { components } })
    await w.find('button').trigger('click')
    expect(w.text()).toContain('Last 30 days')
    expect(w.text()).toContain('Last 90 days')
  })

  it('says "No uptime data yet" instead of the garbled "No data uptime"', () => {
    const noData = [{ ...components[0], uptime90: null }]
    const t = mount(ComponentList, { props: { components: noData } }).text()
    expect(t).toContain('No uptime data yet')
    expect(t).not.toContain('No data uptime')
  })

  it('shows no percentage at all when there is no data', () => {
    const empty = days.map(d => ({ ...d, uptime: null, state: 'nodata' }))
    const noData = [{ ...components[0], uptime30: null, uptime90: null, days: empty }]
    expect(mount(ComponentList, { props: { components: noData } }).text()).not.toMatch(/\d%/)
  })
})
