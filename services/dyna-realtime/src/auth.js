import { createHmac, timingSafeEqual } from 'node:crypto'

/**
 * Verifies the short-lived token Laravel issues for one voice session (DynaVoiceTokens::issue).
 * Format: base64url(JSON {uid, sid, exp, mx?, vc?}) + "." + base64url(HMAC-SHA256(secret, base64url(JSON))), exp in seconds.
 */
export function verifyToken(token, secret, now = Date.now()) {
  if (typeof token !== 'string' || token.split('.').length !== 2) throw new Error('malformed token')
  const [body, signature] = token.split('.')

  const expected = createHmac('sha256', secret).update(body).digest()
  let given
  try { given = Buffer.from(signature, 'base64url') } catch { throw new Error('bad signature') }
  if (given.length !== expected.length || !timingSafeEqual(given, expected)) throw new Error('bad signature')

  let payload
  try { payload = JSON.parse(Buffer.from(body, 'base64url').toString('utf8')) } catch { throw new Error('malformed token') }
  if (!Number.isInteger(payload.uid) || typeof payload.sid !== 'string' || !Number.isFinite(payload.exp)) throw new Error('malformed token')
  if (payload.exp * 1000 <= now) throw new Error('token expired')

  return { userId: payload.uid, sessionId: payload.sid, exp: payload.exp, maxMinutes: Number.isFinite(payload.mx) ? payload.mx : undefined, voiceId: typeof payload.vc === 'string' ? payload.vc : undefined }
}
