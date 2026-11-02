// Pure helpers for the "what did the user just do" buffer attached to a bug report.
// Privacy rule: never keep typed values, request bodies or query-string values.

export function createBuffer(max = 20, now = Date.now) {
  let events = []
  return {
    // Each event is stamped with when it happened so old ones can be ignored later.
    push(evt) {
      events.push(evt.at === undefined ? { ...evt, at: now() } : evt)
      if (events.length > max) events = events.slice(events.length - max)
    },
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
  // The text of a rich-text editor is what the person typed: never read it.
  if (el?.isContentEditable || el?.closest?.('[contenteditable="true"],.ProseMirror,[role="textbox"]')) return { t: 'click', label: 'editor' }
  const tag = String(el?.tagName || '').toUpperCase()
  if (FIELD_TAGS.includes(tag)) return { t: 'click', label: tag.toLowerCase() }
  const text = String(el?.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 60)
  return { t: 'click', label: text || tag.toLowerCase() || 'element' }
}

export function sanitizeJsError(err) {
  const message = typeof err === 'string' ? err : (err && err.message) || 'Unknown error'
  return { t: 'js_error', message: String(message).slice(0, 200) }
}

/**
 * The HTTP status of a finished Inertia visit. A failed mutation comes back as a redirect with the real status
 * flashed in `error_payload` (403, 404, 429, 5xx...); the `_error` bag key alone means "server failure".
 */
export function statusFromInertia({ flashed, errors } = {}) {
  if (flashed?.status) return flashed.status
  if (errors?._error) return 500
  return errors && Object.keys(errors).length ? 422 : 200
}

/** Browser noise that says nothing about a fault in the page. */
export function isBenignError(err) {
  const message = typeof err === 'string' ? err : (err && err.message) || ''
  return /ResizeObserver loop/i.test(message) || /^Script error\.?$/i.test(message.trim())
}
