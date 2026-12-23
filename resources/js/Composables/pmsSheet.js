// Cell and count logic for the PMS equipment sheet. Dates are read as plain YYYY-MM-DD text,
// so no time zone can move a record into a neighbouring month.

export const MONTHS = ['Aug', 'Sept', 'Oct', 'Nov', 'Dec', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul']

export const REASONS = {
  not_found: 'Not found',
  transferred: 'Transferred',
  damaged: 'Damaged',
  for_repair: 'For repair',
  disposed: 'Disposed',
  in_use: 'In use / unavailable',
  other: 'Other',
}

export const INVENTORY_ACTIONS = {
  for_repair: 'Set status to For Repair',
  for_disposal: 'Set status to For Disposal',
  disposed: 'Set status to Disposed',
  transfer: 'Move to another room',
}

export const monthIndex = (iso) => (Number(iso.slice(5, 7)) + 4) % 12

export const formatDate = (value) => {
  if (!value) return ''
  const d = new Date(value.length === 10 ? `${value}T00:00:00` : value)
  return isNaN(d) ? '' : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

/** { monthIndex: scheduled ISO date } */
export const scheduledMonths = (dates = []) =>
  Object.fromEntries(dates.map((d) => [monthIndex(d.schedule_date), d.schedule_date]))

export const markFor = (equipment, idx) =>
  equipment.marks.filter((m) => monthIndex(m.scheduled_date ?? m.actual_date) === idx).at(-1) ?? null

export function cellFor(equipment, idx, scheduled) {
  const mark = markFor(equipment, idx)
  const date = scheduled[idx] ?? null
  if (mark) return { state: mark.outcome, mark, date }
  return { state: date && !equipment.removed ? 'scheduled' : 'empty', mark: null, date }
}

/** done | not_attended | pending, for one scheduled date */
export const itemState = (equipment, scheduledDate) =>
  (scheduledDate && markFor(equipment, monthIndex(scheduledDate))?.outcome) || 'pending'

export function periodSummary(equipments, scheduledDate) {
  const summary = { total: 0, done: 0, notAttended: 0, pending: 0 }
  for (const eq of equipments) {
    if (eq.removed) continue
    summary.total++
    const state = itemState(eq, scheduledDate)
    summary[state === 'not_attended' ? 'notAttended' : state]++
  }
  return summary
}

/** Official form: items still on the schedule, plus removed ones that already carry a record. */
export const printRows = (equipments) => equipments.filter((eq) => !eq.removed || eq.marks.length)

export function printNotes(equipments) {
  const rows = printRows(equipments)
  const label = (eq) => {
    const i = rows.indexOf(eq)
    return i === -1 ? eq.description : `No. ${i + 1} ${eq.description}`
  }
  const tail = (reason, remarks) => [REASONS[reason] ?? reason, remarks].filter(Boolean).join('; ')

  return equipments.flatMap((eq) => [
    ...eq.marks
      .filter((m) => m.outcome === 'not_attended')
      .map((m) => `${label(eq)}: not attended (${formatDate(m.scheduled_date ?? m.actual_date)}). ${tail(m.reason, m.remarks)}`),
    ...(eq.removed
      ? [`${label(eq)}: removed from schedule ${formatDate(eq.removed.at)}. ${tail(eq.removed.reason, eq.removed.remarks)}`]
      : []),
  ])
}
