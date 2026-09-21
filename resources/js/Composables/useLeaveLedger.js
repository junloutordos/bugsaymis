/**
 * Shared, pure helpers for the Leave Credit Ledger pages
 * (HR/Leave/Reports/Ledger.vue, HR/Leave/Credits/Ledger.vue and
 * Components/LeaveLedger/TransactionTable.vue).
 */

// AppBadge colour per transaction type
const TX_BADGE = {
  INITIAL:      'purple',
  ACCRUAL:      'green',
  DEDUCTION:    'red',
  ADJUSTMENT:   'blue',
  RESTORATION:  'amber',
  MONETIZATION: 'orange',
  CARRYOVER:    'indigo',
  FORFEITURE:   'slate',
}
export const txTypeBadgeColor = (type) => TX_BADGE[type] ?? 'slate'

// Tinted chip classes for the per-type summary strip
const TX_CHIP = {
  INITIAL:      'bg-purple-50 text-purple-700 ring-purple-200',
  ACCRUAL:      'bg-success-50 text-success-700 ring-success-100',
  DEDUCTION:    'bg-danger-50 text-danger-600 ring-danger-100',
  ADJUSTMENT:   'bg-blue-50 text-blue-700 ring-blue-200',
  RESTORATION:  'bg-warning-50 text-warning-700 ring-warning-100',
  MONETIZATION: 'bg-orange-50 text-orange-700 ring-orange-200',
  CARRYOVER:    'bg-indigo-50 text-indigo-700 ring-indigo-200',
  FORFEITURE:   'bg-slate-50 text-slate-600 ring-slate-200',
}
export const txTypeChipClass = (type) => TX_CHIP[type] ?? TX_CHIP.FORFEITURE

// Balance state → label / badge colour / text colour. States come from
// LeaveCreditLedgerService::balanceState().
const BALANCE_STATE = {
  ok:      { label: 'Healthy',        badge: 'green',  text: 'text-success-700' },
  low:     { label: 'Low',            badge: 'amber',  text: 'text-warning-700' },
  zero:    { label: 'Depleted',       badge: 'red',    text: 'text-danger-600' },
  service: { label: 'Service credits', badge: 'blue',   text: 'text-slate-700' },
  none:    { label: 'No record',      badge: 'amber',  text: 'text-slate-400' },
  not_entitled: { label: 'Not entitled', badge: 'slate', text: 'text-slate-400' },
  na:      { label: 'N/A',            badge: 'slate',  text: 'text-slate-400' },
}
export const balanceStateMeta = (state) => BALANCE_STATE[state] ?? BALANCE_STATE.na

/** Text colour for a raw balance figure. */
export const balanceTextClass = (value, low = 5) => {
  const n = Number(value)
  if (value === null || value === undefined || Number.isNaN(n)) return 'text-slate-400'
  if (n <= 0) return 'text-danger-600'
  if (n <= low) return 'text-warning-700'
  return 'text-success-700'
}

const numberFmt = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 4 })

/** Days with at least 2 and at most 4 decimals; null/undefined → em dash. */
export const fmtDays = (value) => {
  if (value === null || value === undefined || value === '') return '—'
  const n = Number(value)
  return Number.isNaN(n) ? '—' : numberFmt.format(n)
}

/** Signed days (+1.25 / −2.00) for ledger amounts. */
export const fmtSigned = (value) => {
  const n = Number(value)
  if (Number.isNaN(n)) return '—'
  return `${n >= 0 ? '+' : '−'}${numberFmt.format(Math.abs(n))}`
}

export const fmtDate = (d) => d
  ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  : '—'

export const fmtDateTime = (d) => d
  ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
  : '—'

/** "Juan Dela Cruz" → "JD" */
export const initials = (name) => (name ?? '')
  .split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join('') || '?'

/** Drop empty values so URLs stay clean (`?q=` never appears). */
export const cleanParams = (params) => Object.fromEntries(
  Object.entries(params).filter(([, v]) => v !== '' && v !== null && v !== undefined && v !== false),
)
