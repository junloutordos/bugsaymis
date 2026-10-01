// Pure logic for "Still recording?": continuous silence → prompt → (no answer) → stop. Injectable clock.

export function createIdleGuard({ idleMs, graceMs, threshold = 0.02, now = () => Date.now() }) {
  let silentSince = null
  let promptedAt = null

  return {
    // level: 0..1 (the recorder's meter); active: false while paused. Returns what the UI should do.
    feed(level, active) {
      const t = now()
      if (!active || level >= threshold) {
        silentSince = null
        promptedAt = null
        return 'ok'
      }
      if (silentSince === null) silentSince = t
      if (promptedAt !== null) return t - promptedAt >= graceMs ? 'stop' : 'prompt'
      if (t - silentSince >= idleMs) {
        promptedAt = t
        return 'prompt'
      }
      return 'ok'
    },
    confirm() {
      silentSince = now()
      promptedAt = null
    },
  }
}
