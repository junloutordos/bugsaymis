import test from 'node:test'
import assert from 'node:assert/strict'
import { changeMode, isDark, syncTheme } from '../../resources/js/Utils/theme.mjs'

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
  assert.equal(meta.content, '#111A2C')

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
