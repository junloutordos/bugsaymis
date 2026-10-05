const FALLBACK = {
  0:   { code: 'network', title: 'Can\'t reach the server', message: 'Your connection to the system was interrupted.', fixes: ['Check your internet connection.', 'Try again in a few seconds.', 'If you are on campus Wi-Fi, reconnect and retry.'] },
  403: { code: 'forbidden', title: 'You don\'t have access to this', message: 'Your account does not have permission to perform this action.', fixes: ['Check you are signed in with the right account.', 'Ask your division chief or HR for access.'] },
  404: { code: 'not_found', title: 'We couldn\'t find that', message: 'The page or record does not exist or was moved.', fixes: ['Go back and open it from the menu.'] },
  422: { code: 'invalid', title: 'Please check the form', message: 'Some of the information could not be accepted.', fixes: ['Fix the highlighted fields and try again.'] },
  429: { code: 'too_many_requests', title: 'Too many attempts', message: 'You are sending requests faster than allowed.', fixes: ['Wait a moment, then try again.'] },
  500: { code: 'server_error', title: 'Something went wrong on our side', message: 'The system hit an unexpected problem.', fixes: ['Try again in a moment.', 'Press "Report this" if it keeps happening.'] },
}

const reference = () => `ERR-${new Date().toISOString().slice(2, 10).replace(/-/g, '')}-${Math.random().toString(36).slice(2, 7).toUpperCase()}`
const fallbackFor = (status) => FALLBACK[status] ?? (status >= 500 ? FALLBACK[500] : { code: 'request_failed', title: 'The request could not be completed', message: 'The system could not complete that action.', fixes: ['Try again.'] })
const firstOf = (v) => (Array.isArray(v) ? v[0] : v)
const fieldsFrom = (errors) => Object.fromEntries(Object.entries(errors ?? {}).map(([k, v]) => [k, String(firstOf(v))]))

export function isGloballyShown(status) {
  // Phase 1: only failures callers rarely handle (offline, server errors). 4xx stay with the caller's own UI.
  return status === 0 || status >= 500
}

export function normalizeError(input, opts = {}) {
  // Inertia validation bag: { errors: {field: msg} } with no HTTP response
  if (input && !input.response && input.errors && typeof input.errors === 'object') {
    return { status: 422, ...fallbackFor(422), fields: fieldsFrom(input.errors), reference: reference() }
  }
  // Already a server payload
  if (input && input.reference && input.code) return input

  const res = input?.response
  if (!res) return { status: 0, ...fallbackFor(0), reference: reference() }

  const status = res.status
  const data = res.data
  if (data && typeof data === 'object' && data.reference && data.code) return data

  const base = { status, ...fallbackFor(status), reference: reference() }
  let serverMessage = false
  if (data && typeof data === 'object') {
    if (typeof data.message === 'string' && data.message && !data.message.startsWith('<')) { base.message = data.message; serverMessage = true }
    if (data.errors) base.fields = fieldsFrom(data.errors)
  }
  // A caller's own wording replaces only the generic catalog text, never a server message.
  if (opts.fallback && !serverMessage) base.message = opts.fallback
  return base
}
