import { ref, onMounted, onBeforeUnmount, watch } from 'vue'

/**
 * Lazy JSON fetch for a WatchTower tab. RETURNS refs (data, loading, error, updatedAt) and a refresh().
 *   urlFn    — () => route(...)  (called on every fetch so it can read reactive params)
 *   paramsFn — () => ({ days: 30 })  optional; a change in its value refetches
 *   options  — { every: ms, enabled: () => bool }  optional auto-refresh, paused while the browser tab is hidden
 *              or while enabled() says the section is not on screen
 */
export function useWatchData(urlFn, paramsFn = () => ({}), options = {}) {
  const data = ref(null)
  const loading = ref(false)
  const error = ref(null)
  const updatedAt = ref(null)
  let timer = null

  async function refresh() {
    loading.value = true
    error.value = null
    try {
      const res = await window.axios.get(urlFn(), { params: paramsFn() })
      data.value = res.data
      updatedAt.value = new Date()
    } catch (e) {
      error.value = e?.response?.status === 403 ? 'You do not have access to this section.' : 'Could not load this section. Try Refresh.'
    } finally {
      loading.value = false
    }
  }

  onMounted(() => {
    refresh()
    if (options.every) {
      timer = setInterval(() => { if (!document.hidden && (options.enabled?.() ?? true)) refresh() }, options.every)
    }
  })
  onBeforeUnmount(() => timer && clearInterval(timer))
  watch(() => JSON.stringify(paramsFn()), refresh)

  return { data, loading, error, updatedAt, refresh }
}
