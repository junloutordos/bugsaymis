// Pure rules for the "install Atlas as a desktop app" offer. No Vue, no window: see tests/js/pwaInstall.test.mjs.

const SNOOZE_MS = 30 * 24 * 60 * 60 * 1000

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
