// Confirmed 2026-11-23 against production with plain GETs:
//   /health 200, /login 200, /app/status 426 (Soketi answers a non-websocket GET).
// Components with no honest external check are deliberately omitted (see spec section 6):
//   portal (no safe public GET), email, documents, dyna, biometric (only signal is
//   biometric_devices.last_relay_at, which covers relay mode, not direct ADMS pushes).
// /api/ping and /api/_probe are added by this branch (static public JSON / secret-guarded) and are NOT live on prod until deployed.
export const baseUrl = process.env.STATUS_BASE_URL ?? 'https://mis.crc.pshs.edu.ph'

export const components = [
  { id: 'web',       name: 'Atlas Web (MIS)',          group: 'Core',     kind: 'http',  path: '/health',     expect: 200, tls: true },
  { id: 'signin',    name: 'Sign-in',                  group: 'Core',     kind: 'http',  path: '/login',      expect: 200, probeKeys: ['database', 'redis'] },
  { id: 'realtime',  name: 'Chat & live notifications', group: 'Services', kind: 'http',  path: '/app/status', expect: 426 },
  { id: 'mobile-api', name: 'AtlasGo mobile API',      group: 'Services', kind: 'http',  path: '/api/ping',   expect: 200 },
  { id: 'storage',   name: 'File storage',             group: 'Services', kind: 'probe', probeKeys: ['storage'] },
]
