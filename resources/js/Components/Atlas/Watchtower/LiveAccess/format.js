/** "just now", "4 min ago", "3 hr ago", "2 days ago" from a unix timestamp in seconds. */
export function timeAgo(seconds) {
  const minutes = Math.floor((Date.now() / 1000 - seconds) / 60)
  if (minutes < 1) return 'just now'
  if (minutes < 60) return `${minutes} min ago`
  const hours = Math.floor(minutes / 60)

  return hours < 24 ? `${hours} hr ago` : `${Math.floor(hours / 24)} day${hours < 48 ? '' : 's'} ago`
}

const regionNames = typeof Intl.DisplayNames === 'function' ? new Intl.DisplayNames(['en'], { type: 'region' }) : null

export const countryName = (code) => regionNames?.of(code) ?? code
