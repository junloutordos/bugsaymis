// Shared helpers for the Delegation of Authority screens.

export const fmtDate = (d) =>
  d ? new Date(`${String(d).slice(0, 10)}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—'

export const fmtDateTime = (d) =>
  d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—'

/** AppBadge colour for a request status. */
export function statusColor(status) {
  return {
    pending_acceptance: 'amber', pending_review: 'amber', approved: 'green', returned: 'orange',
    rejected: 'red', revoked: 'red', cancelled: 'slate', expired: 'slate',
  }[status] ?? 'slate'
}

export const STEPS = ['Filed', 'Accepted', 'Approved', 'In force', 'Ended']

/**
 * Where a request sits on the Filed → Accepted → Approved → In force → Ended path.
 * `done` = steps completed, `current` = the step waiting now (null when finished), `stopped` = the terminal off-path label.
 */
export function progress(r) {
  const stopped = { rejected: 'Rejected', returned: 'Returned', cancelled: 'Cancelled' }[r.status] ?? null
  if (r.status === 'pending_acceptance') return { done: 1, current: 1, stopped }
  if (r.status === 'pending_review') return { done: 2, current: 2, stopped }
  if (r.status === 'approved') return r.in_force ? { done: 4, current: 3, stopped } : { done: 3, current: 3, stopped }
  if (['revoked', 'expired'].includes(r.status)) return { done: 5, current: null, stopped: r.status === 'revoked' ? 'Revoked' : null }
  return { done: 1, current: null, stopped }
}

export const daysLeft = (endsOn) => Math.ceil((new Date(`${endsOn}T23:59:59`) - new Date()) / 86400000)
