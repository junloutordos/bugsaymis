// Human-readable durations for the WatchTower: seconds up to a minute,
// then minutes ("2 min 15s"), then hours ("1 h 05 min").
export function formatDuration(totalSecs) {
  const secs = Math.max(0, Math.floor(totalSecs))
  if (secs < 60) return `${secs}s`
  const mins = Math.floor(secs / 60)
  if (mins < 60) {
    const rem = secs % 60
    return mins < 10 && rem ? `${mins} min ${rem}s` : `${mins} min`
  }
  const hours = Math.floor(mins / 60)
  if (hours < 24) return `${hours} h ${String(mins % 60).padStart(2, '0')} min`
  return `${Math.floor(hours / 24)} d ${hours % 24} h`
}

export function timeAgo(isoStr, nowMs = Date.now()) {
  if (!isoStr) return ''
  const secs = Math.floor((nowMs - new Date(isoStr).getTime()) / 1000)
  return secs < 5 ? 'just now' : `${formatDuration(secs)} ago`
}
