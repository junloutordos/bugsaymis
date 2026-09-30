// Pure (DOM-free) so it can be unit-tested with node:test. The recorder composable injects the real
// upload (axios) and store (IndexedDB).
export function createChunkQueue({
  upload,
  store,
  onChange = () => {},
  onPermanent = () => {},
  delays = [2000, 4000, 8000, 16000, 30000],
  sleep = (ms) => new Promise((r) => setTimeout(r, ms)),
}) {
  let pending = []
  let running = false
  let waiters = []

  const notify = () => {
    onChange({ pending: pending.length })
    if (pending.length === 0 && !running) {
      waiters.forEach((w) => w())
      waiters = []
    }
  }

  const byOrder = (a, b) => a.meetingId - b.meetingId || a.seq - b.seq

  async function run() {
    if (running) return
    running = true
    try {
      while (pending.length) {
        const next = pending[0]
        await next.persisted
        let attempt = 0
        let keepOnDisk = false
        for (;;) {
          try {
            await upload(next)
            break
          } catch (err) {
            if (err && err.permanent) {
              // The handler may answer 'keep': stop retrying in memory but leave the chunk in the
              // store, so a rejected chunk (e.g. meeting closed underneath us) is never destroyed.
              keepOnDisk = onPermanent(err, next) === 'keep'
              break
            }
            await sleep(delays[Math.min(attempt++, delays.length - 1)])
          }
        }
        pending.shift()
        if (!keepOnDisk) await store.remove(next.key).catch(() => {})
        notify()
      }
    } finally {
      running = false
      notify()
    }
  }

  return {
    get pending() {
      return pending.length
    },
    // Appended synchronously (before the store write finishes) so idle() can never miss a chunk
    // that recorder.onstop delivered a moment ago.
    push(item) {
      item.persisted = Promise.resolve(store.put(item)).catch(() => {})
      pending.push(item)
      notify()
      run()
    },
    async hydrate() {
      const stored = (await store.list()).sort(byOrder)
      const known = new Set(pending.map((p) => p.key))
      for (const s of stored) {
        if (!known.has(s.key)) pending.push({ ...s, persisted: Promise.resolve() })
      }
      pending.sort(byOrder)
      notify()
      run()
    },
    idle() {
      if (pending.length === 0 && !running) return Promise.resolve()
      return new Promise((resolve) => waiters.push(resolve))
    },
  }
}
