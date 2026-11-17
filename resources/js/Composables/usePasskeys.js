/*
 * Thin wrapper around the browser's WebAuthn API (navigator.credentials) for Atlas passkeys.
 * The server speaks base64url JSON; the browser wants ArrayBuffers. Every call returns a typed result so the UI
 * can tell "you cancelled" (not an error) from "something went wrong".
 */

const toBuffer = (b64url) => {
  const padded = b64url + '='.repeat((4 - (b64url.length % 4)) % 4)
  const bin = atob(padded.replace(/-/g, '+').replace(/_/g, '/'))
  const out = new Uint8Array(bin.length)
  for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i)
  return out.buffer
}

const toB64url = (buffer) => {
  let s = ''
  for (const byte of new Uint8Array(buffer)) s += String.fromCharCode(byte)
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

export function passkeysSupported() {
  return typeof window !== 'undefined' && !!window.PublicKeyCredential && !!navigator.credentials?.create && !!navigator.credentials?.get
}

function creationOptions(json) {
  return {
    ...json,
    challenge: toBuffer(json.challenge),
    user: { ...json.user, id: toBuffer(json.user.id) },
    excludeCredentials: (json.excludeCredentials || []).map((c) => ({ ...c, id: toBuffer(c.id) })),
  }
}

function requestOptions(json) {
  return {
    ...json,
    challenge: toBuffer(json.challenge),
    allowCredentials: (json.allowCredentials || []).map((c) => ({ ...c, id: toBuffer(c.id) })),
  }
}

/** PublicKeyCredential -> the JSON the server expects (same shape as PublicKeyCredential.toJSON()). */
export function credentialToJSON(cred) {
  const r = cred.response
  const response = { clientDataJSON: toB64url(r.clientDataJSON) }

  if (r.attestationObject) {
    response.attestationObject = toB64url(r.attestationObject)
    response.transports = r.getTransports ? r.getTransports() : []
  }
  if (r.authenticatorData) {
    response.authenticatorData = toB64url(r.authenticatorData)
    response.signature = toB64url(r.signature)
    response.userHandle = r.userHandle ? toB64url(r.userHandle) : null
  }

  return {
    id: cred.id,
    rawId: toB64url(cred.rawId),
    type: cred.type,
    authenticatorAttachment: cred.authenticatorAttachment ?? null,
    clientExtensionResults: cred.getClientExtensionResults ? cred.getClientExtensionResults() : {},
    response,
  }
}

async function run(call) {
  try {
    const cred = await call()
    if (!cred) return { status: 'cancelled' }
    return { status: 'ok', credential: credentialToJSON(cred) }
  } catch (e) {
    // NotAllowedError = the person dismissed the prompt (or it timed out). That is a choice, not a failure.
    if (e?.name === 'NotAllowedError' || e?.name === 'AbortError') return { status: 'cancelled' }
    if (e?.name === 'InvalidStateError') return { status: 'error', message: 'This device already has a passkey for Atlas.' }
    return { status: 'error', message: "This device couldn't use a passkey. You can still use your authenticator app." }
  }
}

export const createPasskey = (optionsJson) => run(() => navigator.credentials.create({ publicKey: creationOptions(optionsJson) }))

export const getPasskey = (optionsJson) => run(() => navigator.credentials.get({ publicKey: requestOptions(optionsJson) }))

/** A friendly default name for the passkey being added, from the browser's platform. */
export function suggestedPasskeyName() {
  const ua = (typeof navigator !== 'undefined' && navigator.userAgent) || ''
  if (/iPhone|iPad/.test(ua)) return 'iPhone passkey'
  if (/Android/.test(ua)) return 'Android passkey'
  if (/Windows/.test(ua)) return 'Windows passkey'
  if (/Mac OS X|Macintosh/.test(ua)) return 'Mac passkey'
  if (/Linux/.test(ua)) return 'Linux passkey'
  return 'My passkey'
}
