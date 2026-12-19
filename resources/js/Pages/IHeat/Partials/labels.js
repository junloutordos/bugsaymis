// Shared wording and formatters for the iHEAT pages.
export const TITLES = {
  a: 'A · Nature of work',
  b: 'B · Workplace hazard level',
  c: 'C · Severity of potential harm',
  d: 'D · Residual risk',
  e: 'E · Other hazard conditions',
}

// AppBadge colours: status colours are used only for real status.
export const STATUS = {
  draft:        { label: 'Draft', color: 'slate' },
  submitted:    { label: 'Submitted', color: 'blue' },
  under_review: { label: 'Under review', color: 'amber' },
  returned:     { label: 'Returned', color: 'orange' },
  approved:     { label: 'Approved', color: 'green' },
  declined:     { label: 'Declined', color: 'red' },
}

export const dateText = (iso) => new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
export const timeText = (iso) => new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
export const index2 = (v) => (v === null || v === undefined ? '' : Number(v).toFixed(2))
export const categoryColor = (c) => (c === 'High Risk' ? 'red' : 'green')
