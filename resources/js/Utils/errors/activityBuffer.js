// Pure helpers for the "what did the user just do" buffer attached to a bug report.
// Privacy rule: never keep typed values, request bodies or query-string values.

export function createBuffer(max = 20) {
  let events = []
  return {
    push(evt) { events.push(evt); if (events.length > max) events = events.slice(events.length - max) },
    snapshot() { return events.slice() },
    drop(predicate) { events = events.filter((e) => !predicate(e)) },
  }
}

const pathOf = (url) => {
  try { return new URL(String(url), 'http://local').pathname } catch { return '' }
}

export function sanitizeRequest({ method, url, status, ms, requestId, data }) {
  const errors = data && typeof data === 'object' && data.errors && typeof data.errors === 'object' ? Object.keys(data.errors) : []
  return {
    t: 'request',
    method: String(method || 'GET').toUpperCase(),
    path: pathOf(url),
    status: Number(status) || 0,
    ms: Math.round(Number(ms) || 0),
    requestId: requestId || null,
    fields: errors,
  }
}

const FIELD_TAGS = ['INPUT', 'TEXTAREA', 'SELECT']

export function sanitizeClick(el) {
  const aria = el?.getAttribute?.('aria-label')
  if (aria) return { t: 'click', label: String(aria).trim().slice(0, 60) }
  const tag = String(el?.tagName || '').toUpperCase()
  if (FIELD_TAGS.includes(tag)) return { t: 'click', label: tag.toLowerCase() }
  const text = String(el?.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 60)
  return { t: 'click', label: text || tag.toLowerCase() || 'element' }
}

export function sanitizeJsError(err) {
  const message = typeof err === 'string' ? err : (err && err.message) || 'Unknown error'
  return { t: 'js_error', message: String(message).slice(0, 200) }
}
