/**
 * IPCR V2 journey: maps a record's status and the viewer's role to the six-stage progress, whose turn it is, the
 * headline, the owner's checklist and the actions the page already offers. Pure (no Vue) so `node --test` can run it.
 * Display only: it never grants a capability the page's own action bar does not already have.
 */

export const STAGES = Object.freeze([
  { key: 'targets', label: 'Set targets' },
  { key: 'review', label: 'Supervisor review' },
  { key: 'work', label: 'Do the work' },
  { key: 'rating', label: 'Rating' },
  { key: 'pmt', label: 'HR / PMT review' },
  { key: 'sign', label: 'Director signs' },
])

const RETURNED = ['Returned for Revision', 'PMT Returned for Revision']

// status → { stage, owner, you (headline when the viewer is the owner), other (headline otherwise) }
const STATUS = Object.freeze({
  'New Target': { stage: 0, owner: 'employee', you: 'Your turn: finalise your targets, then submit them for review.', other: ({ name }) => `${name} is setting their targets.` },
  'Returned for Revision': { stage: 0, owner: 'employee', you: 'Your turn: your targets were returned. Revise them with your supervisor\'s remarks in mind.', other: ({ name }) => `Returned to ${name} for revision.` },
  'For Review': { stage: 1, owner: 'supervisor', you: ({ name }) => `Your turn: review ${name}'s targets. Approve them, or return them with a reason.`, other: ({ viewer, sup }) => (viewer === 'employee' && sup ? `Waiting on ${sup} to review your targets.` : 'With the supervisor for target review.') },
  'Targets Approved': { stage: 2, owner: 'employee', you: 'Your turn: do the work and record your actual accomplishments, then submit for rating.', other: ({ name }) => `${name} is working on their targets.` },
  'Submitted for Rating': { stage: 3, owner: 'supervisor', you: ({ name }) => `Your turn: rate ${name}'s accomplishments, then submit to PMT.`, other: ({ viewer, sup }) => (viewer === 'employee' && sup ? `Waiting on ${sup} to rate your accomplishments.` : 'With the supervisor for rating.') },
  'Rated & For PMT Review': { stage: 3, owner: 'supervisor', you: 'Your turn: check the ratings, then submit to PMT.', other: () => 'Rated. Waiting for the supervisor to submit to PMT.' },
  'Submitted to HR': { stage: 4, owner: 'hr', you: null, other: () => 'With HR for processing.' },
  'Submitted to PMT': { stage: 4, owner: 'pmt', you: ({ name }) => `Your turn: review ${name}'s IPCR. Approve it, or return it to the Division Chief with remarks.`, other: () => 'With the PMT for review.' },
  'PMT Returned for Revision': { stage: 4, owner: 'supervisor', you: 'Your turn: the PMT returned this IPCR. Read the reason above, then reopen it for revision.', other: () => 'Returned by PMT to the Division Chief for revision.' },
  'Approved by PMT': { stage: 5, owner: 'pmt', you: 'Your turn: record the Director\'s signature.', other: () => 'Approved by PMT. Waiting for the Director\'s signature.' },
  'Director Signed': { stage: 5, owner: null, you: null, other: () => 'Signed. This IPCR is final. Print the PDF below.' },
})

// Mirrors the buttons the pages' bottom bars already show, per status and acting role.
const ACTIONS = Object.freeze({
  employee: { 'New Target': [['submitReview', 'Submit for Review', 'primary']], 'Targets Approved': [['submitRating', 'Submit for Rating', 'primary']] },
  supervisor: {
    'For Review': [['returnTargets', 'Return for Revision', 'secondary'], ['approveTargets', 'Approve Targets', 'primary']],
    'Submitted for Rating': [['submitToPMT', 'Submit to PMT', 'primary']],
    'Rated & For PMT Review': [['submitToPMT', 'Submit to PMT', 'primary']],
    'PMT Returned for Revision': [['reopenForRevision', 'Reopen for Revision', 'primary']],
  },
  pmt: {
    'Submitted to PMT': [['pmtReturn', 'Return', 'secondary'], ['pmtApprove', 'Approve', 'primary']],
    'Approved by PMT': [['directorSign', 'Director Sign', 'primary']],
  },
})

const asAction = ([key, label, tone]) => ({ key, label, tone })
const fill = (v, ctx) => (typeof v === 'function' ? v(ctx) : v)
const isoOrDate = (d) => (/^\d{4}-\d{2}-\d{2}$/.test(d) ? new Date(`${d}T00:00:00`) : new Date(d))
const longDate = (d) => isoOrDate(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

/** The newest "returned" log (optionally only those that moved the record to `status`). */
export function latestReturn(statusLogs = [], status = null) {
  const hit = [...(statusLogs ?? [])]
    .filter((l) => RETURNED.includes(l.to_status) && (!status || l.to_status === status))
    .sort((a, b) => new Date(b.created_at) - new Date(a.created_at))[0]
  if (!hit) return null
  const reason = typeof hit.remarks === 'string' && hit.remarks.trim() ? hit.remarks.trim() : null
  return { by: hit.actor?.name ?? null, reason, at: hit.created_at ?? null }
}

export function journeyFor({
  status, viewer, isOwner = false, isMutable = true, employeeName = 'the employee',
  supervisorName = null, items = [], statusLogs = [], signedAt = null, canApprove = true, canDirectorSign = true,
}) {
  const def = STATUS[status] ?? null
  const stageIndex = def ? def.stage : null
  const finished = status === 'Director Signed'
  const stages = STAGES.map((s, i) => ({
    ...s,
    state: stageIndex === null ? 'upcoming' : i < stageIndex ? 'done' : i === stageIndex ? (finished ? 'done' : 'current') : 'upcoming',
  }))

  const actor = viewer === 'employee' ? (isOwner ? 'employee' : null) : viewer === 'division_chief' ? 'supervisor' : viewer === 'pmt' ? 'pmt' : null
  const ctx = { name: employeeName, sup: supervisorName, viewer }

  const base = { stageIndex, stages, finished, checklist: null, actions: [], returned: null, detail: null }
  if (!def) return { ...base, turn: 'none', headline: `This IPCR is marked "${status}".` }

  const returned = RETURNED.includes(status) ? (latestReturn(statusLogs, status) ?? { by: null, reason: null, at: null }) : null

  if (finished) {
    const reopen = viewer === 'admin' ? [asAction(['reopen', 'Reopen', 'secondary'])] : []
    return { ...base, turn: 'none', headline: signedAt ? `Signed on ${longDate(signedAt)}. This IPCR is final. Print the PDF below.` : def.other(ctx), actions: reopen }
  }

  const observer = ['myunit', 'hr', 'admin'].includes(viewer)
  if (!isMutable) {
    return { ...base, returned, turn: 'none', headline: fill(def.other, ctx), detail: 'The rating period is closed, so this IPCR is read-only.' }
  }

  // The server refuses these, so neither offer them nor say it is this viewer's turn.
  const refused = { pmtApprove: !canApprove, directorSign: !canDirectorSign }
  const allowed = (ACTIONS[actor]?.[status] ?? []).filter(([key]) => !refused[key])
  const nothingLeft = (ACTIONS[actor]?.[status] ?? []).length > 0 && allowed.length === 0
  const yourTurn = actor !== null && actor === def.owner && def.you !== null && !nothingLeft
  const detail = observer ? `You are viewing ${employeeName}'s IPCR.` : null
  if (!yourTurn) return { ...base, returned, turn: 'other', headline: fill(def.other, ctx), detail }

  let checklist = null
  if (actor === 'employee' && status === 'Targets Approved') {
    const total = items.length
    const done = items.filter((i) => typeof i.actual_accomplishment === 'string' && i.actual_accomplishment.trim() !== '').length
    checklist = total === 0 ? { done: 0, total: 0, text: 'No rows yet' } : { done, total, text: `${done} of ${total} rows have an actual accomplishment` }
  }

  return {
    ...base, returned, checklist, turn: 'you', detail,
    headline: fill(def.you, ctx),
    actions: allowed.map(asAction),
  }
}
