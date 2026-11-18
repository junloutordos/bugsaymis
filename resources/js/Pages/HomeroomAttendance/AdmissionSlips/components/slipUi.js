// Shared helpers for the Class Admission Slip screens.

export function formatDate(d) {
  if (!d) return '—'
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
}

export function formatWeekday(d) {
  if (!d) return ''
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short' })
}

export function formatDateTime(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
}

export function formatRange(start, end) {
  if (!start && !end) return 'Dates not set'
  const short = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
  if (start && end) return `${short(start)} – ${short(end)}`
  return start ? `From ${short(start)}` : `Until ${short(end)}`
}

// "Dela Cruz, Juan A." -> "JD"
export function initials(name) {
  const [last = '', rest = ''] = String(name ?? '').split(',')
  return ((rest.trim()[0] ?? '') + (last.trim()[0] ?? '')).toUpperCase() || '?'
}

// Tailwind classes per infraction type (kept literal so they survive purging).
export function typeClasses(type) {
  if (String(type).startsWith('flag_') || type === 'activity_absence') return 'bg-blue-50 text-blue-700 ring-blue-600/15'
  return ({
    absence: 'bg-red-50 text-red-700 ring-red-600/15',
    subject_absence: 'bg-red-50 text-red-700 ring-red-600/15',
    tardy: 'bg-amber-50 text-amber-700 ring-amber-600/20',
    subject_tardy: 'bg-amber-50 text-amber-700 ring-amber-600/20',
    cut_class: 'bg-purple-50 text-purple-700 ring-purple-600/15',
    cutting: 'bg-purple-50 text-purple-700 ring-purple-600/15',
    cutting_suspected: 'bg-orange-50 text-orange-700 ring-orange-600/15',
  })[type] ?? 'bg-slate-100 text-slate-600 ring-slate-500/15'
}

// Where a pending item came from, shown as a small hint under the type.
export function sourceHint(item) {
  if (item.infraction_type === 'cut_class') return 'Marked by the subject teacher'
  if (item.infraction_type === 'cutting_suspected') return 'Detected: absent in class, present in homeroom'
  if (item.type === 'subject_only') return 'Subject teacher mark, no homeroom record'
  if (item.type === 'flag') return 'Marked by the adviser on Flag attendance'
  if (item.type === 'activity') return 'Marked by the adviser on Activity attendance'
  return null
}

// A quarter whose end date has passed.
export function quarterEnded(tab) {
  if (!tab?.end_date) return false
  return new Date(tab.end_date + 'T23:59:59') < new Date()
}

export const MAX_CLOSE_BATCH = 200
