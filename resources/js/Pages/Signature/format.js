export const METHODS = {
  pin:          { label: 'PIN',          color: 'indigo' },
  passkey:      { label: 'Passkey',      color: 'green' },
  none:         { label: 'No PIN check', color: 'amber' },
  automatic:    { label: 'Automatic',    color: 'slate' },
  not_recorded: { label: 'Not recorded', color: 'slate' },
}
export const dateTime = v => v
  ? new Date(v).toLocaleString('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
  : '—'
