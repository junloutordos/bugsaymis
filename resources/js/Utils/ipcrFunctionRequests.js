/**
 * Pure helpers for the function-request panel on the IPCR page: how a request's status reads, the three-step tracker,
 * and the "how it works" guide. Plain JS so `node --test` can run it.
 */

const STATUS = {
  pending: { label: 'Waiting', tone: 'amber', icon: 'clock' },
  approved: { label: 'Approved', tone: 'green', icon: 'check' },
  declined: { label: 'Declined', tone: 'red', icon: 'x' },
  cancelled: { label: 'Withdrawn', tone: 'slate', icon: 'minus' },
}

/** Words first, never colour alone: every status has a label, a tone and an icon key. */
export function statusView(status) {
  return STATUS[status] ?? { label: 'Unknown', tone: 'slate', icon: 'minus' }
}

/** Sent → Rater reviews → Added to (or Removed from) IPCR. A declined or withdrawn request stops at the second step. */
export function trackerSteps(request) {
  const last = request.action === 'remove' ? 'Removed from IPCR' : 'Added to IPCR'
  const states = {
    pending: ['done', 'current', 'upcoming'],
    approved: ['done', 'done', 'done'],
    declined: ['done', 'stopped', 'upcoming'],
    cancelled: ['done', 'stopped', 'upcoming'],
  }[request.status] ?? ['done', 'upcoming', 'upcoming']

  return ['Sent', 'Rater reviews', last].map((label, i) => ({ key: i, label, state: states[i] }))
}

export function guideSteps() {
  return [
    'Use Request a function when a Core or Support function of yours is missing from this IPCR. Pick the Work Distribution Plan that matches it; the plan brings the success indicator you will be rated on.',
    'Use Request removal on a row that should not be on your IPCR, and say why. Rows that come from your committee assignments or teaching load show a lock: change those where they come from.',
    'Your rater reviews the request and either approves it, changes the plan, or declines it with a reason. You get a notice either way.',
    'When it is approved the row appears on your IPCR and the weights are shared out again. A removed row that already has an accomplishment stays on the IPCR.',
    'You can withdraw a request while it is still waiting. Requests can only be sent while your targets are still being prepared; after that, ask your rater to return the IPCR.',
  ]
}

/** The line that explains what a removal does to a row that already has work on it. */
export function removalNote(request) {
  return request.action === 'remove' ? 'A row that already has an accomplishment stays on your IPCR; only empty rows are taken off.' : null
}

export function pendingRemovalIds(requests) {
  return (requests ?? []).filter((r) => r.action === 'remove' && r.status === 'pending' && r.employee_function_id != null).map((r) => r.employee_function_id)
}

/** "#412 · 100% reports on time": the stored text can carry stray double spaces and run long. */
export function planLabel(plan) {
  const text = (plan.success_indicator ?? '').replace(/\s+/g, ' ').trim()
  if (!text) return `#${plan.id}`
  const short = text.length > 110 ? `${text.slice(0, 109)}…` : text
  return `#${plan.id} · ${short}`
}
