import { ref } from 'vue'
import { normalizeError } from '../Utils/errors/normalizeError.js'
import { isConnectionDown } from './useConnectionStatus.js'

// Module-level state so the single ErrorPanel (mounted in app.js) and every caller share it.
const error = ref(null)
let shownAt = 0
const DEDUPE_MS = 10000

export function useErrorHandler() {
  const showError = (input, opts) => {
    const next = normalizeError(input, opts)
    // The connection banner already says it; don't stack a second "can't reach the server" popup.
    if (next.code === 'network' && isConnectionDown()) return
    // A repeat of the same failure (flaky Wi-Fi retries) must not keep replacing the visible panel.
    if (error.value && error.value.code === next.code && Date.now() - shownAt < DEDUPE_MS) return
    error.value = next
    shownAt = Date.now()
  }
  const clearError = () => { error.value = null }
  return { error, showError, clearError }
}
