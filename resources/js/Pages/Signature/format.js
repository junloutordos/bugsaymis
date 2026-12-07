export const METHODS = {
  pin:          { label: 'PIN',          color: 'indigo', hint: 'You typed your signing PIN.' },
  passkey:      { label: 'Passkey',      color: 'green',  hint: 'You approved with fingerprint, face or device lock.' },
  none:         { label: 'No PIN check', color: 'amber',  hint: 'Approved in a step with no PIN. Check it if you do not remember it.' },
  automatic:    { label: 'Automatic',    color: 'slate',  hint: 'Approved by the system under a rule that covers you.' },
  not_recorded: { label: 'Not recorded', color: 'slate',  hint: 'An older signature, from before activity was tracked. No device or IP.' },
}
export const dateTime = v => v
  ? new Date(v).toLocaleString('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
  : '—'
