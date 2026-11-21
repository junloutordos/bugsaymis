import { ref } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'

export const inputCls = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'

/** ISO/Date value -> value for <input type="datetime-local"> (browser-local time). */
export function toLocalInput(v) {
  if (!v) return ''
  const d = new Date(v)
  if (isNaN(d)) return ''
  const p = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
}

/** datetime-local string -> ISO string with explicit offset, '' -> null. */
export function fromLocalInput(v) {
  if (!v) return null
  const d = new Date(v)
  return isNaN(d) ? null : d.toISOString()
}

/** One-per-line textarea -> trimmed array without blanks. */
export function linesToArray(v) {
  return String(v ?? '').split('\n').map((x) => x.trim()).filter((x) => x !== '')
}

/**
 * Shared save flow for group components (same behaviour as GenericGroupForm): in-flight guard, flat PUT payload,
 * per-key 422 errors (first message per key), 428 step-up cancel swallowed, emits the server's fresh group.
 * Returns refs; `errors` is keyed by setting key (the server reports array-item failures under the setting key,
 * without a line index).
 */
export function useGroupSave(getGroupKey, emit) {
  const errors = ref({})
  const saving = ref(false)

  async function save(payload) {
    if (saving.value) return false
    saving.value = true
    errors.value = {}
    try {
      const { data } = await axios.put(`/admin/settings/${getGroupKey()}`, payload)
      if (data?.group) emit('saved', data.group)
      Swal.fire({ icon: 'success', title: 'Settings saved', timer: 1800, showConfirmButton: false })
      return true
    } catch (e) {
      if (e.response?.status === 422) {
        const raw = e.response.data?.errors || {}
        errors.value = Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, [].concat(v)[0]]))
      } else if (e.response?.status !== 428) {
        Swal.fire({ icon: 'error', title: 'Could not save', text: e.response?.data?.message || 'Please try again.' })
      }
      return false
    } finally {
      saving.value = false
    }
  }

  return { errors, saving, save }
}
