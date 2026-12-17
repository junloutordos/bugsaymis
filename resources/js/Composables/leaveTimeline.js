// Pure helpers for the Leave Monitor timeline: turn a leave row's dates into bars over a window of day columns.

const isWeekend = (iso) => {
  const d = new Date(`${iso}T00:00:00Z`).getUTCDay()
  return d === 0 || d === 6
}

/**
 * @param {{ window_dates: string[], recalled_dates?: string[] }} row  dates inside the window (leave that stays / days recalled)
 * @param {string[]} days  the window's ISO dates, one per column
 * @returns {{ start: number, span: number, recalled: boolean }[]}  weekends between two dates of the same kind do not split a bar
 */
export function buildBars(row, days) {
  const col = new Map(days.map((d, i) => [d, i]))
  const kinds = new Array(days.length).fill(null)
  for (const d of row.window_dates ?? []) if (col.has(d)) kinds[col.get(d)] = 'leave'
  for (const d of row.recalled_dates ?? []) if (col.has(d)) kinds[col.get(d)] = 'recalled'

  const bars = []
  let i = 0
  while (i < kinds.length) {
    const kind = kinds[i]
    if (!kind) { i++; continue }
    let last = i
    for (let j = i + 1; j < kinds.length; j++) {
      if (kinds[j] === kind) { last = j; continue }
      if (kinds[j] === null && isWeekend(days[j])) continue   // skip over a weekend and see what follows
      break
    }
    bars.push({ start: i, span: last - i + 1, recalled: kind === 'recalled' })
    i = last + 1
  }
  return bars
}

/** vacation (VL, Force Leave) · sick (SL, SL-VAWC …) · other */
export function typeFamily(code) {
  if (code === 'VL' || code === 'FL') return 'vacation'
  if (typeof code === 'string' && code.startsWith('SL')) return 'sick'
  return 'other'
}

export const fmtDay = (iso, opts = { month: 'short', day: 'numeric' }) =>
  new Date(`${iso}T00:00:00`).toLocaleDateString('en-PH', opts)

/** "Dec 21 – 23" style summary of a list of ISO dates */
export function fmtDates(dates) {
  const list = [...(dates ?? [])].sort()
  if (!list.length) return '—'
  if (list.length === 1) return fmtDay(list[0], { month: 'short', day: 'numeric', year: 'numeric' })
  return `${fmtDay(list[0])} – ${fmtDay(list[list.length - 1], { month: 'short', day: 'numeric', year: 'numeric' })}${list.length > 2 ? ` · ${list.length} dates` : ''}`
}
