// Display helpers shared by the Approvals Inbox list, tabs and drawer.

export function formatDate(val) {
  if (!val) return '—'
  try {
    return new Date(val).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  } catch {
    return val
  }
}

export function ageLabel(iso) {
  if (!iso) return ''
  const s = Math.max(1, Math.round((Date.now() - new Date(iso).getTime()) / 1000))
  if (s < 3600) return `${Math.max(1, Math.floor(s / 60))}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}

// Chip colour for "when is it happening" (gate pass date): today is urgent, a past date on a pending item is a problem.
export function eventWhenClass(when) {
  if (when?.key === 'today') return 'bg-amber-100 text-amber-800'
  if (when?.key === 'past') return 'bg-rose-100 text-rose-700'
  return 'bg-slate-100 text-slate-600'
}

export function statusColor(status) {
  const s = (status ?? '').toString().toLowerCase().trim()

  if (s === 'in progress') return 'orange'

  if ([
    'approved', 'active', 'completed', 'request completed', 'ocd approved',
    'division approved', 'approved by pmt', 'awarded', 'screened', 'qualified',
    'outstanding', 'very satisfactory', 'pass', 'passed', 'enrolled',
    'confirmed', 'received', 'available', 'submitted to hr', 'released',
    'action taken', 'forwarded', 'published',
  ].includes(s)) return 'green'

  if ([
    'acted by mis', 'mis assessed the request',
    'submitted', 'submitted for rating', 'submitted to pmt',
    'evaluated', 'nominated', 'for review', 'under review',
    'scheduled', 'satisfactory', 'walk-in', 'in-transit',
  ].includes(s)) return 'blue'

  if ([
    'pending', 'pending approval', 'pending division chief approval',
    'pending ocd approval', 'pending fad approval',
    'draft', 'filed', 'needs improvement', 'unsatisfactory', 'under repair',
    'queued', 'for ocd review', 'cancellation requested',
  ].includes(s)) return 'amber'

  if ([
    'rejected', 'declined', 'cancelled', 'returned', 'returned for revision',
    'fail', 'failed', 'disqualified', 'lost', 'damaged', 'overdue', 'dropped',
    'disposed', 'division declined', 'ocd declined',
  ].includes(s)) return 'red'

  if (['for rating', 'rated'].includes(s)) return 'purple'

  if (s.startsWith('awaiting')) return 'amber'

  return 'slate'
}
