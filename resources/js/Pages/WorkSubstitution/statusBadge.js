// Shared status → label/colour for Work Substitution Plans (AppBadge colours).
export const PLAN_STATUS = {
  draft:     { label: 'Draft',                color: 'slate' },
  submitted: { label: 'Awaiting approval',    color: 'amber' },
  approved:  { label: 'Approved',             color: 'green' },
  returned:  { label: 'Returned for revision', color: 'orange' },
  cancelled: { label: 'Cancelled',            color: 'slate' },
}

export function planStatus(status) {
  return PLAN_STATUS[status] ?? { label: status, color: 'slate' }
}

export function fmtDate(d) {
  return d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—'
}

export function fmtTime(t) {
  if (!t) return ''
  const [h, m] = t.split(':').map(Number)
  const d = new Date(2000, 0, 1, h, m)
  return d.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}
