import { ref } from 'vue'
import { normalizeError } from '@/Utils/errors/normalizeError'

// Module-level state so the single ErrorPanel (mounted in app.js) and every caller share it.
const error = ref(null)

export function useErrorHandler() {
  const showError = (input) => { error.value = normalizeError(input) }
  const clearError = () => { error.value = null }
  return { error, showError, clearError }
}
