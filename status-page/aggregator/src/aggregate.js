import { buildDays, buildStatusJson } from './uptime.js'
import { buildAtom } from './feed.js'

const manilaToday = (now) => new Date(now.getTime() + 8 * 3600 * 1000).toISOString().slice(0, 10)

// All I/O is injected. Any read failure throws BEFORE putStatus, so the previously
// published status.json stays in place (the page then shows its stale banner).
export async function runAggregation(deps) {
  const now = deps.now()
  const today = manilaToday(now)

  const states = await deps.readStates()
  const maintenances = await deps.readMaintenances()

  const components = []
  const todayRollups = []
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
    const todayDay = buildDays(minutes, maintenances, now).at(-1)
    days[days.length - 1] = todayDay
    todayRollups.push([c.id, todayDay])

    components.push({
      id: c.id, name: c.name, group: c.group,
      status: states[c.id]?.status ?? 'operational',
      days, latency,
    })
  }

  await deps.putStatus(buildStatusJson(components, now))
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
