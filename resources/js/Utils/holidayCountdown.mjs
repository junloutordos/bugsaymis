// "3 days 5 hours 42 minutes"; the last minute counts down in seconds, and null means the time has come.
export function countdownParts(ms) {
  if (ms <= 0) return null
  const part = (value, word) => ({ value, label: value === 1 ? word : `${word}s` })
  if (ms < 60000) return [part(Math.ceil(ms / 1000), 'second')]
  const minutes = Math.floor(ms / 60000)
  const all = [part(Math.floor(minutes / 1440), 'day'), part(Math.floor((minutes % 1440) / 60), 'hour'), part(minutes % 60, 'minute')]
  return all.slice(all.findIndex((p) => p.value > 0))
}
