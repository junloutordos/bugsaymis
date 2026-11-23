// Dev-only scenarios (never shipped): open /?fixture=<name> under `npm run dev`.
const NOW = new Date('2026-11-23T04:00:00.000Z') // 12:00 PHT
const ago = (min) => new Date(NOW.getTime() - min * 60000).toISOString()

function days(overrides = {}, nodataBefore = 0) {
  return Array.from({ length: 90 }, (_, i) => {
    const date = new Date(Date.UTC(2026, 7, 26 + i)).toISOString().slice(0, 10)
    if (i < nodataBefore) return { date, uptime: null, state: 'nodata' }
    return overrides[i] ?? { date, uptime: 100, state: 'up' }
  }).map((d, i) => (overrides[i] ? { date: d.date, ...overrides[i] } : d))
}

const latency = (base) => Array.from({ length: 288 }, (_, i) => ({
  t: ago((288 - i) * 5), ms: Math.round(base + Math.sin(i / 9) * base * 0.25 + ((i * 37) % 11) * 4),
}))

const comp = (id, name, group, status, over = {}, nodata = 0) => ({
  id, name, group, status, uptime30: 99.98, uptime90: 99.94, days: days(over, nodata), latency: latency(id === 'storage' ? 420 : 180),
})

const wobble = { 12: { uptime: 99.1, state: 'degraded' }, 40: { uptime: 97.4, state: 'down' }, 41: { uptime: 100, state: 'up' }, 63: { uptime: 99.6, state: 'degraded' }, 88: { uptime: 100, state: 'maintenance' } }

const base = (statuses = {}) => ({
  generatedAt: ago(1),
  overall: 'operational',
  components: [
    comp('web', 'Atlas Web (MIS)', 'Core', statuses.web ?? 'operational', wobble),
    comp('signin', 'Sign-in', 'Core', statuses.signin ?? 'operational', { 40: wobble[40] }),
    comp('realtime', 'Chat and live notifications', 'Services', statuses.realtime ?? 'operational', { 63: wobble[63] }),
    comp('mobile-api', 'AtlasGo mobile API', 'Services', statuses.mobile ?? 'operational', {}),
    comp('storage', 'File storage', 'Services', statuses.storage ?? 'operational', { 12: wobble[12] }),
  ],
})

const incident = (over) => ({
  id: 'i1', title: 'Sign-in is slow for some users', status: 'identified', impact: 'major', componentIds: ['signin'],
  startedAt: ago(95), resolvedAt: null, auto: false,
  updates: [
    { status: 'identified', body: 'The cause is a slow database query. We are applying a fix.', at: ago(40) },
    { status: 'investigating', body: 'Some users cannot sign in or see a long delay. We are looking into it.', at: ago(95) },
  ], ...over,
})

const pastIncident = {
  id: 'p1', title: 'Chat notifications were delayed', status: 'resolved', impact: 'minor', componentIds: ['realtime'],
  startedAt: ago(3 * 1440), resolvedAt: ago(3 * 1440 - 50), auto: false,
  updates: [
    { status: 'resolved', body: 'Notifications are arriving on time again.', at: ago(3 * 1440 - 50) },
    { status: 'investigating', body: 'Live notifications are arriving late. We are looking into it.', at: ago(3 * 1440) },
  ],
}

const SCENARIOS = {
  allUp: () => ({ status: base(), incidents: { generatedAt: ago(1), incidents: [pastIncident], maintenances: [] }, override: null }),
  partial: () => ({ status: base({ signin: 'partial_outage' }), incidents: { generatedAt: ago(1), incidents: [incident(), pastIncident], maintenances: [] }, override: null }),
  major: () => ({
    status: base({ web: 'major_outage', signin: 'major_outage', mobile: 'major_outage' }),
    incidents: { generatedAt: ago(1), incidents: [incident({ title: 'Atlas is unavailable', impact: 'critical', componentIds: ['web', 'signin', 'mobile-api'], auto: true, updates: [{ status: 'investigating', body: 'Atlas is not responding. We are investigating.', at: ago(12) }] })], maintenances: [] },
    override: null,
  }),
  maintenance: () => ({
    status: base({ storage: 'operational' }),
    incidents: { generatedAt: ago(1), incidents: [], maintenances: [
      { id: 'm1', title: 'Database upgrade', body: 'Sign-in and the web app may be unavailable for up to 20 minutes.', componentIds: ['web', 'signin'], startsAt: ago(10), endsAt: new Date(NOW.getTime() + 20 * 60000).toISOString(), status: 'in_progress' },
      { id: 'm2', title: 'Storage migration', body: '', componentIds: ['storage'], startsAt: new Date(NOW.getTime() + 3 * 86400000).toISOString(), endsAt: new Date(NOW.getTime() + 3 * 86400000 + 3600000).toISOString(), status: 'scheduled' },
    ] },
    override: null,
  }),
  stale: () => ({ status: { ...base(), generatedAt: ago(23) }, incidents: { generatedAt: ago(23), incidents: [], maintenances: [] }, override: null }),
  nodata: () => ({
    status: { ...base(), components: base().components.map(c => ({ ...c, days: days({}, 84), uptime30: 100, uptime90: 100 })) },
    incidents: { generatedAt: ago(1), incidents: [], maintenances: [] }, override: null,
  }),
}

export function scenario(name) {
  const make = SCENARIOS[name] ?? SCENARIOS.allUp
  return { ...make(), now: NOW.toISOString() }
}
