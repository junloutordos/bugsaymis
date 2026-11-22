import { reactive, computed } from 'vue'
import { router } from '@inertiajs/vue3'

/**
 * Server-side datatable state: filters, sort and URL building shared by the list, export and print links.
 *
 * @param {string} routeName   Inertia list route
 * @param {object} initial     starting filter values (all strings)
 * @param {object} fixed       params always sent but not user-editable (e.g. tab / kind)
 */
export function useTableQuery(routeName, initial, fixed = () => ({})) {
  const filters = reactive({ ...initial })

  const params = () => {
    const out = { ...fixed() }
    Object.entries(filters).forEach(([k, v]) => { if (v !== '' && v != null) out[k] = v })
    return out
  }

  const apply = (extra = {}) => router.get(route(routeName), { ...params(), ...extra }, { preserveState: true, preserveScroll: true })

  const setSort = (key) => {
    if (filters.sort === key) filters.dir = filters.dir === 'asc' ? 'desc' : 'asc'
    else { filters.sort = key; filters.dir = 'asc' }
    apply()
  }

  const reset = (keys) => { keys.forEach((k) => { filters[k] = '' }); apply() }

  const activeCount = (keys) => computed(() => keys.filter((k) => filters[k] !== '' && filters[k] != null).length)

  const url = (name, extra = {}) => {
    const qs = new URLSearchParams({ ...params(), ...extra }).toString()
    return `${route(name)}${qs ? `?${qs}` : ''}`
  }

  return { filters, params, apply, setSort, reset, activeCount, url }
}
