import test from 'node:test'
import assert from 'node:assert/strict'
import { draftFor, groupRows, progress, previewAverage, sentBackTitle } from '../../resources/js/Utils/rowRating.js'

const col = (key, weight = 1) => ({ key, label: key, weight })
const base = { plan_off: [], columns: [col('quality'), col('efficiency'), col('timeliness')], student_eval: null, state: 'open' }
const row = (over) => ({ ...base, ...over })

test('average skips columns that are not applicable', () => {
  assert.equal(previewAverage(row({}), { quality: 5, timeliness: 4 }, ['efficiency']), 4.5)
  assert.equal(previewAverage(row({ plan_off: ['efficiency'] }), { quality: 5, timeliness: 4 }, []), 4.5)
})

test('average is empty until every applicable column has a score', () => {
  assert.equal(previewAverage(row({}), { quality: 5, timeliness: 4 }, []), null)
  assert.equal(previewAverage(row({}), {}, ['quality', 'efficiency', 'timeliness']), null)
})

test('rubric weights are shared among what applies', () => {
  const rubric = row({ columns: [col('student_feedback', 30), col('supervisor_feedback', 20), col('im_development', 20), col('timeliness', 30)] })
  assert.equal(previewAverage(rubric, { student_feedback: 5, supervisor_feedback: 4, timeliness: 3 }, ['im_development']), 4)
})

test('the student evaluation supplies quality, and waits when it has not arrived', () => {
  assert.equal(previewAverage(row({ student_eval: { value: 5 } }), { efficiency: 4, timeliness: 3 }, []), 4)
  assert.equal(previewAverage(row({ student_eval: { value: null } }), { efficiency: 4, timeliness: 3 }, []), null)
})

test('progress counts rated and not applicable rows as done', () => {
  const rows = ['rated', 'not_applicable', 'na_pending', 'open'].map((state) => row({ state }))
  assert.deepEqual(progress(rows), { done: 3, total: 4 })
})

test('rows group by the same target across people, or by person', () => {
  const rows = [
    row({ id: 1, target: 'Report on time', person: { id: 2, name: 'Ben' } }),
    row({ id: 2, target: 'Report on time', person: { id: 1, name: 'Ana' } }),
    row({ id: 3, target: null, label: 'Club', person: { id: 1, name: 'Ana' } }),
  ]
  assert.deepEqual(groupRows(rows, 'target').map((g) => [g.title, g.rows.map((r) => r.id)]), [['Club', [3]], ['Report on time', [2, 1]]])
  assert.deepEqual(groupRows(rows, 'person').map((g) => [g.title, g.rows.map((r) => r.id)]), [['Ana', [2, 3]], ['Ben', [1]]])
})

test('unsaved entries survive the row being drawn again', () => {
  const store = {}
  const shown = row({ type: 'core', id: 1, columns: [{ ...col('quality'), score: null }], na_columns: [], remarks: null })
  draftFor(store, shown).scores.quality = 4

  assert.equal(draftFor(store, shown).scores.quality, 4)
})

test('a row whose saved values changed starts from the saved values', () => {
  const store = {}
  const before = row({ type: 'core', id: 1, columns: [{ ...col('quality'), score: null }], na_columns: [], remarks: null })
  draftFor(store, before).scores.quality = 4
  const after = { ...before, columns: [{ ...col('quality'), score: 2 }], remarks: 'seen' }

  assert.equal(draftFor(store, after).scores.quality, 2)
  assert.equal(draftFor(store, after).remarks, 'seen')
})

test('a sent back banner speaks to whoever is reading it', () => {
  assert.equal(sentBackTitle(true, 'Ana', 'Ben'), 'Sent back to you by Ana')
  assert.equal(sentBackTitle(false, 'Ana', 'Ben'), 'Sent back to Ben by Ana')
  assert.equal(sentBackTitle(false, null, null), 'Sent back to the employee')
})
