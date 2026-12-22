import test from 'node:test'
import assert from 'node:assert/strict'
import { STAGES, journeyFor, latestReturn } from '../../resources/js/Utils/ipcrJourney.js'

const STATUSES = [
  ['New Target', 0], ['Returned for Revision', 0], ['For Review', 1], ['Targets Approved', 2],
  ['Submitted for Rating', 3], ['Rated & For PMT Review', 3], ['Submitted to HR', 4], ['Submitted to PMT', 4],
  ['PMT Returned for Revision', 4], ['Approved by PMT', 5], ['Director Signed', 5],
]

test('there are six stages with the spec labels', () => {
  assert.deepEqual(STAGES.map((s) => s.label), ['Set targets', 'Supervisor review', 'Do the work', 'Rating', 'HR / PMT review', 'Director signs'])
})

test('every one of the 11 statuses lands on the spec stage', () => {
  for (const [status, idx] of STATUSES) {
    const j = journeyFor({ status, viewer: 'admin' })
    assert.equal(j.stageIndex, idx, status)
    j.stages.forEach((s, i) => {
      const expected = i < idx ? 'done' : i === idx ? (status === 'Director Signed' ? 'done' : 'current') : 'upcoming'
      assert.equal(s.state, expected, `${status} stage ${i}`)
    })
    assert.equal(j.finished, status === 'Director Signed', status)
  }
})

test('the owner is told it is their turn, with the exact headline', () => {
  const j = journeyFor({ status: 'Targets Approved', viewer: 'employee', isOwner: true })
  assert.equal(j.turn, 'you')
  assert.equal(j.headline, 'Your turn: do the work and record your actual accomplishments, then submit for rating.')
  assert.deepEqual(j.actions, [{ key: 'submitRating', label: 'Submit for Rating', tone: 'primary' }])
})

test('the owner can submit targets for review at New Target', () => {
  const j = journeyFor({ status: 'New Target', viewer: 'employee', isOwner: true })
  assert.deepEqual(j.actions.map((a) => a.key), ['submitReview'])
})

test('supervisor sees return and approve on For Review, with the name filled in', () => {
  const j = journeyFor({ status: 'For Review', viewer: 'division_chief', employeeName: 'Juan Dela Cruz' })
  assert.equal(j.turn, 'you')
  assert.equal(j.headline, "Your turn: review Juan Dela Cruz's targets. Approve them, or return them with a reason.")
  assert.deepEqual(j.actions.map((a) => a.key), ['returnTargets', 'approveTargets'])
})

test('supervisor submits to PMT at both rating statuses', () => {
  for (const status of ['Submitted for Rating', 'Rated & For PMT Review']) {
    assert.deepEqual(journeyFor({ status, viewer: 'division_chief' }).actions.map((a) => a.key), ['submitToPMT'], status)
  }
})

test('PMT approves or returns, then records the director signature', () => {
  assert.deepEqual(journeyFor({ status: 'Submitted to PMT', viewer: 'pmt' }).actions.map((a) => a.key), ['pmtReturn', 'pmtApprove'])
  assert.deepEqual(journeyFor({ status: 'Approved by PMT', viewer: 'pmt' }).actions.map((a) => a.key), ['directorSign'])
})

test('employee waiting on a named supervisor, and without a name', () => {
  const named = journeyFor({ status: 'For Review', viewer: 'employee', isOwner: true, supervisorName: 'Dr. Ana Reyes' })
  assert.equal(named.turn, 'other')
  assert.equal(named.headline, 'Waiting on Dr. Ana Reyes to review your targets.')
  assert.deepEqual(named.actions, [])
  assert.equal(journeyFor({ status: 'For Review', viewer: 'employee', isOwner: true }).headline, 'With the supervisor for target review.')
})

test('observers never act; admin may only reopen a signed IPCR', () => {
  for (const viewer of ['myunit', 'hr', 'admin']) {
    for (const [status] of STATUSES) {
      const j = journeyFor({ status, viewer, signedAt: '2026-12-20' })
      assert.notEqual(j.turn, 'you', `${viewer} ${status}`)
      const keys = j.actions.map((a) => a.key)
      assert.deepEqual(keys, viewer === 'admin' && status === 'Director Signed' ? ['reopen'] : [], `${viewer} ${status}`)
    }
  }
})

test('a non-owner on the employee page never acts and gets no checklist', () => {
  const j = journeyFor({ status: 'Targets Approved', viewer: 'employee', isOwner: false, items: [{ actual_accomplishment: '' }] })
  assert.notEqual(j.turn, 'you')
  assert.deepEqual(j.actions, [])
  assert.equal(j.checklist, null)
})

test('a closed period or a signed IPCR offers nothing', () => {
  const closed = journeyFor({ status: 'Targets Approved', viewer: 'employee', isOwner: true, isMutable: false })
  assert.equal(closed.turn, 'none')
  assert.deepEqual(closed.actions, [])
  assert.match(closed.detail, /read-only/)
  const signed = journeyFor({ status: 'Director Signed', viewer: 'employee', isOwner: true, signedAt: '2026-12-20' })
  assert.equal(signed.headline, 'Signed on December 20, 2026. This IPCR is final. Print the PDF below.')
  assert.equal(signed.turn, 'none')
})

test('returned states carry the reason; a blank remark never prints undefined or empty quotes', () => {
  const logs = [
    { to_status: 'For Review', remarks: null, created_at: '2026-12-01T08:00:00Z' },
    { to_status: 'Returned for Revision', remarks: 'Fix the targets', actor: { name: 'Dr. Ana Reyes' }, created_at: '2026-12-02T08:00:00Z' },
  ]
  const r = journeyFor({ status: 'Returned for Revision', viewer: 'employee', isOwner: true, statusLogs: logs })
  assert.deepEqual(r.returned, { by: 'Dr. Ana Reyes', reason: 'Fix the targets', at: '2026-12-02T08:00:00Z' })
  const blank = journeyFor({ status: 'Returned for Revision', viewer: 'employee', isOwner: true, statusLogs: [{ to_status: 'Returned for Revision', remarks: '  ', created_at: '2026-12-02T08:00:00Z' }] })
  assert.equal(blank.returned.reason, null)
  assert.equal(blank.returned.by, null)
  assert.ok(!JSON.stringify(blank).includes('undefined'))
  assert.equal(journeyFor({ status: 'New Target', viewer: 'employee', isOwner: true, statusLogs: logs }).returned, null)
})

test('latestReturn sorts by date and ignores unrelated logs', () => {
  const logs = [
    { to_status: 'Returned for Revision', remarks: 'old', created_at: '2026-12-01T00:00:00Z' },
    { to_status: 'PMT Returned for Revision', remarks: 'new', actor: { name: 'PMT Head' }, created_at: '2026-12-09T00:00:00Z' },
    { to_status: 'For Review', remarks: 'x', created_at: '2026-12-10T00:00:00Z' },
  ]
  assert.equal(latestReturn(logs).reason, 'new')
  assert.equal(latestReturn([]), null)
})

test('an unknown status is neutral and does not throw', () => {
  const j = journeyFor({ status: 'Rejected', viewer: 'employee', isOwner: true })
  assert.equal(j.stageIndex, null)
  assert.ok(j.stages.every((s) => s.state === 'upcoming'))
  assert.ok(j.headline.length > 0)
  assert.deepEqual(j.actions, [])
})

test('checklist counts rows missing an actual accomplishment, and is honest with no rows', () => {
  const items = [{ actual_accomplishment: 'Done A' }, { actual_accomplishment: '' }, { actual_accomplishment: 'Done C' }]
  const j = journeyFor({ status: 'Targets Approved', viewer: 'employee', isOwner: true, items })
  assert.deepEqual(j.checklist, { done: 2, total: 3, text: '2 of 3 rows have an actual accomplishment' })
  assert.equal(journeyFor({ status: 'Targets Approved', viewer: 'employee', isOwner: true, items: [] }).checklist.text, 'No rows yet')
  assert.equal(journeyFor({ status: 'For Review', viewer: 'employee', isOwner: true, items }).checklist, null)
})

test('PMT Returned for Revision: only the Division Chief can act, everyone else sees a neutral line', () => {
  for (const viewer of ['employee', 'pmt', 'hr', 'admin', 'myunit']) {
    const j = journeyFor({ status: 'PMT Returned for Revision', viewer, isOwner: true })
    assert.deepEqual(j.actions, [], viewer)
    assert.notEqual(j.turn, 'you', viewer)
    assert.equal(j.headline, 'Returned by PMT to the Division Chief for revision.')
  }
  const chief = journeyFor({
    status: 'PMT Returned for Revision', viewer: 'division_chief',
    statusLogs: [{ to_status: 'PMT Returned for Revision', remarks: 'Ratings need evidence.', actor: { name: 'PMT Head' }, created_at: '2026-12-09T00:00:00Z' }],
  })
  assert.equal(chief.turn, 'you')
  assert.equal(chief.headline, 'Your turn: the PMT returned this IPCR. Read the reason above, then reopen it for revision.')
  assert.deepEqual(chief.actions, [{ key: 'reopenForRevision', label: 'Reopen for Revision', tone: 'primary' }])
  assert.equal(chief.returned.reason, 'Ratings need evidence.')
  assert.deepEqual(journeyFor({ status: 'PMT Returned for Revision', viewer: 'division_chief', isMutable: false }).actions, [])
})

test('a PMT viewer who may not sign or approve is not told it is their turn to', () => {
  const sign = journeyFor({ status: 'Approved by PMT', viewer: 'pmt', canDirectorSign: false })
  assert.equal(sign.turn, 'other')
  assert.deepEqual(sign.actions, [])
  const own = journeyFor({ status: 'Submitted to PMT', viewer: 'pmt', canApprove: false })
  assert.deepEqual(own.actions.map((a) => a.key), ['pmtReturn'])
  assert.equal(journeyFor({ status: 'Approved by PMT', viewer: 'pmt' }).turn, 'you')
})
