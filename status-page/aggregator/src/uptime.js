// Pure uptime rules. No I/O. Days are Asia/Manila (UTC+8, no DST).
const MANILA_OFFSET_MS = 8 * 3600 * 1000
const DAYS = 90
const SEVERITY = ['operational', 'degraded', 'partial_outage', 'major_outage']

const manilaDate = (ms) => new Date(ms + MANILA_OFFSET_MS).toISOString().slice(0, 10)
const round2 = (n) => Math.round(n * 100) / 100

function lastDates(now) {
  const todayKey = manilaDate(now.getTime())
  const base = Date.parse(`${todayKey}T00:00:00.000Z`)
  return Array.from({ length: DAYS }, (_, i) =>
    new Date(base - (DAYS - 1 - i) * 86400000).toISOString().slice(0, 10))
}

// minutes: [{ ts: ISO, status: 'up'|'degraded'|'down'|'blocked' }]
// maintenances: [{ startsAt: ISO, endsAt: ISO }]
export function buildDays(minutes, maintenances, now) {
  const windows = maintenances.map(m => [Date.parse(m.startsAt), Date.parse(m.endsAt)])
  const inMaintenance = (ms) => windows.some(([s, e]) => ms >= s && ms < e)

  const buckets = new Map(lastDates(now).map(d => [d, { up: 0, degraded: 0, down: 0, maint: 0 }]))
  for (const m of minutes) {
    const ms = Date.parse(m.ts)
    const b = buckets.get(manilaDate(ms))
    if (!b) continue
    if (inMaintenance(ms)) { b.maint++; continue }
    if (m.status === 'up') b.up++
    else if (m.status === 'degraded') b.degraded++
    else if (m.status === 'down') b.down++
    // 'blocked' = we learned nothing: not counted either way
  }

  return [...buckets].map(([date, b]) => {
    const counted = b.up + b.degraded + b.down
    if (counted === 0) {
      return { date, uptime: null, state: b.maint > 0 ? 'maintenance' : 'nodata' }
    }
    const state = b.down > 0 ? 'down' : b.degraded > 0 ? 'degraded' : 'up'
    return { date, uptime: round2(((b.up + b.degraded) / counted) * 100), state }
  })
}

// Mean of the last `n` days that have data (nodata/maintenance days are ignored).
export function summarize(days, n) {
  const vals = days.slice(-n).map(d => d.uptime).filter(v => v !== null)
  if (vals.length === 0) return null
  return round2(vals.reduce((a, b) => a + b, 0) / vals.length)
}

// components: [{ id, name, group, status, days, latency }]
export function buildStatusJson(components, now, { generatedAt } = {}) {
  const worst = components
    .map(c => SEVERITY.indexOf(c.status))
    .filter(i => i >= 0) // probe_blocked is not in SEVERITY, so it is ignored
    .reduce((a, b) => Math.max(a, b), 0)
  // If nothing could be checked, say so instead of reporting a green "operational".
  const checkable = components.some(c => c.status !== 'probe_blocked')
  return {
    generatedAt: generatedAt ?? now.toISOString(),
    overall: checkable ? SEVERITY[worst] : 'unknown',
    components: components.map(c => ({
      ...c,
      uptime30: summarize(c.days, 30),
      uptime90: summarize(c.days, 90),
    })),
  }
}
