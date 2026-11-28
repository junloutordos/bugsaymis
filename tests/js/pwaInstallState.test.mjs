import test from 'node:test'
import assert from 'node:assert/strict'
import { createInstallController } from '../../resources/js/Utils/pwaInstallController.js'

const throwing = { getItem() { throw new Error('blocked') }, setItem() { throw new Error('blocked') } }
const memory = (seed = {}) => {
  const data = { ...seed }
  return { data, getItem: (k) => data[k] ?? null, setItem: (k, v) => { data[k] = String(v) } }
}
const installEvent = (outcome) => {
  const event = { prompts: 0, prevented: false }
  event.preventDefault = () => { event.prevented = true }
  event.prompt = async () => { event.prompts++; if (outcome === 'throw') throw new Error('nope') }
  event.userChoice = Promise.resolve({ outcome })
  return event
}
const make = (storage = memory()) => createInstallController({ storage, now: () => 1000 })

test('blocked storage does not crash, and "Not now" still holds for this visit', () => {
  const c = make(throwing)
  assert.equal(c.state.dismissedUntil, null)
  c.notNow()
  assert.ok(c.state.dismissedUntil > 1000)
})

test('snooze and installed flag survive a reload', () => {
  const storage = memory()
  make(storage).notNow()
  assert.ok(make(storage).state.dismissedUntil > 1000)
  make(storage).markInstalled()
  assert.equal(make(storage).state.installed, true)
})

test('cancelling the browser confirmation snoozes and drops the single-use event', async () => {
  for (const outcome of ['dismissed', 'throw']) {
    const c = make()
    const event = installEvent(outcome)
    c.capture(event)
    await c.install()
    assert.ok(c.state.dismissedUntil > 1000, outcome)
    assert.equal(c.state.promptEvent, null, outcome)
    assert.equal(c.state.installed, false, outcome)
  }
})

test('accepting marks Atlas installed; a second click does nothing', async () => {
  const c = make()
  const event = installEvent('accepted')
  c.capture(event)
  await Promise.all([c.install(), c.install()])
  assert.equal(event.prompts, 1)
  assert.equal(event.prevented, true)
  assert.equal(c.state.installed, true)
})

test('a new install event means Atlas was uninstalled, so the installed flag clears', () => {
  const c = make(memory({ atlas_install_done: '1' }))
  assert.equal(c.state.installed, true)
  c.capture(installEvent('accepted'))
  assert.equal(c.state.installed, false)
})

test('a successful install is confirmed exactly once, even though two browser signals report it', async () => {
  let confirmations = 0
  const c = createInstallController({ storage: memory(), now: () => 1000, onInstalled: () => { confirmations++ } })
  c.capture(installEvent('accepted'))
  await c.install()
  c.appInstalled()
  assert.equal(confirmations, 1)
  c.capture(installEvent('accepted')) // uninstalled, then installed again from the address bar
  c.appInstalled()
  assert.equal(confirmations, 2)
})

test('no confirmation for "Already installed" or a cancelled install', async () => {
  let confirmations = 0
  const c = createInstallController({ storage: memory(), now: () => 1000, onInstalled: () => { confirmations++ } })
  c.markInstalled()
  c.capture(installEvent('dismissed'))
  await c.install()
  assert.equal(confirmations, 0)
})
