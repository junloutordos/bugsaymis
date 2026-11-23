import { resolve4 } from 'node:dns/promises'
import tls from 'node:tls'

export const realDeps = {
  now: () => new Date(),
  resolveDns: (host) => resolve4(host),
  fetch: async (url, opts = {}) => {
    const res = await fetch(url, { ...opts, redirect: 'manual', signal: AbortSignal.timeout(10000) })
    return { status: res.status, text: await res.text() }
  },
  certExpiry: (host) => new Promise((resolve, reject) => {
    const socket = tls.connect({ host, port: 443, servername: host, timeout: 8000 }, () => {
      const cert = socket.getPeerCertificate()
      socket.end()
      cert?.valid_to ? resolve(new Date(cert.valid_to)) : reject(new Error('no cert'))
    })
    socket.on('error', reject)
    socket.on('timeout', () => { socket.destroy(); reject(new Error('tls timeout')) })
  }),
}
