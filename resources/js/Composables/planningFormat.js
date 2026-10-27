// Shared formatting for the Calendar of Activities (Philippine locale).

export const STATUS_META = {
  programmed:  { label: 'Programmed',       color: 'indigo' },
  proposed:    { label: 'Pending approval', color: 'amber' },
  rescheduled: { label: 'Rescheduled',      color: 'blue' },
  completed:   { label: 'Completed',        color: 'green' },
  cancelled:   { label: 'Cancelled',        color: 'red' },
}

export const KIND_LABEL = { activity: 'Activity', competition: 'Competition' }

export const peso = (v) =>
  '₱' + Number(v ?? 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

const toDate = (s) => new Date(s + 'T00:00:00')

/** Collapses a list of Y-m-d strings into consecutive runs: [['2027-02-08','2027-02-09'], ['2027-02-15']] */
export function dateRuns(dates = []) {
  const sorted = [...new Set(dates)].sort()
  const runs = []
  for (const d of sorted) {
    const last = runs[runs.length - 1]
    if (last && (toDate(d) - toDate(last[last.length - 1])) / 86400000 === 1) last.push(d)
    else runs.push([d])
  }
  return runs
}

function fmtRun(run) {
  const a = toDate(run[0])
  const b = toDate(run[run.length - 1])
  const md = (d) => d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
  const full = (d) => d.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
  if (run.length === 1) return full(a)
  if (a.getFullYear() !== b.getFullYear()) return `${full(a)} – ${full(b)}`
  if (a.getMonth() === b.getMonth()) return `${md(a)}–${b.getDate()}, ${a.getFullYear()}`
  return `${md(a)} – ${md(b)}, ${a.getFullYear()}`
}

export const fmtDates = (dates = []) => dateRuns(dates).map(fmtRun).join(' · ')
export const fmtRunLabel = fmtRun
