// Shared labels/colours for the Software Requests module.
export const STATUS_META = {
  submitted:      { label: 'Submitted',      color: 'slate' },
  triaged:        { label: 'In review',      color: 'indigo' },
  needs_info:     { label: 'Needs info',     color: 'amber' },
  approved:       { label: 'Approved',       color: 'green' },
  declined:       { label: 'Declined',       color: 'red' },
  deferred:       { label: 'Deferred',       color: 'slate' },
  in_development: { label: 'In development', color: 'blue' },
  released:       { label: 'Released',       color: 'green' },
}

export const TYPE_META = {
  new_module:   { label: 'New module',   help: 'A feature or system that does not exist yet.' },
  enhancement:  { label: 'Enhancement',  help: 'Add something to a module that already exists.' },
  modification: { label: 'Modification', help: 'Change how an existing feature works.' },
}

export const URGENCY_META = {
  low:    { label: 'Can wait' },
  normal: { label: 'Normal' },
  high:   { label: 'Urgent' },
}

// Stations a request passes through; off-path statuses (declined, deferred) show a pill instead.
export const STATIONS = [
  { key: 'submitted',      label: 'Submitted' },
  { key: 'in_review',      label: 'In review' },
  { key: 'approved',       label: 'Approved' },
  { key: 'in_development', label: 'Building' },
  { key: 'released',       label: 'Released' },
]

export function stationIndex(status) {
  switch (status) {
    case 'submitted': return 0
    case 'triaged':
    case 'needs_info': return 1
    case 'approved': return 2
    case 'in_development': return 3
    case 'released': return 4
    default: return null
  }
}

export function formatDate(iso, withTime = false) {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString('en-PH', {
    year: 'numeric', month: 'short', day: 'numeric',
    ...(withTime ? { hour: 'numeric', minute: '2-digit' } : {}),
  })
}

export function timeAgo(iso) {
  if (!iso) return ''
  const mins = Math.round((Date.now() - new Date(iso).getTime()) / 60000)
  if (mins < 1) return 'just now'
  if (mins < 60) return `${mins} min ago`
  const hrs = Math.round(mins / 60)
  if (hrs < 24) return `${hrs} hr ago`
  const days = Math.round(hrs / 24)
  if (days < 30) return `${days} day${days === 1 ? '' : 's'} ago`
  return formatDate(iso)
}

export function formatSize(bytes) {
  return bytes > 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

// The manager's queue names statuses after the queue they sit in, so a row and its count card agree.
export const QUEUE_STATUS_META = {
  submitted:      { label: 'Needs review',         badge: 'bg-indigo-50 text-indigo-700 ring-indigo-200',    dot: 'bg-indigo-500' },
  triaged:        { label: 'Needs review',         badge: 'bg-indigo-50 text-indigo-700 ring-indigo-200',    dot: 'bg-indigo-500' },
  deferred:       { label: 'Deferred',             badge: 'bg-slate-50 text-slate-600 ring-slate-200',       dot: 'bg-slate-400' },
  needs_info:     { label: 'Waiting on requester', badge: 'bg-amber-50 text-amber-700 ring-amber-200',       dot: 'bg-amber-500' },
  approved:       { label: 'Approved',             badge: 'bg-emerald-50 text-emerald-700 ring-emerald-200', dot: 'bg-emerald-500' },
  in_development: { label: 'In development',       badge: 'bg-sky-50 text-sky-700 ring-sky-200',             dot: 'bg-sky-500' },
  released:       { label: 'Released',             badge: 'bg-emerald-600 text-white ring-emerald-600',      dot: 'bg-white' },
  declined:       { label: 'Declined',             badge: 'bg-red-50 text-red-700 ring-red-200',             dot: 'bg-red-500' },
}
