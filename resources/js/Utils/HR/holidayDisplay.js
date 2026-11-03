// How holidays and work suspensions show in the DTR (web and print).
// `h` is a holiday as carried on a DTR record (web: record.holiday) or in the print map
// (YYYY-MM-DD -> { name, type, coverage, label, start_time, end_time }).

const NOON = 720   // fixed AM/PM split used for half-day coverage

const TIME_FIELDS = ['time_in_am', 'time_out_am', 'time_in_pm', 'time_out_pm']

function minutes(t) {
  const [h, m] = String(t).slice(0, 5).split(':').map(Number)
  return h * 60 + m
}

export function isWorkSuspension(h) {
  return h?.type === 'work_suspension'
}

/** Which sessions (morning / afternoon) of the day the holiday or suspension covers. */
export function excusedSessions(h) {
  if (!h) return { am: false, pm: false }
  switch (h.coverage) {
    case 'am': return { am: true, pm: false }
    case 'pm': return { am: false, pm: true }
    case 'range': {
      if (!h.start_time || !h.end_time) return { am: false, pm: false }
      return { am: minutes(h.start_time) < NOON, pm: minutes(h.end_time) > NOON }
    }
    default: return { am: true, pm: true }
  }
}

/** 'WS' for an empty time cell that falls in a suspended session of a work suspension, else null. */
export function wsCellLabel(h, field) {
  if (!isWorkSuspension(h)) return null
  const session = field.endsWith('_am') ? 'am' : 'pm'
  return excusedSessions(h)[session] ? 'WS' : null
}

/** True when the record carries any punch (biometric, online or penned). */
export function hasPunch(rec) {
  return !!rec && TIME_FIELDS.some(f => rec[f] || rec['penned_' + f])
}

/** Status text for a DTR record: a whole-day suspension reads "Work Suspension" instead of "Holiday". */
export function statusOverride(rec) {
  return rec?.attendance_status === 'holiday' && isWorkSuspension(rec.holiday) ? 'Work Suspension' : null
}

/** Small chip next to the status: partial holidays, and suspensions on days the employee still reported. */
export function holidayChip(rec) {
  const h = rec?.holiday
  if (!h) return null
  const partial = h.coverage !== 'full'
  if (isWorkSuspension(h)) {
    return partial || rec.attendance_status !== 'holiday'
      ? `Work Suspension${partial ? ': ' + h.coverage_label : ''}`
      : null
  }
  return partial ? `Partial holiday: ${h.coverage_label}` : null
}

export function holidayChipTitle(rec) {
  const h = rec?.holiday
  if (!h) return ''
  const who = h.applies_to && h.applies_to !== 'all' ? ` (${h.audience_label} only)` : ''
  return `${h.name}${who}: no work expected ${String(h.coverage_label ?? '').toLowerCase()}`
}
