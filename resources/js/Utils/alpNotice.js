// Shared by the staff Notices tab, the composer preview and the Student Portal "My ALP" notices.

export const CATEGORIES = [
  { value: 'class_suspension', label: 'Class suspension', color: 'amber', hint: 'No ALP session on the dates it covers.' },
  { value: 'schedule_change', label: 'Schedule change', color: 'amber', hint: 'ALP sessions move on the dates it covers.' },
  { value: 'memo', label: 'Memo', color: 'indigo', hint: 'An official memo for the club.' },
  { value: 'advisory', label: 'Advisory', color: 'blue', hint: 'A reminder or notice to members.' },
  { value: 'announcement', label: 'Announcement', color: 'slate', hint: 'General news for the club.' },
]

export const SUSPENDING = ['class_suspension', 'schedule_change']
export const MEMO_REQUIRED = ['memo', 'class_suspension']

export const categoryMeta = (value) => CATEGORIES.find((c) => c.value === value) ?? CATEGORIES[CATEGORIES.length - 1]

const parse = (iso) => (iso ? new Date(`${String(iso).slice(0, 10)}T00:00:00`) : null)

export const fmtDate = (iso, opts = { year: 'numeric', month: 'short', day: 'numeric' }) => {
  const d = parse(iso)
  return d ? d.toLocaleDateString('en-PH', opts) : '—'
}

/** "Effective Nov 12, 2026" or "Effective Nov 12 – Nov 14, 2026"; null when the notice has no effectivity. */
export function effectivity(n) {
  if (!n?.effective_from) return null
  const from = parse(n.effective_from)
  const to = parse(n.effective_to || n.effective_from)
  if (from.getTime() === to.getTime()) return `Effective ${fmtDate(n.effective_from)}`
  const sameYear = from.getFullYear() === to.getFullYear()
  const start = from.toLocaleDateString('en-PH', sameYear ? { month: 'short', day: 'numeric' } : { year: 'numeric', month: 'short', day: 'numeric' })
  return `Effective ${start} – ${fmtDate(n.effective_to)}`
}

/** Calendar tile: the first effective date when there is one, otherwise the date issued. */
export function dateTile(n) {
  const d = parse(n?.effective_from || n?.date_issued)
  if (!d) return null
  return {
    month: d.toLocaleDateString('en-PH', { month: 'short' }).toUpperCase(),
    day: String(d.getDate()),
    weekday: d.toLocaleDateString('en-PH', { weekday: 'short' }),
  }
}

/** Amber tile while a suspension or schedule change is in effect today; indigo otherwise. */
export function whenFor(n) {
  if (!n?.effective_from) return null
  const today = new Date(); today.setHours(0, 0, 0, 0)
  const from = parse(n.effective_from)
  const to = parse(n.effective_to || n.effective_from)
  return today >= from && today <= to ? { key: 'today', label: 'In effect' } : { key: 'upcoming', label: '' }
}

export const fileSize = (bytes) => {
  if (!bytes && bytes !== 0) return ''
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

export const ALLOWED_TYPES = ['application/pdf', 'image/jpeg', 'image/png']
export const MAX_FILE_BYTES = 10_000_000

/** Reads picked files as base64 data URIs (Cloudflare blocks multipart uploads). Throws a readable message. */
export async function readFiles(fileList) {
  const out = []
  for (const file of Array.from(fileList ?? [])) {
    if (!ALLOWED_TYPES.includes(file.type)) throw new Error(`“${file.name}” is not a PDF, JPG or PNG file.`)
    if (file.size > MAX_FILE_BYTES) throw new Error(`“${file.name}” is larger than 10 MB.`)
    const data = await new Promise((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(reader.result)
      reader.onerror = reject
      reader.readAsDataURL(file)
    })
    out.push({ name: file.name, data, size: file.size, mime: file.type })
  }
  return out
}
