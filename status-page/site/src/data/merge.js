// Pure: turns the three published JSON files into what the page renders.
const STALE_AFTER_MS = 5 * 60 * 1000
const PAST_WINDOW_MS = 14 * 24 * 3600 * 1000
const SEVERITY = ['operational', 'maintenance', 'degraded', 'partial_outage', 'major_outage']
const IMPACT_STATUS = { minor: 'degraded', major: 'partial_outage', critical: 'major_outage' }

const rank = (s) => Math.max(0, SEVERITY.indexOf(s)) // probe_blocked / unknown rank as operational
const worse = (a, b) => (rank(b) > rank(a) ? b : a)
const byStartDesc = (a, b) => Date.parse(b.startedAt) - Date.parse(a.startedAt)

// Maintenance state is derived from the clock, never trusted from the file: incidents.json is only
// republished when an admin acts, so a stored "scheduled" would otherwise stay scheduled forever.
function maintenanceState(m, now) {
  if (now.getTime() < Date.parse(m.startsAt)) return 'scheduled'
  if (now.getTime() < Date.parse(m.endsAt)) return 'in_progress'
  return 'completed'
}

export function mergeFeed(status, incidentsFeed, override, now = new Date()) {
  const stale = !status || now.getTime() - Date.parse(status.generatedAt) > STALE_AFTER_MS
  const incidentsUnavailable = incidentsFeed === null || incidentsFeed === undefined

  const incidents = [...(incidentsFeed?.incidents ?? [])]
  if (override) {
    incidents.push({
      id: 'override', title: override.message, status: 'investigating', impact: override.impact,
      componentIds: override.componentIds ?? [], startedAt: override.postedAt, resolvedAt: null, auto: false,
      updates: [{ status: 'investigating', body: override.message, at: override.postedAt }],
    })
  }

  const isActive = (i) => !i.resolvedAt && i.status !== 'resolved'
  const activeIncidents = incidents.filter(isActive).sort(byStartDesc)
  const resolved = incidents.filter(i => !isActive(i)).sort(byStartDesc)
  const recent = (i) => now.getTime() - Date.parse(i.resolvedAt ?? i.startedAt) <= PAST_WINDOW_MS
  const pastIncidents = resolved.filter(recent)
  const archivedIncidents = resolved.filter(i => !recent(i))

  const maintenances = (incidentsFeed?.maintenances ?? [])
    .map(m => ({ ...m, status: maintenanceState(m, now) }))
    .filter(m => m.status !== 'completed')
    .sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt))
  const underMaintenance = new Set(maintenances.filter(m => m.status === 'in_progress').flatMap(m => m.componentIds))

  const sourceComponents = status?.components ?? []

  // A confirmed outage with no incident covering it gets a live, automatic incident so the page always explains
  // itself. These exist only while the outage lasts (they are not stored or archived). Never from stale data, and
  // never for planned maintenance.
  if (!stale) {
    for (const c of sourceComponents) {
      const covered = activeIncidents.some(i => i.componentIds.includes(c.id))
      if (c.status === 'major_outage' && !covered && !underMaintenance.has(c.id)) {
        activeIncidents.push({
          id: `auto-${c.id}`, title: `${c.name} is unavailable`, status: 'investigating', impact: 'major',
          componentIds: [c.id], startedAt: status.generatedAt, resolvedAt: null, auto: true,
          updates: [{ status: 'investigating', body: "Our monitor can't reach this service. We are looking into it.", at: status.generatedAt }],
        })
      }
    }
  }

  const components = sourceComponents.map(c => {
    // Stale data must never be shown as a confident "operational".
    let shown = stale ? 'probe_blocked' : c.status
    for (const i of activeIncidents) {
      if (i.componentIds.includes(c.id)) shown = worse(shown, IMPACT_STATUS[i.impact] ?? 'degraded')
    }
    // Planned work wins over an outage or degradation on the components it names.
    if (underMaintenance.has(c.id)) shown = 'maintenance'
    return { ...c, status: shown }
  })

  let overall = components.reduce((acc, c) => worse(acc, c.status), 'operational')
  for (const i of activeIncidents) {
    if (i.componentIds.length === 0) overall = worse(overall, IMPACT_STATUS[i.impact] ?? 'degraded')
  }

  // Nothing could be checked: say so instead of defaulting to a green "operational".
  const blockedCount = components.filter(c => c.status === 'probe_blocked').length
  if (overall === 'operational' && (components.length === 0 || blockedCount === components.length)) overall = 'unknown'

  return {
    generatedAt: status?.generatedAt ?? null,
    overall, stale, incidentsUnavailable, blockedCount,
    // "Status above is current" is only true when the status itself is fresh.
    incidentsNotice: incidentsUnavailable && !stale,
    components, activeIncidents, pastIncidents, archivedIncidents, maintenances,
  }
}
