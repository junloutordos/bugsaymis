// Loading state for page visits. It lives here, not in a layout, because every page renders its
// own layout: the layout that started a visit is not the one that finishes it.
import { reactive } from 'vue'
import { navigationKind } from './pageSkeleton.js'

export const createLoadingController = ({
  onChange,
  delay = 150,
  min = 300,
  now = () => Date.now(),
  setTimer = (fn, ms) => setTimeout(fn, ms),
  clearTimer = (id) => clearTimeout(id),
}) => {
  let mode = null
  let path = null
  let shownAt = 0
  let showTimer = null
  let hideTimer = null

  const set = (nextMode, nextPath) => {
    mode = nextMode
    path = nextPath
    onChange({ mode, path })
  }
  const stop = () => {
    clearTimer(showTimer)
    clearTimer(hideTimer)
    showTimer = hideTimer = null
  }

  return {
    start(kind, target) {
      stop()
      if (mode === 'page') {
        if (kind === 'page') set('page', target)
        return
      }
      if (mode === kind) return
      if (mode) set(null, null)
      showTimer = setTimer(() => {
        shownAt = now()
        set(kind, target)
      }, delay)
    },
    finish() {
      stop()
      if (!mode) return
      // Always on a timer, even with no wait: Inertia finishes an interrupted visit just before it
      // starts the next one, and that start() cancels this instead of blinking the screen.
      const wait = mode === 'page' ? Math.max(0, min - (now() - shownAt)) : 0
      hideTimer = setTimer(() => set(null, null), wait)
    },
  }
}

export const navigationLoading = reactive({ mode: null, path: null })

export const installNavigationLoading = (router, getPath = () => window.location.pathname) => {
  const controller = createLoadingController({ onChange: (state) => Object.assign(navigationLoading, state) })

  router.on('start', (event) => {
    const { visit } = event.detail
    const kind = navigationKind(visit, getPath())
    if (kind) controller.start(kind, visit.url.pathname)
  })

  // 'finish' fires for every request (success, error, cancel). Only page visits count.
  router.on('finish', (event) => {
    const { visit } = event.detail
    if (visit.method !== 'get' || visit.async) return
    controller.finish()
  })
}
