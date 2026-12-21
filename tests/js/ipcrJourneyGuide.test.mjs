import test from 'node:test'
import assert from 'node:assert/strict'
import { guideFor } from '../../resources/js/Utils/ipcrJourneyGuide.js'

const STATUSES = ['New Target', 'Returned for Revision', 'For Review', 'Targets Approved', 'Submitted for Rating', 'Rated & For PMT Review', 'Submitted to HR', 'Submitted to PMT', 'PMT Returned for Revision', 'Approved by PMT', 'Director Signed']
const VIEWERS = ['employee', 'myunit', 'division_chief', 'hr', 'pmt', 'admin']

test('every viewer and status gets a usable guide with no placeholders', () => {
  for (const viewer of VIEWERS) {
    for (const status of STATUSES) {
      const g = guideFor({ status, viewer, isOwner: viewer === 'employee' })
      assert.ok(g.title.length > 0, `${viewer} ${status} title`)
      assert.ok(g.steps.length >= 2, `${viewer} ${status} steps`)
      for (const line of [...g.steps, ...g.tips]) {
        assert.ok(typeof line === 'string' && line.trim() !== '', `${viewer} ${status} blank line`)
        assert.ok(!/undefined|\{|\}/.test(line), `${viewer} ${status}: ${line}`)
      }
    }
  }
})

test('the employee guide at Targets Approved names the real buttons and the work', () => {
  const text = guideFor({ status: 'Targets Approved', viewer: 'employee', isOwner: true }).steps.join(' ')
  assert.match(text, /accomplishment/i)
  assert.match(text, /Submit for Rating/)
})

test('the supervisor guide at For Review names approve and return', () => {
  const text = guideFor({ status: 'For Review', viewer: 'division_chief' }).steps.join(' ')
  assert.match(text, /Approve Targets/)
  assert.match(text, /Return for Revision/)
})

test('the PMT guide at Approved by PMT mentions the Director', () => {
  assert.match(guideFor({ status: 'Approved by PMT', viewer: 'pmt' }).steps.join(' '), /Director/)
})

test('unknown status or viewer falls back to the general guide', () => {
  assert.equal(guideFor({ status: 'Rejected', viewer: 'employee' }).title, 'How the IPCR works')
  assert.equal(guideFor({ status: 'New Target', viewer: 'nobody' }).title, 'How the IPCR works')
})

test('the Division Chief guide for a PMT-returned IPCR names the Reopen button; the employee is told what to expect', () => {
  const chief = guideFor({ status: 'PMT Returned for Revision', viewer: 'division_chief' }).steps.join(' ')
  assert.match(chief, /Reopen for Revision/)
  assert.match(chief, /submit(s)? for rating/i)
  const employee = guideFor({ status: 'PMT Returned for Revision', viewer: 'employee', isOwner: true }).steps.join(' ')
  assert.match(employee, /Division Chief/)
})
