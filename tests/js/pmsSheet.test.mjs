import test from 'node:test'
import assert from 'node:assert/strict'
import { monthIndex, cellFor, periodSummary, itemState, printRows, printNotes } from '../../resources/js/Composables/pmsSheet.js'

const mark = (over) => ({ id: 1, outcome: 'done', scheduled_date: '2026-09-15', actual_date: '2026-10-02', ...over })
const item = (over) => ({ id: 1, description: 'Monitor', removed: null, marks: [], ...over })

test('months run August to July', () => {
  assert.equal(monthIndex('2026-08-01'), 0)
  assert.equal(monthIndex('2026-09-30'), 1)
  assert.equal(monthIndex('2027-07-31'), 11)
})

test('a mark sits under its scheduled month, not the month it was done', () => {
  const eq = item({ marks: [mark()] })
  assert.equal(cellFor(eq, 1, { 1: '2026-09-15' }).state, 'done')
  assert.equal(cellFor(eq, 2, { 1: '2026-09-15' }).state, 'empty')
})

test('old records without a scheduled date use the actual date', () => {
  const eq = item({ marks: [mark({ scheduled_date: null })] })
  assert.equal(cellFor(eq, 2, {}).state, 'done')
})

test('a removed item is no longer due but keeps earlier marks', () => {
  const eq = item({ removed: { reason: 'damaged' }, marks: [mark()] })
  assert.equal(cellFor(eq, 1, { 1: '2026-09-15', 7: '2027-03-15' }).state, 'done')
  assert.equal(cellFor(eq, 7, { 7: '2027-03-15' }).state, 'empty')
})

test('summary counts only items still on the schedule', () => {
  const list = [
    item({ id: 1, marks: [mark()] }),
    item({ id: 2, marks: [mark({ outcome: 'not_attended' })] }),
    item({ id: 3 }),
    item({ id: 4, removed: { reason: 'damaged' } }),
  ]
  assert.deepEqual(periodSummary(list, '2026-09-15'), { total: 3, done: 1, notAttended: 1, pending: 1 })
  assert.equal(itemState(list[2], '2026-09-15'), 'pending')
})

test('print keeps removed items that have marks and notes every exception', () => {
  const list = [
    item({ id: 1, description: 'Kept', marks: [mark({ outcome: 'not_attended', reason: 'damaged', remarks: 'Cracked' })] }),
    item({ id: 2, description: 'Gone with marks', removed: { reason: 'transferred', at: '2026-11-03T08:00:00+08:00' }, marks: [mark()] }),
    item({ id: 3, description: 'Gone untouched', removed: { reason: 'disposed', at: '2026-11-03T08:00:00+08:00' } }),
  ]
  assert.deepEqual(printRows(list).map((e) => e.id), [1, 2])
  const notes = printNotes(list)
  assert.equal(notes.length, 3)
  assert.match(notes[0], /No\. 1 Kept: not attended.*Damaged.*Cracked/)
  assert.match(notes[1], /No\. 2 Gone with marks: removed.*Transferred/)
  assert.match(notes[2], /^Gone untouched: removed.*Disposed/)
})
