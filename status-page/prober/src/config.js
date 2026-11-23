// Confirmed 2026-11-23 against production with plain GETs:
//   /health 200, /login 200, /app/status 426 (Soketi answers a non-websocket GET).
// Components with no honest external check are deliberately omitted (see spec section 6):
//   portal, mobile-api (no safe public GET yet), email, documents, dyna.
export const baseUrl = process.env.STATUS_BASE_URL ?? 'https://mis.crc.pshs.edu.ph'

export const components = [
  { id: 'web',       name: 'Atlas Web (MIS)',          group: 'Core',     kind: 'http',  path: '/health',     expect: 200, tls: true },
  { id: 'signin',    name: 'Sign-in',                  group: 'Core',     kind: 'http',  path: '/login',      expect: 200, probeKeys: ['database', 'redis'] },
  { id: 'realtime',  name: 'Chat & live notifications', group: 'Services', kind: 'http',  path: '/app/status', expect: 426 },
  { id: 'storage',   name: 'File storage',             group: 'Services', kind: 'probe', probeKeys: ['storage'] },
  { id: 'biometric', name: 'Biometric attendance sync', group: 'Services', kind: 'probe', probeKeys: ['biometric'] },
]
