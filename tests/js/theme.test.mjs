import test from 'node:test'
import assert from 'node:assert/strict'
import { changeMode, isDark, syncTheme, watchDevice } from '../../resources/js/Utils/theme.mjs'

const excluded = ['^Auth/', 'Print']
const appearance = (mode, available = true) => ({ mode, available, excluded })

test('dark follows the saved mode', () => {
  assert.equal(isDark(appearance('dark'), 'Dashboard', false), true)
  assert.equal(isDark(appearance('light'), 'Dashboard', true), false)
})

test('system mode follows the device', () => {
  assert.equal(isDark(appearance('system'), 'Dashboard', true), true)
  assert.equal(isDark(appearance('system'), 'Dashboard', false), false)
})

test('excluded, unavailable and signed-out pages are light', () => {
  assert.equal(isDark(appearance('dark'), 'HR/Leave/PrintForm', true), false)
  assert.equal(isDark(appearance('dark', false), 'Dashboard', true), false)
  assert.equal(isDark(undefined, 'Auth/Login', true), false)
})

test('syncTheme follows navigation and device changes', () => {
  const classes = new Set()
  const meta = {}
  const device = { matches: false }
  globalThis.document = {
    documentElement: { classList: { toggle: (c, on) => (on ? classes.add(c) : classes.delete(c)) } },
    querySelector: () => ({ setAttribute: (k, v) => { meta[k] = v } }),
  }
  globalThis.window = { matchMedia: () => device, dispatchEvent: () => {} }
  const page = (component, mode) => ({ component, props: { appearance: appearance(mode) } })

  syncTheme(page('Dashboard', 'dark'))
  assert.ok(classes.has('dark'))
  assert.equal(meta.content, '#18191C')

  syncTheme(page('HR/Leave/PrintForm', 'dark'))
  assert.ok(!classes.has('dark'))
  assert.equal(meta.content, '#0088F0')

  syncTheme(page('Dashboard', 'system'))
  assert.ok(!classes.has('dark'))
  device.matches = true
  syncTheme() // the device switched theme; same page
  assert.ok(classes.has('dark'))

  delete globalThis.document
  delete globalThis.window
})

test('changeMode keeps the new mode when the save works', async () => {
  const page = { component: 'Dashboard', props: { appearance: appearance('light') } }
  const seen = []
  const ok = await changeMode(page, 'dark', async () => {}, (p) => seen.push(p.props.appearance.mode))
  assert.equal(ok, true)
  assert.equal(page.props.appearance.mode, 'dark')
  assert.deepEqual(seen, ['dark'])
})

test('changeMode puts the old theme back when the save fails', async () => {
  const page = { component: 'Dashboard', props: { appearance: appearance('light') } }
  const seen = []
  const ok = await changeMode(page, 'dark', async () => { throw new Error('offline') }, (p) => seen.push(p.props.appearance.mode))
  assert.equal(ok, false)
  assert.equal(page.props.appearance.mode, 'light')
  assert.deepEqual(seen, ['dark', 'light'])
})

// Just enough of a browser for syncTheme and watchDevice.
function fakeBrowser(device) {
  const classes = new Set()
  const listeners = {}
  globalThis.document = {
    documentElement: { classList: { toggle: (c, on) => (on ? classes.add(c) : classes.delete(c)) } },
    querySelector: () => null,
  }
  globalThis.window = { matchMedia: () => device, dispatchEvent: () => {}, addEventListener: (name, fn) => { listeners[name] = fn } }
  return { classes, listeners }
}
const visit = (mode, at, available = true) => ({ component: 'Dashboard', props: { appearance: { mode, at, available, excluded } } })

test('Back and Forward keep the mode chosen since that page was first opened', async () => {
  const { classes } = fakeBrowser({ matches: false })
  const first = visit('light', 1000)
  syncTheme(first)
  const second = visit('light', 2000)
  syncTheme(second)
  await changeMode(second, 'dark', async () => {})

  const restored = visit('light', 1000) // Inertia replays the props held in history
  syncTheme(restored)
  assert.ok(classes.has('dark'))
  assert.equal(restored.props.appearance.mode, 'dark')

  syncTheme(visit('light', 3000)) // a newer answer from the server wins
  assert.ok(!classes.has('dark'))

  syncTheme(visit('light', 4000, false)) // signed out: nothing is remembered for the next person
  const next = visit('system', 500)
  syncTheme(next)
  assert.equal(next.props.appearance.mode, 'system')
})

test('printing is light, and the theme returns afterwards', () => {
  const { classes, listeners } = fakeBrowser({ matches: false })
  watchDevice()
  syncTheme(visit('dark', 9000))
  listeners.beforeprint()
  assert.ok(!classes.has('dark'))
  listeners.afterprint()
  assert.ok(classes.has('dark'))
})

test('watching the device does not crash a browser without media query events', () => {
  fakeBrowser({ matches: false }) // Safari 13: MediaQueryList has no addEventListener
  assert.doesNotThrow(() => watchDevice())
})
