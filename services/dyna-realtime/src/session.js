/**
 * One voice conversation between a browser and Nova. The gateway only relays audio and captions; every Atlas
 * question is handed to Laravel (askAtlas), so voice and text share one permission filter.
 *
 * `nova` is any object with audioIn(buf), toolResult(id, json), interrupt(), renew(), close() that emits
 * 'audio'(Buffer) 'text'({role,text}) 'tool'({id,name,input}) 'interrupted' 'error'(Error).
 * `send(frame)` writes a Buffer (audio) or a JSON string (state/caption/action/navigate/error) to the browser.
 */
export function createSession({ userId, sessionId, nova, send, onClose, askAtlas, idleMs = 30_000, renewMs = 7 * 60_000, maxMs = 30 * 60_000 }) {
  let closed = false
  let speaking = false
  let pendingTools = 0
  const timers = {}
  const json = (obj) => send(JSON.stringify(obj))
  const state = (s) => json({ type: 'state', state: s })

  const armIdle = () => {
    clearTimeout(timers.idle)
    if (pendingTools > 0 || closed) return
    timers.idle = setTimeout(() => close('idle'), idleMs)
  }

  const close = (why) => {
    if (closed) return
    closed = true
    for (const t of Object.values(timers)) { clearTimeout(t); clearInterval(t) }
    Promise.resolve(nova.close()).catch(() => {})
    onClose(why)
  }

  // Idle means nobody is doing anything: the person is silent AND Dyna is neither speaking, writing nor waiting on Atlas.
  nova.on('audio', (pcm) => {
    armIdle()
    if (!speaking) { speaking = true; state('speaking') }
    send(pcm)
  })
  nova.on('text', ({ role, text }) => { armIdle(); json({ type: 'caption', role, text }) })
  // A real interruption (the person talked over Dyna, or pressed stop) is flagged so the browser drops what is still queued to
  // play. The normal end of Dyna's turn is NOT flagged: audio arrives faster than it plays, so flushing then would cut the tail.
  const interrupted = () => { speaking = false; json({ type: 'state', state: 'listening', interrupted: true }) }
  nova.on('interrupted', interrupted)
  nova.on('turnEnd', () => { if (speaking) { speaking = false; state('listening') } })
  nova.on('error', () => {
    json({ type: 'error', message: 'The voice connection dropped. Please try again.' })
    close('nova_error')
  })

  nova.on('tool', async ({ id, name, input }) => {
    if (name !== 'ask_atlas') return nova.toolResult(id, { error: 'That tool is not available.' })
    speaking = false
    state('thinking')
    pendingTools++
    clearTimeout(timers.idle) // a slow answer must not be cut off

    let result
    try {
      result = await askAtlas({ userId, sessionId, question: String(input?.question ?? '') })
    } catch {
      result = { error: "I couldn't get that from Atlas." }
    } finally {
      pendingTools--
      if (!closed) armIdle()
    }

    if (result.pending_action_id) json({ type: 'action', ...result })
    if (result.navigate) json({ type: 'navigate', ...result.navigate })
    // Cards are drawn by the browser. Nova only needs to know how many were shown, never their contents.
    if (Array.isArray(result.blocks) && result.blocks.length) {
      json({ type: 'blocks', blocks: result.blocks })
      const { blocks, ...rest } = result
      result = { ...rest, cards_shown: blocks.length }
    }
    nova.toolResult(id, result)
  })

  timers.renew = setInterval(() => { Promise.resolve(nova.renew()).catch(() => close('renew_failed')) }, renewMs)
  timers.max = setTimeout(() => close('max_duration'), maxMs)
  armIdle()
  state('listening')

  return {
    pushAudio(buf) {
      if (closed) return
      armIdle()
      nova.audioIn(buf)
    },
    interrupt() {
      if (closed) return
      nova.interrupt()
      interrupted()
    },
    close,
  }
}
