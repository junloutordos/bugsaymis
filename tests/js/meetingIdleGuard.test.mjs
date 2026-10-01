import test from 'node:test'
import assert from 'node:assert/strict'
import { createIdleGuard } from '../../resources/js/Composables/meetings/idleGuard.js'

const clock = () => { let t = 0; return { now: () => t, tick: (ms) => { t += ms } } }
const MIN = 60000

test('stays ok while there is sound', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  for (let i = 0; i < 40; i++) { c.tick(MIN); assert.equal(g.feed(0.3, true), 'ok') }
})

test('prompts after the idle time of continuous silence, then stops after the grace period', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  assert.equal(g.feed(0, true), 'ok')
  c.tick(14 * MIN); assert.equal(g.feed(0, true), 'ok')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'prompt')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'prompt')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'stop')
})

test('speech resets the silence timer and cancels a prompt', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  g.feed(0, true); c.tick(15 * MIN)
  assert.equal(g.feed(0, true), 'prompt')
  c.tick(30000); assert.equal(g.feed(0.2, true), 'ok')
  c.tick(14 * MIN); assert.equal(g.feed(0, true), 'ok')
})

test('a paused recording never counts as idle', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  g.feed(0, true); c.tick(20 * MIN)
  assert.equal(g.feed(0, false), 'ok')
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'ok')   // the clock restarts after the pause
})

test('confirm() restarts the idle clock', () => {
  const c = clock()
  const g = createIdleGuard({ idleMs: 15 * MIN, graceMs: 2 * MIN, now: c.now })
  g.feed(0, true); c.tick(15 * MIN)
  assert.equal(g.feed(0, true), 'prompt')
  g.confirm()
  c.tick(1 * MIN); assert.equal(g.feed(0, true), 'ok')
})
