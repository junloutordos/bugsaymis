import test from 'node:test'
import assert from 'node:assert/strict'
import { limitStatus } from '../../resources/js/Composables/meetings/recordingLimit.js'

const MIN = 60000

test('no limit means never warn or stop', () => {
  assert.equal(limitStatus(10 * 60 * MIN, null), 'ok')
  assert.equal(limitStatus(10 * 60 * MIN, 0), 'ok')
})

test('ok until a minute before the limit, then warn, then stop in the last seconds', () => {
  assert.equal(limitStatus(10 * MIN, 12 * MIN), 'ok')
  assert.equal(limitStatus(11 * MIN, 12 * MIN), 'warn')            // exactly 1 min left
  assert.equal(limitStatus(11.5 * MIN, 12 * MIN), 'warn')
  assert.equal(limitStatus(12 * MIN - 5000, 12 * MIN), 'stop')     // 5 s left
  assert.equal(limitStatus(13 * MIN, 12 * MIN), 'stop')
})
