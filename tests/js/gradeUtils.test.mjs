import test from 'node:test'
import assert from 'node:assert/strict'
import { truncateGrade, computeRunningGrade, computeFinalGrade, fmtGE } from '../../resources/js/Utils/ClassRecord/gradeUtils.js'

// Mirrors tests/Unit/GradeComputationServiceTest.php — STA-9: truncate, never round.
test('truncateGrade truncates to 2dp and survives float error', () => {
  assert.equal(truncateGrade(1.811), 1.81)
  assert.equal(truncateGrade(1.856), 1.85)
  assert.equal(truncateGrade(1.15), 1.15)
  assert.equal(truncateGrade(2.3), 2.3)
  assert.equal(truncateGrade(1.999), 1.99)
})

test('running grade is truncated for Q1 and rolling quarters', () => {
  assert.equal(computeRunningGrade(1.856, null, 1), 1.85)
  assert.equal(computeRunningGrade(2.06, 1.98, 3), 2.03)
})

test('annual final is truncated', () => {
  assert.equal(computeFinalGrade(1.811, 1.856, 1.8, 1.9, []).finalGE, 1.84)
})

test('fmtGE displays truncated 2dp', () => {
  assert.equal(fmtGE(1.856), '1.85')
  assert.equal(fmtGE(null), '—')
})

// ── CIM 4.6 Rev 2 (V2) — mirrors tests/Unit/GradeComputationServiceV2Test.php ──
import { percentToGradeEquivalent, transmuteAverage, computeCumulativeGrade, computeStudentGrade } from '../../resources/js/Utils/ClassRecord/gradeUtils.js'

test('V2 percent → GE follows §3.3 at the boundaries', () => {
  const ge = p => percentToGradeEquivalent(p).gradeEquivalent
  assert.equal(ge(96), 1.0); assert.equal(ge(95.99), 1.25); assert.equal(ge(90), 1.25)
  assert.equal(ge(89.99), 1.5); assert.equal(ge(84), 1.5); assert.equal(ge(83.99), 1.75)
  assert.equal(ge(55), 2.75); assert.equal(ge(54.99), 3.0); assert.equal(ge(50), 3.0)
  assert.equal(ge(49.99), 4.0); assert.equal(ge(40), 4.0); assert.equal(ge(39.99), 5.0)
  assert.equal(percentToGradeEquivalent(90).adjectivalEquivalent, 'Very Good')
})

test('V2 transmutation follows §3.2 at the boundaries', () => {
  assert.equal(transmuteAverage(1125), 1.0); assert.equal(transmuteAverage(1126), 1.25)
  assert.equal(transmuteAverage(2876), 3.0); assert.equal(transmuteAverage(3500), 3.0)
  assert.equal(transmuteAverage(3501), 4.0); assert.equal(transmuteAverage(4500), 4.0)
  assert.equal(transmuteAverage(4501), 5.0)
})

test('V2 cumulative: Q1 1.50, Q2 1.75 → average 1.666 (truncated) → Final 1.75', () => {
  const r = computeCumulativeGrade(1.75, 1.5, 2)
  assert.equal(r.average, 1.666)
  assert.equal(r.runningGrade, 1.75)
  assert.equal(r.currentWeighted, 1.1667)
  assert.equal(r.previousWeighted, 0.5)
})

test('V2 cumulative: Q3 carries the transmuted Q2 Final Grade; exact thirds are exact', () => {
  assert.equal(computeCumulativeGrade(1.25, 1.75, 3).average, 1.416)
  assert.equal(computeCumulativeGrade(1.25, 1.75, 3).runningGrade, 1.5)
  assert.equal(computeCumulativeGrade(1.5, 1.5, 2).average, 1.5)
  assert.equal(computeCumulativeGrade(3.0, 3.0, 4).average, 3.0)
  assert.equal(computeCumulativeGrade(1.0, null, 2).runningGrade, 2.25)   // missing previous = 5.00
})

test('V2 computeStudentGrade end to end (Q1 86% then Q2 78%)', () => {
  const cats = [{ id: 1, code: 'ALL', weight: 1, assessments: [{ id: 1, maxScore: 100 }] }]
  const q1 = computeStudentGrade(cats, { 1: 86 }, [], null, 1, 'v2')
  assert.equal(q1.gradeEquivalent, 1.5); assert.equal(q1.runningGrade, 1.5)
  const q2 = computeStudentGrade(cats, { 1: 78 }, [], q1.runningGrade, 2, 'v2')
  assert.equal(q2.gradeEquivalent, 1.75); assert.equal(q2.average, 1.666); assert.equal(q2.runningGrade, 1.75)
})
