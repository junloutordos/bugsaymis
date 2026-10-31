import { ref, readonly } from 'vue'

// Module-level state: one monitor shared by the banner and any caller.
// status: 'online' | 'offline' | 'recovered' (green "back online" flash)
const status = ref('online')
const checking = ref(false)

const HEARTBEAT_MS = 30000
const RETRY_MS = 5000
const TIMEOUT_MS = 5000
const FAILS_TO_DOWN = 2
const RECOVERED_MS = 3000

let started = false
let timer = null
let fails = 0
let recoveredTimer = null

const probe = async () => {
  const ctrl = new AbortController()
  const t = setTimeout(() => ctrl.abort(), TIMEOUT_MS)
  try {
    const res = await fetch(`/health?_=${Date.now()}`, { cache: 'no-store', credentials: 'omit', signal: ctrl.signal })
    return res.ok
  } catch {
    return false
  } finally {
    clearTimeout(t)
  }
}

const setDown = () => {
  clearTimeout(recoveredTimer)
  status.value = 'offline'
}

const setUp = () => {
  fails = 0
  if (status.value === 'offline') {
    status.value = 'recovered'
    clearTimeout(recoveredTimer)
    recoveredTimer = setTimeout(() => { if (status.value === 'recovered') status.value = 'online' }, RECOVERED_MS)
  }
}

const schedule = () => {
  clearTimeout(timer)
  timer = setTimeout(check, status.value === 'offline' ? RETRY_MS : HEARTBEAT_MS)
}

async function check() {
  clearTimeout(timer)
  // Don't spend requests on a hidden tab; the visibilitychange handler re-checks on return.
  if (document.visibilityState === 'hidden' && status.value !== 'offline') { schedule(); return }
  checking.value = true
  const ok = await probe()
  checking.value = false
  if (ok) setUp()
  else if (++fails >= FAILS_TO_DOWN || status.value === 'offline') setDown()
  schedule()
}

// Called when a real request failed with no response: confirm quickly instead of waiting for the heartbeat.
export function reportNetworkFailure() {
  if (!started) return
  fails = Math.max(fails, FAILS_TO_DOWN - 1)
  check()
}

export function isConnectionDown() {
  return status.value === 'offline'
}

export function startConnectionMonitor() {
  if (started || typeof window === 'undefined') return
  started = true
  window.addEventListener('offline', () => { fails = FAILS_TO_DOWN; setDown(); check() })
  window.addEventListener('online', () => check())
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') check() })
  if (navigator.onLine === false) setDown()
  schedule()
}

export function useConnectionStatus() {
  return { status: readonly(status), checking: readonly(checking), retryNow: check }
}
