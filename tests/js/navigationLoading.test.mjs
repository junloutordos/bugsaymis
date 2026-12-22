import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createLoadingController, installNavigationLoading, navigationLoading } from '../../resources/js/Composables/navigationLoading.js'

const harness = () => {
  let time = 0
  let id = 0
  const timers = new Map()
  const seen = []
  const controller = createLoadingController({
    onChange: (state) => seen.push({ ...state }),
    now: () => time,
    setTimer: (fn, ms) => { timers.set(++id, { fn, at: time + ms }); return id },
    clearTimer: (t) => timers.delete(t),
  })
  const tick = (ms) => {
    const end = time + ms
    for (;;) {
      const due = [...timers].filter(([, t]) => t.at <= end).sort((a, b) => a[1].at - b[1].at)[0]
      if (!due) break
      timers.delete(due[0])
      time = due[1].at
      due[1].fn()
    }
    time = end
  }
  return { controller, tick, seen, mode: () => seen.at(-1)?.mode ?? null }
}

test('a quick load never shows', () => {
  const { controller, tick, seen } = harness()
  controller.start('page', '/a'); tick(100); controller.finish(); tick(500)
  assert.ok(seen.every((s) => s.mode === null))
})

test('a slow load shows after 150 ms', () => {
  const { controller, tick, mode } = harness()
  controller.start('page', '/a'); tick(149)
  assert.equal(mode(), null)
  tick(1)
  assert.equal(mode(), 'page')
})

test('once shown it stays 300 ms', () => {
  const { controller, tick, mode } = harness()
  controller.start('page', '/a'); tick(150); controller.finish(); tick(299)
  assert.equal(mode(), 'page')
  tick(1)
  assert.equal(mode(), null)
})

test('a second click keeps the skeleton up', () => {
  const { controller, tick, seen } = harness()
  controller.start('page', '/a'); tick(150); controller.finish()
  const from = seen.length
  controller.start('page', '/b'); tick(1000)
  assert.ok(seen.slice(from).every((s) => s.mode === 'page'))
  assert.equal(seen.at(-1).path, '/b')
})

test('a second click on a slow load never drops the skeleton', () => {
  const { controller, tick, seen } = harness()
  controller.start('page', '/a'); tick(1150)
  const from = seen.length
  // Inertia finishes the interrupted visit, then starts the next one, in the same tick
  controller.finish(); controller.start('page', '/b'); tick(100)
  assert.ok(seen.slice(from).every((s) => s.mode === 'page'))
  assert.equal(seen.at(-1).path, '/b')
})

test('a new filter request does not blink the progress line', () => {
  const { controller, tick, seen } = harness()
  controller.start('refresh', '/a'); tick(1000)
  const from = seen.length
  controller.finish(); controller.start('refresh', '/a'); tick(100)
  assert.ok(seen.slice(from).every((s) => s.mode === 'refresh'))
})

test('a failed or cancelled visit clears', () => {
  const { controller, tick, mode } = harness()
  controller.start('page', '/a'); tick(1000); controller.finish(); tick(0)
  assert.equal(mode(), null)
})

test('a refresh shows and clears without a hold', () => {
  const { controller, tick, mode } = harness()
  controller.start('refresh', '/a'); tick(150)
  assert.equal(mode(), 'refresh')
  controller.finish(); tick(0)
  assert.equal(mode(), null)
})

test('a page load started during a refresh still waits its own 150 ms', () => {
  const { controller, tick, mode } = harness()
  controller.start('refresh', '/a'); tick(150); controller.finish()
  controller.start('page', '/b'); tick(150)
  assert.equal(mode(), 'page')
})

test('background and save visits are ignored', (t) => {
  t.mock.timers.enable({ apis: ['setTimeout', 'Date'] })
  const handlers = {}
  installNavigationLoading({ on: (name, fn) => { handlers[name] = fn } }, () => '/dashboard')
  const emit = (name, visit) => handlers[name]({ detail: { visit } })
  const url = new URL('http://x.test/users')

  emit('start', { method: 'get', async: false, url })
  t.mock.timers.tick(150)
  emit('start', { method: 'get', async: true, url })
  emit('finish', { method: 'get', async: true, url })
  emit('start', { method: 'post', async: false, url })
  emit('finish', { method: 'post', async: false, url })
  t.mock.timers.tick(1000)
  assert.equal(navigationLoading.mode, 'page')
  emit('finish', { method: 'get', async: false, url })
  t.mock.timers.tick(1)
  assert.equal(navigationLoading.mode, null)
})
