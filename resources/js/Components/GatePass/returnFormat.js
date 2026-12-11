export const fmtDate = (d, opts = { month: 'short', day: 'numeric', year: 'numeric' }) =>
  d ? new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', opts) : '—'

export const plural = (n, word, many = `${word}s`) => `${n} ${n === 1 ? word : many}`

export const initials = (name = '') =>
  name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()
