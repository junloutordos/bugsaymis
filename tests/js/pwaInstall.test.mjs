import test from 'node:test'
import assert from 'node:assert/strict'
import { HELP_COPY, installMode, isDesktopTarget, shouldShowCard, snoozeUntil } from '../../resources/js/Utils/pwaInstall.js'

const WIN = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'
const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'
const BLINK = 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0'
const CHROME_WIN = `${WIN} ${BLINK} Safari/537.36`
const EDGE_WIN = `${WIN} ${BLINK} Safari/537.36 Edg/140.0.0.0`
const CHROME_MAC = `${MAC} ${BLINK} Safari/537.36`
const SAFARI17_MAC = `${MAC} AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15`
const SAFARI16_MAC = `${MAC} AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.6 Safari/605.1.15`
const FIREFOX_MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:140.0) Gecko/20100101 Firefox/140.0'
const FIREFOX_WIN = `${WIN.slice(0, -1)}; rv:140.0) Gecko/20100101 Firefox/140.0`
const CHROME_ANDROID = `Mozilla/5.0 (Linux; Android 10; K) ${BLINK} Mobile Safari/537.36`
const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1'
const CHROME_LINUX = `Mozilla/5.0 (X11; Linux x86_64) ${BLINK} Safari/537.36`

const mode = (userAgent, over = {}) => installMode({ userAgent, maxTouchPoints: 0, standalone: false, hasPrompt: false, ...over })

test('already running as an app → hidden', () => {
  for (const ua of [CHROME_WIN, SAFARI17_MAC, FIREFOX_WIN]) assert.equal(mode(ua, { standalone: true, hasPrompt: true }), 'hidden')
})

test('phones, tablets (iPad poses as a Mac) and Linux → hidden, even with an install event', () => {
  for (const ua of [CHROME_ANDROID, SAFARI_IPHONE, CHROME_LINUX]) assert.equal(mode(ua, { hasPrompt: true }), 'hidden', ua)
  assert.equal(mode(SAFARI17_MAC, { maxTouchPoints: 5, hasPrompt: true }), 'hidden')
  assert.equal(isDesktopTarget(SAFARI17_MAC, 5), false)
  assert.equal(isDesktopTarget(CHROME_WIN, 10), true, 'Windows touch laptops are still computers')
})

test('Chrome and Edge with the install event → prompt', () => {
  for (const ua of [CHROME_WIN, CHROME_MAC, EDGE_WIN]) assert.equal(mode(ua, { hasPrompt: true }), 'prompt', ua)
})

test('Chrome without the install event (maybe already installed) → chromium-manual', () => {
  assert.equal(mode(CHROME_WIN), 'chromium-manual')
})

test('Safari 17+ → safari instructions; older Safari and Firefox → unsupported', () => {
  assert.equal(mode(SAFARI17_MAC), 'safari')
  for (const ua of [SAFARI16_MAC, FIREFOX_MAC, FIREFOX_WIN]) assert.equal(mode(ua), 'unsupported', ua)
})

test('card shows only when one click or short instructions can finish the install', () => {
  const show = (m, over = {}) => shouldShowCard({ mode: m, dismissedUntil: null, installed: false, now: 1000, ...over })
  assert.equal(show('prompt'), true)
  assert.equal(show('safari'), true)
  for (const m of ['hidden', 'chromium-manual', 'unsupported']) assert.equal(show(m), false, m)
  assert.equal(show('prompt', { installed: true }), false)
  assert.equal(show('safari', { dismissedUntil: 5000, now: 4999 }), false)
  assert.equal(show('safari', { dismissedUntil: 5000, now: 5000 }), true)
})

test('a missing or corrupt stored snooze counts as never dismissed', () => {
  for (const dismissedUntil of [null, NaN, 'junk', undefined]) {
    assert.equal(shouldShowCard({ mode: 'prompt', dismissedUntil, installed: false, now: 1000 }), true, String(dismissedUntil))
  }
})

test('"Not now" snoozes for 30 days', () => {
  assert.equal(snoozeUntil(1000), 1000 + 30 * 24 * 60 * 60 * 1000)
})

test('retry after cancelling: the Chrome help leads with how to install, not "already installed"', () => {
  const copy = HELP_COPY['chromium-manual']
  assert.match(copy, /^To install, click the install icon in the address bar/)
  assert.ok(copy.indexOf('already be installed') > copy.indexOf('address bar'))
})
