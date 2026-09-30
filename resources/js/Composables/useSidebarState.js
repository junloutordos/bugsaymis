import { computed, reactive, ref, watch } from 'vue'

// Module-level state: the admin layout remounts on every Inertia visit, so
// anything that must survive navigation lives here instead of in the component.
const COLLAPSED_KEY = 'atlas.sidebar.collapsed'
const EXPANDED_KEY = 'atlas.sidebar.expanded'

const read = (storage, key, fallback) => {
  try {
    const raw = window[storage].getItem(key)
    return raw === null ? fallback : JSON.parse(raw)
  } catch {
    return fallback
  }
}

const write = (storage, key, value) => {
  try {
    window[storage].setItem(key, JSON.stringify(value))
  } catch {
    // Storage unavailable — in-memory state still holds for this page session.
  }
}

const collapsed = ref(read('localStorage', COLLAPSED_KEY, false) === true)
const expanded = reactive(read('sessionStorage', EXPANDED_KEY, {}))
const mobileOpen = ref(false)

watch(collapsed, (value) => write('localStorage', COLLAPSED_KEY, value))
watch(expanded, (value) => write('sessionStorage', EXPANDED_KEY, { ...value }), { deep: true })

// The icon-only rail exists on desktop only; the mobile drawer is always full width,
// so a persisted "collapsed" preference must not strip its labels.
const isDesktop = ref(true)
if (typeof window !== 'undefined' && window.matchMedia) {
  const mq = window.matchMedia('(min-width: 768px)')
  isDesktop.value = mq.matches
  mq.addEventListener('change', (e) => { isDesktop.value = e.matches })
}
const railCollapsed = computed(() => collapsed.value && isDesktop.value)

export function useSidebarState() {
  return { collapsed, railCollapsed, isDesktop, expanded, mobileOpen }
}
