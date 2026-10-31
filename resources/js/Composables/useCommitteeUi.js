/**
 * Shared labels, badge colours and date helpers for every Committee screen, so the role / status / scope maps
 * live in exactly one place.
 */

export const ROLE_LABELS = { chairperson: 'Chairperson', co_chair: 'Co-Chair', secretary: 'Secretary', member: 'Member' }
export const ROLE_COLORS = { chairperson: 'amber', co_chair: 'amber', secretary: 'blue', member: 'slate' }

export const roleLabel = (role) => ROLE_LABELS[role] ?? role
export const roleBadge = (role) => ROLE_COLORS[role] ?? 'slate'

export const SCOPE_LABELS = { perpetual: 'Perpetual', school_year: 'School Year', seasonal: 'Seasonal' }
export const SCOPE_COLORS = { perpetual: 'green', school_year: 'blue', seasonal: 'amber' }
export const scopeLabel = (s) => SCOPE_LABELS[s] ?? s
export const scopeBadge = (s) => SCOPE_COLORS[s] ?? 'slate'

export const MEETING_STATUS = {
  scheduled: { label: 'Scheduled', color: 'indigo' },
  held:      { label: 'Held',      color: 'green' },
  cancelled: { label: 'Cancelled', color: 'red' },
}
export const ATTENDANCE_STATUS = {
  invited: { label: 'Invited', color: 'slate' },
  present: { label: 'Present', color: 'green' },
  absent:  { label: 'Absent',  color: 'red' },
  excused: { label: 'Excused', color: 'amber' },
}
export const MEETING_TYPES = { regular: 'Regular', special: 'Special', emergency: 'Emergency' }

// Issuance lifecycle as shown on the committee screens.
export const ISSUANCE_STATUS = {
  draft:            { label: 'Draft',                color: 'slate' },
  pending_approval: { label: 'Pending OCD approval', color: 'amber' },
  released:         { label: 'Released',             color: 'green' },
  cancelled:        { label: 'Cancelled',            color: 'red' },
}
export const ISSUANCE_MODE = {
  direct: { label: 'Chair releases directly', color: 'green' },
  ocd:    { label: 'Needs OCD approval',      color: 'amber' },
}

export const DOC_CATEGORY_COLORS = { resolution: 'purple', report: 'indigo', reference: 'blue', minutes: 'green', other: 'slate' }

export function formatDate(value, opts = { year: 'numeric', month: 'short', day: 'numeric' }) {
  if (!value) return '—'
  return new Date(value).toLocaleDateString('en-PH', opts)
}

export function formatDateTime(value) {
  if (!value) return '—'
  return new Date(value).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
}

export function formatTime(value) {
  if (!value) return ''
  return new Date(value).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}

/** "in 3 days", "tomorrow", "2 days ago" — for meeting and due dates. */
export function relativeDay(value) {
  if (!value) return ''
  const d = new Date(value)
  const startOf = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate())
  const diff = Math.round((startOf(d) - startOf(new Date())) / 86400000)
  if (diff === 0) return 'today'
  if (diff === 1) return 'tomorrow'
  if (diff === -1) return 'yesterday'
  return diff > 0 ? `in ${diff} days` : `${Math.abs(diff)} days ago`
}

export function formatBytes(n) {
  if (!n && n !== 0) return ''
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}

export function initials(name = '') {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('')
}

/** Read a File as a data URI (Cloudflare blocks multipart uploads — always send base64 JSON). */
export function readAsDataUri(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(reader.result)
    reader.onerror = () => reject(reader.error)
    reader.readAsDataURL(file)
  })
}
