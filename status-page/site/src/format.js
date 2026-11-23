// Display helpers. Everything is shown in Philippine time (Asia/Manila) with en-PH formats.
const TZ = 'Asia/Manila'

export const STATUS_LABEL = {
  operational: 'Operational',
  degraded: 'Degraded performance',
  partial_outage: 'Partial outage',
  major_outage: 'Major outage',
  maintenance: 'Under maintenance',
  probe_blocked: 'Status unavailable',
}

export const DAY_LABEL = {
  up: 'Operational',
  degraded: 'Degraded performance',
  down: 'Outage',
  maintenance: 'Maintenance',
  nodata: 'No data',
}

export const INCIDENT_STATUS_LABEL = {
  investigating: 'Investigating',
  identified: 'Identified',
  monitoring: 'Monitoring',
  resolved: 'Resolved',
}

export const IMPACT_LABEL = { minor: 'Minor issue', major: 'Major issue', critical: 'Critical issue' }

// Rounds DOWN so 99.999% is never displayed as 100%.
export function formatPct(v) {
  if (v === null || v === undefined) return 'No data'
  return `${Math.floor(v * 100 + 1e-6) / 100}%`
}

// Date-only keys ("2026-11-23") are calendar days already; format them as UTC to avoid shifting.
export function formatDay(key) {
  return new Date(`${key}T00:00:00Z`).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' })
}

// "Nov 23": a calendar-day key shown without the year (used for "since" wording).
export function formatShortDay(key) {
  return new Date(`${key}T00:00:00Z`).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', timeZone: 'UTC' })
}

export function formatTime(iso) {
  if (!iso) return ''
  const t = new Date(iso).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', timeZone: TZ })
  return `${t} PHT`
}

export function formatDateTime(iso) {
  if (!iso) return ''
  const d = new Date(iso).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', timeZone: TZ })
  return `${d}, ${formatTime(iso)}`
}

export function dayHeading(iso) {
  return new Date(iso).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', timeZone: TZ })
}
