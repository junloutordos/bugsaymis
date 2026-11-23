// Runs one round of checks. All I/O comes in through `deps` so it is testable.
const CERT_WARN_DAYS = 14
const BLOCK_MARKERS = ['just a moment', 'cf-chl', 'attention required']

function looksBlocked(res) {
  if (res.status === 403) return true
  const body = (res.text ?? '').toLowerCase().slice(0, 2000)
  return BLOCK_MARKERS.some(m => body.includes(m))
}

async function timed(fn) {
  const t0 = Date.now()
  const value = await fn()
  return { value, latencyMs: Date.now() - t0 }
}

function parseProbe(res) {
  if (res.status !== 200) return null // 404 = wrong/missing secret, 403 = WAF: no data
  try { return JSON.parse(res.text) } catch { return null }
}

// Combine the probe verdicts a component depends on into { ok, degraded } or null (no data).
function probeVerdict(probe, keys) {
  if (!probe) return null
  const vals = keys.map(k => probe[k])
  if (vals.some(v => v === undefined)) return null
  if (vals.includes('fail')) return { ok: false }
  if (vals.includes('degraded')) return { ok: true, degraded: true }
  return { ok: true }
}

export async function runChecks(config, deps) {
  const at = deps.now().toISOString()
  const host = new URL(config.baseUrl).hostname
  const results = []

  let dnsOk = true
  try { await deps.resolveDns(host) } catch { dnsOk = false }

  let probe = null
  const needsProbe = config.components.some(c => c.probeKeys?.length)
  if (dnsOk && needsProbe) {
    try {
      const res = await deps.fetch(`${config.baseUrl}/_probe`, { headers: { 'X-Atlas-Probe': config.probeSecret } })
      probe = parseProbe(res)
    } catch { probe = null }
  }

  let certDegraded = false
  if (dnsOk && config.components.some(c => c.tls)) {
    try {
      const expires = await deps.certExpiry(host)
      certDegraded = expires.getTime() - deps.now().getTime() < CERT_WARN_DAYS * 86400000
    } catch { certDegraded = false }
  }

  for (const c of config.components) {
    if (c.kind === 'probe') {
      const v = dnsOk ? probeVerdict(probe, c.probeKeys) : null
      if (!dnsOk) results.push({ id: c.id, ok: false, cause: 'dns', latencyMs: 0, at })
      else if (!v) results.push({ id: c.id, ok: null, blocked: true, latencyMs: 0, at })
      else results.push({ id: c.id, ...v, ...(v.ok ? {} : { cause: 'app' }), latencyMs: 0, at })
      continue
    }

    if (!dnsOk) {
      results.push({ id: c.id, ok: false, cause: 'dns', latencyMs: 0, at })
      continue
    }

    try {
      const { value: res, latencyMs } = await timed(() => deps.fetch(`${config.baseUrl}${c.path}`, { headers: {} }))
      if (looksBlocked(res)) {
        results.push({ id: c.id, ok: null, blocked: true, latencyMs, at })
        continue
      }
      let ok = res.status === c.expect
      let degraded = ok && c.tls && certDegraded
      if (ok && c.probeKeys?.length) {
        const v = probeVerdict(probe, c.probeKeys)
        if (v && !v.ok) ok = false
        if (v?.degraded) degraded = true
      }
      results.push({
        id: c.id, ok, latencyMs, at,
        ...(ok ? {} : { cause: 'app' }),
        ...(degraded ? { degraded: true } : {}),
      })
    } catch {
      results.push({ id: c.id, ok: false, cause: 'app', latencyMs: 0, at })
    }
  }
  return results
}
