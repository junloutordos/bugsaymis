// Pure rules for the "install Atlas as a desktop app" offer. No Vue, no window: see tests/js/pwaInstall.test.mjs.

const SNOOZE_MS = 30 * 24 * 60 * 60 * 1000

const isMac = (userAgent) => /Macintosh/.test(userAgent)

export function cardText(userAgent) {
  return isMac(userAgent)
    ? 'Open Atlas in its own window, right from your Dock.'
    : 'Open Atlas in its own window, from your Start menu or taskbar.'
}

/** Dialog content for the modes a button cannot finish; null otherwise. A step's `menu` is the name on screen. */
export function helpContent(mode, userAgent) {
  const title = 'Install Atlas on this computer'
  if (mode === 'safari') {
    return {
      title: 'Add Atlas to your Dock',
      steps: [
        { lead: 'In the menu bar at the top, click', menu: 'File' },
        { lead: 'Choose', menu: 'Add to Dock…' },
        { lead: 'Click', menu: 'Add' },
      ],
      note: 'Needs macOS Sonoma or later. No "Add to Dock"? Use Chrome or Edge.',
    }
  }
  if (mode === 'chromium-manual') {
    return {
      title,
      text: 'To install, click the install icon in the address bar, or use the browser menu to install this page as an app. You can also reload the page and try again.',
      note: `If you see neither, Atlas may already be installed. Check your ${isMac(userAgent) ? 'Applications folder' : 'Start menu'}.`,
    }
  }
  if (mode === 'unsupported') {
    return { title, text: "This browser can't install Atlas. Open Atlas in Google Chrome or Microsoft Edge." }
  }
  return null
}

/** Windows and Mac computers only. iPadOS reports itself as a Mac, so touch points tell them apart. */
export function isDesktopTarget(userAgent, maxTouchPoints = 0) {
  if (/Android|iPhone|iPad|iPod|Mobile/i.test(userAgent)) return false
  if (/Windows NT/.test(userAgent)) return true
  return /Macintosh/.test(userAgent) && maxTouchPoints <= 1
}

/** @returns {'hidden'|'prompt'|'safari'|'chromium-manual'|'unsupported'} */
export function installMode({ userAgent, maxTouchPoints, standalone, hasPrompt }) {
  if (standalone || !isDesktopTarget(userAgent, maxTouchPoints)) return 'hidden'
  if (hasPrompt) return 'prompt'
  if (/Chrome\//.test(userAgent)) return 'chromium-manual'
  // The user agent freezes the macOS version, so Safari 17 is the best available hint for "Add to Dock".
  const safari = /Version\/(\d+)[\d.]* Safari\//.exec(userAgent)
  return safari && Number(safari[1]) >= 17 ? 'safari' : 'unsupported'
}

export function shouldShowCard({ mode, dismissedUntil, installed, now }) {
  if (installed || (mode !== 'prompt' && mode !== 'safari')) return false
  return !(Number(dismissedUntil) > now)
}

export function snoozeUntil(now) {
  return now + SNOOZE_MS
}
