// The one display format for "signed at": "Oct 13, 2026 · 9:30 AM", Philippine time.
// Mirrors DigitalSignatureService::formatSignedAt() on the PHP side.
export function formatSignedAt(value) {
  if (!value) return ''
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return ''
  const date = d.toLocaleDateString('en-PH', { timeZone: 'Asia/Manila', year: 'numeric', month: 'short', day: 'numeric' })
  const time = d.toLocaleTimeString('en-PH', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit', hour12: true })
  return `${date} · ${time.replace(/\s?(am|pm)/i, (_, m) => ` ${m.toUpperCase()}`)}`
}
