// Install state and actions, kept free of Vue and window so Node can test them.
import { snoozeUntil } from './pwaInstall.js'

const DISMISSED_KEY = 'atlas_install_dismissed_until'
const DONE_KEY = 'atlas_install_done'

/** `wrap` lets the composable pass Vue's reactive(). Storage may throw (private windows), so memory is the truth. */
export function createInstallController({ storage, now = Date.now, wrap = (state) => state, onInstalled = () => {} }) {
  let announced = false
  const read = (key) => {
    try { return storage.getItem(key) } catch { return null }
  }
  const write = (key, value) => {
    try { storage.setItem(key, value) } catch { /* the in-memory state still applies for this visit */ }
  }

  const state = wrap({
    promptEvent: null,
    dismissedUntil: Number(read(DISMISSED_KEY)) || null,
    installed: read(DONE_KEY) === '1',
  })

  const setInstalled = (installed) => {
    state.installed = installed
    write(DONE_KEY, installed ? '1' : '0')
  }

  const notNow = () => {
    state.dismissedUntil = snoozeUntil(now())
    write(DISMISSED_KEY, String(state.dismissedUntil))
  }

  const markInstalled = () => {
    state.promptEvent = null
    setInstalled(true)
  }

  /** A real install just happened. "accepted" and the appinstalled event both report it, so announce once. */
  const appInstalled = () => {
    markInstalled()
    if (announced) return
    announced = true
    onInstalled()
  }

  return {
    state,
    notNow,
    markInstalled,
    appInstalled,
    /** The browser only offers this when Atlas is not installed, so an old "installed" flag is stale. */
    capture(event) {
      event.preventDefault()
      announced = false
      state.promptEvent = event
      if (state.installed) setInstalled(false)
    },
    async install() {
      const event = state.promptEvent
      if (!event) return
      state.promptEvent = null // single-use, and a double click must not prompt twice
      try {
        await event.prompt()
        const { outcome } = await event.userChoice
        if (outcome === 'accepted') appInstalled()
        else notNow()
      } catch {
        notNow()
      }
    },
  }
}
