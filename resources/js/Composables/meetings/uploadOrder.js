// Pure helpers for ordering several recordings of one meeting by when they were recorded.

const ZOOM_GMT = /GMT(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})/
const GENERIC = /(\d{4})[-_.]?(\d{2})[-_.]?(\d{2})[ T_.-]+(\d{2})[-_.:]?(\d{2})[-_.:]?(\d{2})/

const inRange = (y, mo, h, mi, s) => y >= 2000 && y <= 2100 && mo >= 1 && mo <= 12 && h < 24 && mi < 60 && s < 60

// Zoom cloud recordings are named in GMT; every other date-time in a file name is read as local time.
export function detectRecordedAt(name, lastModified) {
  const z = ZOOM_GMT.exec(name)
  if (z) {
    const [y, mo, d, h, mi, s] = z.slice(1).map(Number)
    const at = new Date(Date.UTC(y, mo - 1, d, h, mi, s))
    if (inRange(y, mo, h, mi, s) && at.getUTCDate() === d) return { at, source: 'filename' }
  }
  const g = GENERIC.exec(name)
  if (g) {
    const [y, mo, d, h, mi, s] = g.slice(1).map(Number)
    const at = new Date(y, mo - 1, d, h, mi, s)
    if (inRange(y, mo, h, mi, s) && at.getDate() === d && at.getMonth() === mo - 1) return { at, source: 'filename' }
  }
  return { at: new Date(lastModified), source: 'modified' }
}

const naturalCompare = (a, b) => a.localeCompare(b, 'en', { numeric: true, sensitivity: 'base' })

export function sortEntries(entries) {
  return [...entries].sort((a, b) => a.at.getTime() - b.at.getTime() || naturalCompare(a.name, b.name))
}

let nextId = 0
export function buildEntries(files) {
  return sortEntries(Array.from(files).map((file) => {
    const { at, source } = detectRecordedAt(file.name, file.lastModified)
    return { id: `f${nextId++}`, file, name: file.name, size: file.size, at, source }
  }))
}

export function moveEntry(entries, from, to) {
  if (to < 0 || to >= entries.length || from === to) return [...entries]
  const copy = [...entries]
  const [item] = copy.splice(from, 1)
  copy.splice(to, 0, item)
  return copy
}

export const toManifest = (entries) => entries.map((e) => ({ name: e.name, size: e.size, recorded_at: e.at.toISOString() }))

const p2 = (n) => String(n).padStart(2, '0')
export const toLocalInput = (d) => `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}T${p2(d.getHours())}:${p2(d.getMinutes())}`
export const fromLocalInput = (s) => new Date(s)
