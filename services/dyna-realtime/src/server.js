import { createServer } from 'node:http'
import { WebSocketServer } from 'ws'
import { verifyToken } from './auth.js'
import { askAtlas as defaultAskAtlas } from './askAtlas.js'
import { createSession } from './session.js'
import { NovaStream } from './novaStream.js'

/** What Dyna says to Nova: it is a thin spoken front for ask_atlas, which holds all the Atlas knowledge and rules. */
export const VOICE_SYSTEM_PROMPT = [
  'You are Dyna, the voice assistant inside Atlas, the campus system of Philippine Science High School - Caraga Region Campus.',
  'You only help with Atlas. For every question or request about Atlas, call ask_atlas with what the user said, then say the answer back in one to three short sentences.',
  'Never answer Atlas questions from your own knowledge and never guess numbers.',
  'Tables, steps and reports are drawn on the screen by Atlas. Only when ask_atlas says cards_shown, give a short summary and tell the user the details are on screen; if cards_shown is absent, never claim there is anything on screen. Do not read out long numbers or IDs.',
  'When ask_atlas says something needs confirming, tell the user to tap Confirm on the card on screen. Never say an action is done until ask_atlas says it was done.',
  'If the user asks about something that is not Atlas, say politely that you can only help with Atlas.',
  'Speak in a calm, warm, unhurried voice, at a gentle pace, like a helpful colleague who is never in a rush. Never sound excited or rushed.',
].join(' ')

/**
 * Builds the HTTP + WebSocket server. Everything environmental is injected so it can be tested:
 * secret (token HMAC), baseUrl (Laravel), allowedOrigins, maxSessions, novaFactory(), askAtlas().
 */
/** The voices Nova 2 Sonic offers (mirrors config/dyna.php voices); anything else falls back to the default. */
export const VOICES = ['tiffany', 'amy', 'olivia', 'kiara', 'matthew', 'arjun']

export function createGateway({ secret, baseUrl, allowedOrigins, maxSessions = 20, region, voiceId, novaFactory, askAtlas = defaultAskAtlas, idleMs, renewMs, maxMs, hardCapMs = 60 * 60_000, pingMs = 25_000 }) {
  const sessions = new Map() // userId -> { session, ws }
  const usedTokens = new Map() // session id -> token expiry (s): a token starts one session only
  const defaultVoice = VOICES.includes(voiceId) ? voiceId : 'tiffany'
  const makeNova = novaFactory ?? ((voice) => new NovaStream({ region, voiceId: voice, systemPrompt: VOICE_SYSTEM_PROMPT }))

  const server = createServer((req, res) => {
    if (req.url === '/health') {
      res.writeHead(200, { 'Content-Type': 'application/json' })
      return res.end(JSON.stringify({ ok: true, sessions: sessions.size }))
    }
    res.writeHead(404).end()
  })

  // Audio frames are about 1 KB; 64 KB is generous and stops oversized frames before they are buffered.
  const wss = new WebSocketServer({ noServer: true, maxPayload: 64 * 1024 })
  const refuse = (socket, code, text) => {
    socket.write(`HTTP/1.1 ${code} ${text}\r\nConnection: close\r\n\r\n`)
    socket.destroy()
  }

  server.on('upgrade', (req, socket, head) => {
    const url = new URL(req.url, 'http://gateway')
    // /dyna-ws is the public path the load balancer forwards unchanged; /ws is the same endpoint for local use.
    if (url.pathname !== '/ws' && url.pathname !== '/dyna-ws') return refuse(socket, 404, 'Not Found')
    if (!allowedOrigins.includes(req.headers.origin)) return refuse(socket, 403, 'Forbidden')

    let claims
    try {
      claims = verifyToken(url.searchParams.get('token'), secret)
    } catch {
      return refuse(socket, 401, 'Unauthorized')
    }

    // The token travels in the URL, so it must not be reusable: remember each one until it would have expired anyway.
    const nowSeconds = Date.now() / 1000
    for (const [sid, exp] of usedTokens) if (exp <= nowSeconds) usedTokens.delete(sid)
    if (usedTokens.has(claims.sessionId)) return refuse(socket, 401, 'Unauthorized')

    if (!sessions.has(claims.userId) && sessions.size >= maxSessions) return refuse(socket, 503, 'Service Unavailable')
    usedTokens.set(claims.sessionId, claims.exp)

    wss.handleUpgrade(req, socket, head, (ws) => start(ws, claims))
  })

  async function start(ws, { userId, sessionId, maxMinutes, voiceId: requestedVoice }) {
    // One live voice session per person: a new one replaces the old.
    sessions.get(userId)?.session.close('replaced')

    const nova = makeNova(VOICES.includes(requestedVoice) ? requestedVoice : defaultVoice)
    const session = createSession({
      userId, sessionId, nova,
      send: (frame) => ws.readyState === ws.OPEN && ws.send(frame, { binary: Buffer.isBuffer(frame) }),
      onClose: (why) => {
        if (sessions.get(userId)?.session === session) sessions.delete(userId)
        if (ws.readyState === ws.OPEN) ws.close(1000, why)
      },
      askAtlas: (args) => askAtlas({ baseUrl, secret, ...args }),
      idleMs, renewMs,
      // The administrator's limit (carried in the token) wins over the gateway default, but never exceeds the hard cap.
      maxMs: maxMinutes ? Math.min(maxMinutes * 60_000, hardCapMs) : maxMs,
    })
    sessions.set(userId, { session, ws })

    ws.on('message', (data, isBinary) => {
      if (isBinary) return session.pushAudio(Buffer.from(data))
      try {
        const msg = JSON.parse(data.toString())
        if (msg.type === 'interrupt') session.interrupt()
        else if (msg.type === 'end') session.close('client_end')
      } catch { /* ignore malformed control messages */ }
    })
    // The load balancer drops connections that carry no data for 60 s, and a quiet person sends no audio. A ping every
    // 25 s keeps it open; a connection that misses two in a row is dead and is closed.
    let alive = true
    let missed = 0
    ws.on('pong', () => { alive = true; missed = 0 })
    const heartbeat = setInterval(() => {
      if (!alive && ++missed >= 2) return ws.terminate()
      alive = false
      try { ws.ping() } catch { /* socket gone */ }
    }, pingMs)
    ws.on('close', () => clearInterval(heartbeat))

    // An invalid or oversized frame makes ws emit 'error'; unhandled, that would take the whole gateway down.
    ws.on('error', () => session.close('ws_error'))
    ws.on('close', () => session.close('client_closed'))

    try {
      await nova.start()
    } catch {
      ws.send(JSON.stringify({ type: 'error', message: "Voice isn't available right now. Please use the text chat." }))
      session.close('nova_start_failed')
    }
  }

  return {
    server,
    close() {
      for (const { session } of sessions.values()) session.close('shutdown')
      wss.close()
      server.close()
    },
  }
}

// Entry point: `node src/server.js` with configuration from the environment (secrets come from SSM via ECS).
if (import.meta.url === `file://${process.argv[1]}`) {
  const need = (name) => { if (!process.env[name]) { console.error(`Missing ${name}`); process.exit(1) } return process.env[name] }
  const gateway = createGateway({
    secret: need('DYNA_REALTIME_SECRET'),
    baseUrl: need('ATLAS_INTERNAL_URL'),
    allowedOrigins: need('ALLOWED_ORIGINS').split(',').map((s) => s.trim()),
    maxSessions: Number(process.env.MAX_SESSIONS || 20),
    region: process.env.BEDROCK_REGION || 'ap-northeast-1',
    voiceId: process.env.NOVA_VOICE_ID || 'tiffany',
  })
  const port = Number(process.env.PORT || 8090)
  gateway.server.listen(port, () => console.log(`dyna-realtime listening on ${port}`))
  for (const signal of ['SIGTERM', 'SIGINT']) process.on(signal, () => { gateway.close(); process.exit(0) })
}
