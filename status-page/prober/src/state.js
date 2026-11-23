// Pure state machine: turns one check result into the component's next state.
export const FAILS_TO_DOWN = 2
export const DEGRADED_MS = 4000

export function initialState(at = new Date().toISOString()) {
  return { status: 'operational', consecutiveFails: 0, since: at }
}

export function evaluate(prev, result) {
  const at = result.at ?? new Date().toISOString()

  let status
  let consecutiveFails = 0
  let cause

  if (result.blocked) {
    // WAF/challenge: we learned nothing about the app, so never count it as a failure.
    status = 'probe_blocked'
  } else if (result.ok === false) {
    consecutiveFails = prev.consecutiveFails + 1
    cause = result.cause
    // Below the threshold we hold the previous verdict (a single bad minute is not an outage).
    status = consecutiveFails >= FAILS_TO_DOWN ? 'major_outage' : holdPrevious(prev)
  } else if (result.degraded || result.latencyMs > DEGRADED_MS) {
    status = 'degraded'
  } else {
    status = 'operational'
  }

  const next = {
    status,
    consecutiveFails,
    since: status === prev.status ? prev.since : at,
  }
  if (cause && status === 'major_outage') next.cause = cause
  return next
}

function holdPrevious(prev) {
  return prev.status === 'probe_blocked' ? 'operational' : prev.status
}
