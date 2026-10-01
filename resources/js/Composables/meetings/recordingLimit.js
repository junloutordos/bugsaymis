// The server gives each recording a time limit (the user's remaining monthly minutes, capped per meeting).
// The client warns a minute before it and stops cleanly just before it, instead of having chunks rejected.

export function limitStatus(activeMs, limitMs, { warnMs = 60000, stopMs = 5000 } = {}) {
  if (!limitMs) return 'ok'
  const left = limitMs - activeMs
  if (left <= stopMs) return 'stop'
  if (left <= warnMs) return 'warn'
  return 'ok'
}
