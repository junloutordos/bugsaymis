// Fetches the three published documents. Each failure degrades to null so one bad file
// never blanks the page; merge.js decides what that means for the viewer.
const TIMEOUT_MS = 8000

async function getJson(path) {
  try {
    const res = await fetch(path, { cache: 'no-store', signal: AbortSignal.timeout(TIMEOUT_MS) })
    if (!res.ok) return null
    return await res.json()
  } catch {
    return null
  }
}

export async function loadAll() {
  const [status, incidents, override] = await Promise.all([
    getJson('/status.json'),
    getJson('/incidents.json'),
    getJson('/override.json'),
  ])
  return { status, incidents, override }
}

// Re-polls every 60 s; returns a stop function.
export function startPolling(onData, intervalMs = 60000) {
  let timer
  const tick = async () => onData(await loadAll())
  tick()
  timer = setInterval(tick, intervalMs)
  return () => clearInterval(timer)
}
