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
