import { ref } from 'vue'

// Layout-level realtime + bootstrap state, created once per browser page load.
// AdminLayout remounts on every Inertia visit; keeping this at module level means
// the Echo listeners are registered once (no duplicate SOS/emergency handlers)
// and the bootstrap requests are not repeated on every navigation.
const chatUnreadCount = ref(0)
const hasActiveEmergency = ref(false)
const hasActiveSosAlert = ref(false)

// The modals that react to live events belong to the currently mounted layout.
// The layout binds them on mount and unbinds on unmount.
let handlers = {}
let startedFor = null

async function fetchChatUnread() {
  try {
    const res = await window.axios.get('/api/chat/unread-count')
    chatUnreadCount.value = res.data.unread_count ?? 0
  } catch {
    // Badge simply stays hidden.
  }
}

async function fetchEmergencyStatus() {
  try {
    const res = await window.axios.get(route('sos.emergency-status'))
    hasActiveEmergency.value = res.data.active
  } catch {
    // Fail closed — a failed bootstrap fetch must not leave the border stuck on.
    hasActiveEmergency.value = false
  }
}

async function fetchSosActiveStatus() {
  try {
    const res = await window.axios.get(route('sos.active-status'))
    hasActiveSosAlert.value = res.data.active
  } catch {
    hasActiveSosAlert.value = false
  }
}

function start({ userId, canRespond, canChat = true }) {
  const key = `${userId}:${canRespond ? 1 : 0}:${canChat ? 1 : 0}`
  if (startedFor === key) return
  startedFor = key

  // The chat routes need chat.access; asking without it is a refused request on every page load.
  if (canChat) fetchChatUnread()
  fetchEmergencyStatus()
  if (canRespond) fetchSosActiveStatus()

  if ('Notification' in window && Notification.permission === 'default') {
    Notification.requestPermission()
  }

  if (!window.Echo) return

  if (canChat) {
    window.Echo.private(`user.${userId}`).listen('.new.message', (e) => {
      if (!route().current('chat.index')) chatUnreadCount.value += 1

      if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
        new Notification(`New message from ${e.message?.sender_name ?? 'Someone'}`, {
          body: e.message?.body || '📎 Attachment',
          icon: '/favicon.ico',
        })
      }
    })
  }

  window.Echo.private('emergency-alerts')
    .listen('.emergency.alert.broadcast', (payload) => {
      handlers.onEmergencyAlert?.(payload)
      hasActiveEmergency.value = true
    })
    .listen('.emergency.alert.resolved', () => {
      // Re-fetch rather than blindly clearing — another alert may still be active.
      fetchEmergencyStatus()
    })

  if (canRespond) {
    window.Echo.private('sos-responders')
      .listen('.sos.alert.triggered', (payload) => {
        handlers.onSosAlert?.(payload)
        hasActiveSosAlert.value = true
      })
      .listen('.sos.alert.updated', () => fetchSosActiveStatus())
  }
}

export function useLayoutRealtime() {
  return {
    chatUnreadCount,
    hasActiveEmergency,
    hasActiveSosAlert,
    start,
    bind: (next) => { handlers = next },
    unbind: () => { handlers = {} },
  }
}
