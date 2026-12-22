/**
 * Plain-language "how this page works" copy for the IPCR V2 journey bar. Pure (no Vue). Names only buttons that
 * exist on the pages today. Grouped by who is reading (employee owner, supervisor, PMT, observer) and by stage.
 */

const GROUP = {
  'New Target': 'targets', 'Returned for Revision': 'returned', 'For Review': 'review', 'Targets Approved': 'work',
  'Submitted for Rating': 'rating', 'Rated & For PMT Review': 'rated', 'Submitted to HR': 'pmt', 'Submitted to PMT': 'pmt',
  'PMT Returned for Revision': 'pmtReturned', 'Approved by PMT': 'approved', 'Director Signed': 'signed',
}

const PRINT = 'Use Print PDF at any time to see the official layout.'
const PIN = 'You will be asked for your signing PIN when you submit.'

const EMPLOYEE = {
  targets: { steps: ['Check each row: its success indicator and target should describe what you will deliver this period.', 'Click a row to edit it. Use Sync from Employee Functions if your functions have changed.', 'When your targets are final, click Submit for Review.'], tips: [PIN] },
  returned: { steps: ['Read your supervisor\'s remarks in the red box above.', 'Click the rows that need changes and update them.'], tips: [PRINT] },
  review: { steps: ['Your supervisor is reviewing your targets.', 'You can read every row, but targets are locked while they are under review.', 'This page updates when they approve or return them.'], tips: [PRINT] },
  work: { steps: ['Do the work during the period and record what you accomplished.', 'Click a row and fill in its Actual Accomplishment, and a MOV link if you have one. Entries you logged in My Accomplishments appear on the row as evidence.', 'When every row has an accomplishment, click Submit for Rating.'], tips: [PIN] },
  rating: { steps: ['Your supervisor is rating your accomplishments.', 'The Quality, Efficiency, Timeliness and Average columns fill in as ratings are entered.', 'Nothing more is needed from you now.'], tips: [PRINT] },
  rated: { steps: ['Your accomplishments have been rated.', 'Your supervisor will submit the IPCR to the PMT.', 'Nothing more is needed from you now.'], tips: [PRINT] },
  pmt: { steps: ['Your IPCR is with HR and the PMT for review.', 'If it is returned, the reason shows in a red box above.', 'Nothing is needed from you now.'], tips: [PRINT] },
  pmtReturned: { steps: ['The PMT returned this IPCR to your Division Chief for revision.', 'Read the reason in the red box above.', 'Your Division Chief will reopen it. You will be notified, then you submit for rating again.'], tips: [PRINT] },
  approved: { steps: ['The PMT approved your IPCR.', 'It now waits for the Director\'s signature.'], tips: [PRINT] },
  signed: { steps: ['This IPCR is signed and final.', 'Use Print PDF for the official copy.'], tips: [] },
}

const SUPERVISOR = {
  targets: { steps: ['The employee is still setting their targets.', 'Nothing is needed from you yet.'], tips: [] },
  returned: { steps: ['You returned these targets for revision.', 'The employee is updating them.'], tips: [] },
  review: { steps: ['Read each row\'s success indicator and target.', 'Click Approve Targets if they are fine, or Return for Revision and give a reason the employee can act on.', 'Approving asks for your signing PIN.'], tips: ['A return needs remarks, so the employee knows what to change.'] },
  work: { steps: ['The employee is doing the work for the period.', 'Nothing is needed until they submit for rating.'], tips: [] },
  rating: { steps: ['Click each row and enter the Quality, Efficiency and Timeliness ratings from 1 to 5.', 'Write your comments and recommendations in the box near the bottom, then click Save Comments.', 'When every row is rated, click Submit to PMT.'], tips: ['Evidence the employee linked from My Accomplishments shows on each row.'] },
  rated: { steps: ['Check the ratings and your comments.', 'Click Submit to PMT.'], tips: [] },
  pmt: { steps: ['The IPCR is with HR and the PMT.', 'If the PMT returns it, the reason shows in a red box above.'], tips: [PRINT] },
  pmtReturned: { steps: ['The PMT returned this IPCR to you for revision.', 'Read the reason in the red box above.', 'Click Reopen for Revision. The employee is notified and submits for rating again; you then rate it and submit to PMT.'], tips: ['Reopening clears the frozen student-evaluation scores; they freeze again when the IPCR is next rated.'] },
  approved: { steps: ['The PMT approved this IPCR.', 'It now waits for the Director\'s signature.'], tips: [PRINT] },
  signed: { steps: ['This IPCR is signed and final.', 'Use Print PDF for the official copy.'], tips: [] },
}

const PMT = {
  pmt: { steps: ['Review the ratings, the comments and the evidence on each row.', 'Click Approve if it is in order, or Return and explain what must change.', 'Approving asks for your signing PIN.'], tips: ['A return goes back to the Division Chief and needs remarks.'] },
  approved: { steps: ['You approved this IPCR. The Director signs next.', 'Only the Campus Director can click Director Sign, which records their own signature.'], tips: [PIN] },
  signed: { steps: ['This IPCR is signed and final.', 'Use Print PDF for the official copy.'], tips: [] },
}

const OBSERVER_STEPS = ['You are viewing this IPCR for reference.', 'The progress card above shows where it is and who holds it.']

const GENERAL = {
  title: 'How the IPCR works',
  steps: [
    'Set targets: the employee lists targets and submits them for review.',
    'Supervisor review: the supervisor approves the targets or returns them with a reason.',
    'Do the work: the employee records actual accomplishments and submits for rating.',
    'Rating: the supervisor rates each row and submits to the PMT.',
    'HR / PMT review: the PMT approves the IPCR or returns it.',
    'Director signs: the Director\'s signature makes the IPCR final.',
  ],
  tips: [PRINT],
}

export function guideFor({ status, viewer, isOwner = false }) {
  const group = GROUP[status]
  if (!group) return GENERAL

  let entry = null
  if (viewer === 'employee' && isOwner) entry = EMPLOYEE[group]
  else if (viewer === 'division_chief') entry = SUPERVISOR[group]
  else if (viewer === 'pmt') entry = PMT[group] ?? { steps: OBSERVER_STEPS, tips: [PRINT] }
  else if (['employee', 'myunit', 'hr', 'admin'].includes(viewer)) {
    entry = { steps: [...OBSERVER_STEPS], tips: [PRINT] }
    if (viewer === 'admin' && status === 'Director Signed') entry.tips.push('Admins can Reopen a signed IPCR, with a reason and a signing PIN.')
  }
  return entry ? { title: 'How this page works', steps: entry.steps, tips: entry.tips } : GENERAL
}
