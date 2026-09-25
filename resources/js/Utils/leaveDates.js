// A leave's actual days live in `dates`; date_from/date_to only bound the
// filing. A non-contiguous filing (Sep 1, Nov 3, Dec 1) must list its dates,
// not render as one "Sep 1 – Dec 1" range.

// `dates` entries are plain Y-m-d; date_from/date_to arrive as UTC timestamps
// (Manila midnight = 16:00Z the day before), so those must go through Date().
function toDate(d) {
  const s = String(d)
  return /^\d{4}-\d{2}-\d{2}$/.test(s) ? new Date(s + 'T00:00:00') : new Date(s)
}

function ymd(dt) {
  return `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`
}

/**
 * @param {{ dates?: string[], date_from?: string, date_to?: string }} application
 * @param {{ month?: 'long'|'short', year?: boolean, sep?: string }} opts
 */
export function formatLeaveDates(application, { month = 'long', year = true, sep = ' to ' } = {}) {
  const fmt = dt => dt.toLocaleDateString('en-PH', { month, day: 'numeric', ...(year ? { year: 'numeric' } : {}) })

  const raw = application?.dates
  if (Array.isArray(raw) && raw.length > 0) {
    const sorted = [...new Set(raw.map(d => ymd(toDate(d))))].sort()
    const first = toDate(sorted[0])
    const last = toDate(sorted[sorted.length - 1])
    if (sorted.length === 1) return fmt(first)

    // Consecutive when the stored count equals the weekdays spanned.
    let weekdays = 0
    for (const d = new Date(first); d <= last; d.setDate(d.getDate() + 1)) {
      if (d.getDay() !== 0 && d.getDay() !== 6) weekdays++
    }
    if (weekdays === sorted.length) return `${fmt(first)}${sep}${fmt(last)}`
    return sorted.map(d => fmt(toDate(d))).join(', ')
  }

  // Legacy rows without a dates array
  const from = application?.date_from
  const to = application?.date_to
  if (!from) return '—'
  const f = toDate(from)
  if (!to || ymd(f) === ymd(toDate(to))) return fmt(f)
  return `${fmt(f)}${sep}${fmt(toDate(to))}`
}
