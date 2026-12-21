import test from 'node:test'
import assert from 'node:assert/strict'
import { statusView, trackerSteps, guideSteps, removalNote, pendingRemovalIds, planLabel } from '../../resources/js/Utils/ipcrFunctionRequests.js'

test('statusView names the four statuses in words with an icon key', () => {
  assert.deepEqual(['pending', 'approved', 'declined', 'cancelled'].map((s) => statusView(s).label), ['Waiting', 'Approved', 'Declined', 'Withdrawn'])
  for (const s of ['pending', 'approved', 'declined', 'cancelled']) {
    assert.ok(statusView(s).icon, s)
    assert.ok(statusView(s).tone, s)
  }
  assert.equal(statusView('mystery').label, 'Unknown')
})

test('trackerSteps shows sent, rater reviews, added to IPCR for each outcome', () => {
  const labels = (r) => trackerSteps(r).map((s) => s.label)
  assert.deepEqual(labels({ action: 'add', status: 'pending' }), ['Sent', 'Rater reviews', 'Added to IPCR'])
  assert.deepEqual(labels({ action: 'remove', status: 'pending' }), ['Sent', 'Rater reviews', 'Removed from IPCR'])

  assert.deepEqual(trackerSteps({ action: 'add', status: 'pending' }).map((s) => s.state), ['done', 'current', 'upcoming'])
  assert.deepEqual(trackerSteps({ action: 'add', status: 'approved' }).map((s) => s.state), ['done', 'done', 'done'])
  assert.deepEqual(trackerSteps({ action: 'add', status: 'declined' }).map((s) => s.state), ['done', 'stopped', 'upcoming'])
  assert.deepEqual(trackerSteps({ action: 'add', status: 'cancelled' }).map((s) => s.state), ['done', 'stopped', 'upcoming'])
})

test('the guide is plain, names the rater and the lock, and has no placeholders', () => {
  const steps = guideSteps()
  assert.ok(steps.length >= 4)
  const text = steps.join(' ')
  assert.match(text, /rater/i)
  assert.match(text, /committee|assignment/i)
  assert.match(text, /withdraw/i)
  for (const line of steps) assert.ok(!/undefined|\{|\}/.test(line) && line.trim() !== '')
})

test('removalNote only appears for a removal request', () => {
  assert.match(removalNote({ action: 'remove' }), /accomplishment/i)
  assert.equal(removalNote({ action: 'add' }), null)
})

test('pendingRemovalIds lists the functions with a waiting removal request', () => {
  const reqs = [
    { action: 'remove', status: 'pending', employee_function_id: 4 },
    { action: 'remove', status: 'declined', employee_function_id: 5 },
    { action: 'add', status: 'pending', employee_function_id: null },
  ]
  assert.deepEqual(pendingRemovalIds(reqs), [4])
})

test('planLabel shows the id and trims a long success indicator', () => {
  assert.equal(planLabel({ id: 412, success_indicator: '100%  reports on time' }), '#412 · 100% reports on time')
  const long = 'x'.repeat(200)
  assert.ok(planLabel({ id: 1, success_indicator: long }).length <= 120)
  assert.equal(planLabel({ id: 7, success_indicator: null }), '#7')
})
