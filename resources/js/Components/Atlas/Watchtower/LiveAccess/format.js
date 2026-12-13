/** "just now", "4 min ago" from a unix timestamp in seconds. */
export function timeAgo(seconds) {
  const minutes = Math.floor((Date.now() / 1000 - seconds) / 60)
  return minutes < 1 ? 'just now' : `${minutes} min ago`
}

const regionNames = typeof Intl.DisplayNames === 'function' ? new Intl.DisplayNames(['en'], { type: 'region' }) : null

export const countryName = (code) => regionNames?.of(code) ?? code
