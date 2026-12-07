// Formatting helpers for the WatchTower command center (Philippine locale, USD as billed by AWS).
export const usd = (n, digits = 2) => {
  const v = Number(n ?? 0)
  return (v < 0 ? '-$' : '$') + Math.abs(v).toLocaleString('en-PH', { minimumFractionDigits: digits, maximumFractionDigits: digits })
}

export const num = (n) => Number(n ?? 0).toLocaleString('en-PH')

export const signedPct = (n) => (n === null || n === undefined ? '—' : `${n > 0 ? '+' : ''}${Number(n).toFixed(1)}%`)

export const hourLabel = (h) => `${String(h).padStart(2, '0')}:00`

export const shortDate = (ymd) =>
  new Date(`${ymd}T00:00:00`).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

export const dateTime = (iso) =>
  new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
