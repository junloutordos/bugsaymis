// Runs one round of checks. All I/O comes in through `deps` so it is testable.
// Everything that talks to the network runs concurrently, so one hanging endpoint cannot eat the minute.
const CERT_WARN_DAYS = 14
const BLOCK_MARKERS = ['just a moment', 'cf-chl', 'attention required']
const PROBE_ERROR = Symbol('probe-error')

// Why was this response a WAF/bot block rather than a real answer? null = it was a real answer.
function blockReason(res) {
  if (res.mitigated) return `cf-mitigated:${res.mitigated}`
  if (res.status === 403) return 'http-403'
  const body = (res.text ?? '').toLowerCase().slice(0, 2000)
  if (BLOCK_MARKERS.some(m => body.includes(m))) return 'challenge-page'
  return null
}

async function timed(fn) {
  const t0 = Date.now()
  const value = await fn()
  return { value, latencyMs: Date.now() - t0 }
}

// Returns { data } (the probe object), { none: reason } (no data: WAF block, wrong secret, odd reply) or PROBE_ERROR
// (the app is unhealthy: 5xx or the request itself failed). A 5xx must count as a failure, not as "learned nothing".
async function fetchProbe(config, deps) {
  try {
    const res = await deps.fetch(`${config.baseUrl}/api/_probe`, { headers: { 'X-Atlas-Probe': config.probeSecret } })
    const blocked = blockReason(res)
    if (blocked) return { none: `probe-${blocked}`, ray: res.ray }
    if (res.status === 404) return { none: 'probe-secret-rejected', ray: res.ray }
    if (res.status >= 500) return PROBE_ERROR
    if (res.status !== 200) return { none: `probe-http-${res.status}` }
    try { return { data: JSON.parse(res.text) } } catch { return { none: 'probe-bad-json' } }
  } catch {
    return PROBE_ERROR
  }
}

// Combine the probe verdicts a component depends on into { ok, degraded } or { none: reason } (no data).
function probeVerdict(probe, keys) {
  if (probe === PROBE_ERROR) return { ok: false }
  if (!probe || probe.none) return { none: probe?.none ?? 'probe-not-run', ray: probe?.ray }
  const vals = keys.map(k => probe.data[k])
  if (vals.some(v => v === undefined)) return { none: 'probe-missing-key' }
  if (vals.includes('fail')) return { ok: false }
  if (vals.includes('degraded')) return { ok: true, degraded: true }
  return { ok: true }
}

async function certDegraded(config, deps, host) {
  if (!config.components.some(c => c.tls)) return false
  try {
    const expires = await deps.certExpiry(host)
    return expires.getTime() - deps.now().getTime() < CERT_WARN_DAYS * 86400000
  } catch {
    return false
  }
}

async function checkOne(c, ctx) {
  const { config, deps, at, dnsOk, probe, certWarn } = ctx

  if (!dnsOk) return { id: c.id, ok: false, cause: 'dns', latencyMs: 0, at }

  if (c.kind === 'probe') {
    const v = probeVerdict(probe, c.probeKeys)
    if (v.none) return { id: c.id, ok: null, blocked: true, reason: v.none, ray: v.ray, latencyMs: 0, at }
    return { id: c.id, ...v, ...(v.ok ? {} : { cause: 'app' }), latencyMs: 0, at }
  }

  try {
    const { value: res, latencyMs } = await timed(() => deps.fetch(`${config.baseUrl}${c.path}`, { headers: { 'X-Atlas-Probe': config.probeSecret } }))
    const blocked = blockReason(res)
    if (blocked) return { id: c.id, ok: null, blocked: true, reason: blocked, httpStatus: res.status, ray: res.ray, latencyMs, at }

    let ok = res.status === c.expect
    let degraded = ok && c.tls && certWarn
    if (ok && c.probeKeys?.length) {
      const v = probeVerdict(probe, c.probeKeys)
      if (!v.none && !v.ok) ok = false
      if (v.degraded) degraded = true
    }
    return { id: c.id, ok, latencyMs, at, ...(ok ? {} : { cause: 'app' }), ...(degraded ? { degraded: true } : {}) }
  } catch {
    return { id: c.id, ok: false, cause: 'app', latencyMs: 0, at }
  }
}

export async function runChecks(config, deps) {
  const at = deps.now().toISOString()
  const host = new URL(config.baseUrl).hostname

  let dnsOk = true
  try { await deps.resolveDns(host) } catch { dnsOk = false }

  let probe = null
  let certWarn = false
  if (dnsOk) {
    const needsProbe = config.components.some(c => c.probeKeys?.length)
    ;[probe, certWarn] = await Promise.all([
      needsProbe ? fetchProbe(config, deps) : null,
      certDegraded(config, deps, host),
    ])
  }

  const ctx = { config, deps, at, dnsOk, probe, certWarn }
  return Promise.all(config.components.map(c => checkOne(c, ctx)))
}
