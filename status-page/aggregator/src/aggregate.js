import { buildDays, buildStatusJson } from './uptime.js'
import { buildAtom } from './feed.js'

const STATE_FRESH_MS = 3 * 60 * 1000
const manilaToday = (now) => new Date(now.getTime() + 8 * 3600 * 1000).toISOString().slice(0, 10)

// All I/O is injected. Any read failure throws BEFORE putStatus, so the previously
// published status.json stays in place (the page then shows its stale banner).
export async function runAggregation(deps) {
  const now = deps.now()
  const today = manilaToday(now)

  const states = await deps.readStates()

  // Maintenance only refines uptime; failing to read it must never stop status.json from being published.
  let maintenances = []
  try {
    maintenances = await deps.readMaintenances()
  } catch (e) {
    console.error('Maintenance windows not applied:', e.message)
  }

  const components = []
  const todayRollups = []
  const checkedAts = []
  for (const c of deps.components) {
    const [minutes, rollups, latency] = await Promise.all([
      deps.readTodayMinutes(c.id, today),
      deps.readRollups(c.id),
      deps.readLatency(c.id),
    ])

    // Skeleton of 90 nodata days, then past days from stored rollups, then today recomputed.
    const days = buildDays([], [], now)
    const byDate = new Map(rollups.map(r => [r.date, r]))
    for (let i = 0; i < days.length; i++) {
      if (byDate.has(days[i].date)) days[i] = byDate.get(days[i].date)
    }
    // A window applies to the components it names; an empty list means every component.
    const windows = maintenances.filter(m => !m.componentIds?.length || m.componentIds.includes(c.id))
    const todayDay = buildDays(minutes, windows, now).at(-1)
    days[days.length - 1] = todayDay
    todayRollups.push([c.id, todayDay])

    // A state the prober has not refreshed recently (or never wrote) is NOT a status: it is "unavailable".
    // This is what stops a dead prober from leaving the page on a stale green.
    const st = states[c.id]
    const fresh = st?.checkedAt && now.getTime() - Date.parse(st.checkedAt) <= STATE_FRESH_MS
    if (st?.checkedAt) checkedAts.push(st.checkedAt)

    components.push({
      id: c.id, name: c.name, group: c.group,
      status: fresh ? st.status : 'probe_blocked',
      days, latency,
    })
  }

  // generatedAt = the oldest check time, so the page's own staleness rule fires when the prober stops.
  const oldest = checkedAts.length ? checkedAts.reduce((a, b) => (Date.parse(a) <= Date.parse(b) ? a : b)) : undefined
  await deps.putStatus(buildStatusJson(components, now, { generatedAt: oldest }))
  for (const [id, day] of todayRollups) await deps.writeRollup(id, day)

  // The feed is a nicety: its failure must never undo or block the status data above.
  if (deps.readIncidents && deps.putFeed) {
    try {
      const incidents = await deps.readIncidents()
      if (incidents) await deps.putFeed(buildAtom(incidents, { now, baseUrl: deps.baseUrl ?? 'https://status.bugsaymis.online' }))
    } catch (e) {
      console.error('Status feed not updated:', e.message)
    }
  }
}
