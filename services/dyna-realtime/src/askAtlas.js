import { createHmac } from 'node:crypto'

/**
 * Asks Laravel's Dyna (the same orchestrator, tools and permission filter the text chat uses) on behalf of the
 * signed-in user. The gateway holds no Atlas data: it forwards the question and relays the answer.
 * Request: POST {baseUrl}/api/internal/dyna/voice/ask, JSON {user_id, session_id, question},
 * X-Dyna-Timestamp (seconds) and X-Dyna-Signature = hex HMAC-SHA256(secret, `${timestamp}.${body}`).
 */
export async function askAtlas({ baseUrl, secret, userId, sessionId, question, fetch: doFetch = fetch, now = Date.now }) {
  const body = JSON.stringify({ user_id: userId, session_id: sessionId, question })
  const timestamp = String(Math.floor(now() / 1000))
  const signature = createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex')

  try {
    const response = await doFetch(`${baseUrl}/api/internal/dyna/voice/ask`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Dyna-Timestamp': timestamp, 'X-Dyna-Signature': signature },
      body,
    })
    const data = await response.json().catch(() => ({}))
    if (!response.ok) return { error: data.message || "I couldn't get that from Atlas." }
    return data
  } catch {
    return { error: "I couldn't reach Atlas just now." }
  }
}
