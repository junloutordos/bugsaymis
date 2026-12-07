// "Show me" from a What's New slide: the modal navigates to the slide's page with ?tour=<version>:<anchor>,
// and the page layout then spotlights the element carrying data-help="<anchor>" (one step, via useHelpTour).
// If the element never shows up (no permission, collapsed UI, UI changed) nothing happens.
import { startTour } from '@/Composables/useHelpTour'

const STORE_KEY = 'whatsnew.tour'
const WAIT_MS = 3000       // how long to wait for the anchor once the screen is free
const MAX_WAIT_MS = 15000  // hard cap while another modal keeps the screen busy

/**
 * The page URL for a slide's "Show me": its route, plus ?tour= when the slide names an anchor.
 * Returns null when the route can't be built (renamed since the slide was written, needs parameters).
 */
export function buildShowMeUrl(slide, version) {
  let base
  try { base = route(slide.route) } catch { return null }
  if (!slide.anchor) return base
  return `${base}${base.includes('?') ? '&' : '?'}tour=${encodeURIComponent(`${version}:${slide.anchor}`)}`
}

// driver.js writes popover title/description as HTML, and slide text is admin-authored: escape it.
function escapeHtml(text) {
  return String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])
}

/** Remember the slide's copy for the spotlight popover on the next page. */
export function stashSpotlight(slide, version) {
  if (!slide.anchor) return
  try {
    sessionStorage.setItem(STORE_KEY, JSON.stringify({ version, anchor: slide.anchor, title: slide.title, body: slide.body || '' }))
  } catch { /* storage blocked: the page still opens, just without the spotlight */ }
}

function waitForAnchor(anchor) {
  return new Promise((resolve) => {
    const started = Date.now()
    let deadline = started + WAIT_MS
    const tick = () => {
      const found = document.querySelector(`[data-help="${CSS.escape(anchor)}"]`)
      const busy = document.querySelector('.app-modal-overlay')
      if (found && !busy) return resolve(true)
      const now = Date.now()
      if (busy) deadline = Math.max(deadline, now + WAIT_MS) // keep waiting while a modal is open
      if (now >= deadline || now - started >= MAX_WAIT_MS) return resolve(false)
      setTimeout(tick, 150)
    }
    tick()
  })
}

/** Call once when a page's layout mounts. No ?tour= param means no-op. */
export async function runPendingSpotlight() {
  const url = new URL(window.location.href)
  const param = url.searchParams.get('tour')
  if (!param) return

  // Strip the param first so a reload never replays the spotlight.
  url.searchParams.delete('tour')
  window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)

  let saved = null
  try { saved = JSON.parse(sessionStorage.getItem(STORE_KEY)) } catch { /* ignore */ }
  try { sessionStorage.removeItem(STORE_KEY) } catch { /* ignore */ }

  const [version, anchor] = param.split(':')
  if (!saved || saved.version !== version || saved.anchor !== anchor) return

  if (!(await waitForAnchor(anchor))) return
  await startTour({ steps: [{ target: anchor, title: escapeHtml(saved.title), body: escapeHtml(saved.body), side: 'bottom' }] })
}
