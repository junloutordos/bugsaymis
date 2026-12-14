// Night mode in the browser. The server sets the class on first paint; this keeps it right while
// Inertia moves between pages, when the device changes theme and when the person picks another mode.
const DARK_CHROME = '#18191C'
const LIGHT_CHROME = '#0088F0'

export function isDark(appearance, component, systemDark) {
  if (!appearance?.available) return false
  if ((appearance.excluded ?? []).some((pattern) => new RegExp(pattern).test(component ?? ''))) return false
  return appearance.mode === 'dark' || (appearance.mode === 'system' && systemDark)
}

export function applyTheme(dark) {
  document.documentElement.classList.toggle('dark', dark)
  document.querySelector('meta[name="theme-color"]')?.setAttribute('content', dark ? DARK_CHROME : LIGHT_CHROME)
  window.dispatchEvent(new CustomEvent('atlas:theme', { detail: { dark } }))
}

let lastPage = null
// The newest answer about the mode. Inertia keeps old page props in history, so Back would otherwise undo a change.
let latest = null

function remember(appearance) {
  if (!appearance?.at) return
  if (!appearance.available) latest = null // signed out or viewing as: nothing carries over
  else if (latest && appearance.at < latest.at) appearance.mode = latest.mode
  else latest = { mode: appearance.mode, at: appearance.at }
}

// A choice made here outranks every page loaded before it.
function choose(appearance, mode) {
  appearance.mode = mode
  if (latest) latest = { mode, at: latest.at + 1 }
  appearance.at = latest?.at ?? appearance.at
}

export function syncTheme(page) {
  if (page) lastPage = page
  if (!lastPage) return
  remember(lastPage.props.appearance)
  const systemDark = window.matchMedia('(prefers-color-scheme: dark)').matches
  applyTheme(isDark(lastPage.props.appearance, lastPage.component, systemDark))
}

// Printed pages and chart canvases are light, and the page follows the device while in System mode.
export function watchDevice() {
  // Optional call: Safari 13 and older have no addEventListener here.
  window.matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', () => syncTheme())
  window.addEventListener('beforeprint', () => applyTheme(false))
  window.addEventListener('afterprint', () => syncTheme())
}

// Shows the new mode at once, then saves it; a failed save puts the old one back.
export async function changeMode(page, mode, save, sync = syncTheme) {
  const previous = page.props.appearance.mode
  choose(page.props.appearance, mode)
  sync(page)
  try {
    await save(mode)
    return true
  } catch {
    choose(page.props.appearance, previous)
    sync(page)
    return false
  }
}
