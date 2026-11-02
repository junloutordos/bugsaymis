import { reactive } from 'vue'

// One drawer for the whole app (mounted once in app.js); the Help menu and the error panel both open it.
export const reportDrawer = reactive({ open: false, prefill: null, context: null })

export function openReport({ prefill = null, context = null } = {}) {
  reportDrawer.prefill = prefill
  reportDrawer.context = context
  reportDrawer.open = true
}

export function closeReport() {
  reportDrawer.open = false
}
