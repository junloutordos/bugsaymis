import { ref, computed } from 'vue'
import axios from 'axios'
import { router, usePage } from '@inertiajs/vue3'
import micWorkletUrl from '@/audio/mic-worklet.js?url'
import { createPlayer } from '@/audio/player'
import { useDynaChat, messageKey } from './useDynaChat'

/*
 * Realtime voice with Dyna. Module-level state (like useDynaChat) so the panel and the full page share one session.
 * States: idle | connecting | listening | thinking | speaking | confirming | muted | error | reconnecting
 * Returns refs. The audio pipeline is: mic -> worklet (16 kHz PCM16, voice-gated) -> WebSocket -> gateway -> Nova,
 * and Nova's 24 kHz PCM16 comes back the same way into the player.
 */
const state = ref('idle')
const error = ref('')
const muted = ref(false)
const captionsOn = ref(true)
const micLevel = ref(0)
const outLevel = ref(0)
const liveCaption = ref({ role: '', text: '' })
const cards = ref([]) // tables, steps and reports for the current answer, drawn on the voice screen
const transcript = ref([]) // the current exchange only: [your words, Dyna's reply]; a new question replaces it
const open = ref(false)
const awaiting = ref(false) // a confirmation card is waiting for the person's tap

let ws = null
let stream = null
let audioCtx = null
let node = null
let player = null
let raf = 0
let userEnded = false
let attempts = 0
let lastAudioAt = 0
let endOfTurn = false      // Dyna has finished sending this answer; go back to listening once it has finished PLAYING
let halfDuplex = false     // phones: do not send the microphone while Dyna speaks (its own voice would interrupt it)
let stopWatching = null
let startedAs = null

// Why the gateway ended a session on purpose (it closes with code 1000 and the reason).
const ENDED = {
  idle: 'Voice ended because it was quiet. Tap the mic to start again.',
  max_duration: 'The voice session reached its time limit.',
  replaced: 'Voice was opened in another tab or window.',
  client_closed: '',
  client_end: '',
}

const friendly = (e) => {
  if (e?.name === 'NotAllowedError' || e?.name === 'SecurityError') return "The microphone is blocked. Allow it from the address bar, then try again."
  if (e?.name === 'NotFoundError' || e?.name === 'OverconstrainedError') return 'No microphone was found on this computer.'
  return e?.response?.data?.message || e?.message || "Voice couldn't start. Please use the text chat."
}

export function useDynaVoice() {
  const chat = useDynaChat()
  const page = usePage()
  const active = computed(() => !['idle', 'error'].includes(state.value))

  const meters = () => {
    if (player && state.value === 'speaking') {
      outLevel.value = player.level()
      // Back to listening once the speech has actually finished playing. After the end-of-turn signal that is almost at once;
      // without it, wait a little longer as a safety net.
      if (!player.isPlaying() && performance.now() - lastAudioAt > (endOfTurn ? 150 : 700)) {
        endOfTurn = false
        state.value = muted.value ? 'muted' : 'listening'
      }
    } else {
      outLevel.value = 0
    }
    raf = requestAnimationFrame(meters)
  }

  // Voice turns also land in the chat history, so the conversation reads the same in text.
  const addCaption = (role, text) => {
    liveCaption.value = { role, text }
    // Nova sends captions in pieces; pieces from the same speaker join one turn. Your next question starts a fresh exchange.
    const turns = transcript.value
    const tail = turns[turns.length - 1]
    if (tail && tail.role === role) tail.text += ' ' + text
    else if (role === 'user') { transcript.value = [{ id: messageKey(), role, text }]; cards.value = [] }
    else turns.push({ id: messageKey(), role, text })
    const messages = chat.messages
    const last = messages.value[messages.value.length - 1]
    if (role === 'user') {
      messages.value.push({ key: messageKey(), role: 'user', content: text })
    } else if (last && last.role === 'assistant' && last.voice) {
      last.content += (last.content ? ' ' : '') + text
    } else {
      messages.value.push({ key: messageKey(), role: 'assistant', content: text, steps: [], links: [], action: null, blocks: [], streaming: false, error: false, stopped: false, feedback: null, id: null, voice: true })
    }
  }

  const lastAssistant = () => {
    const messages = chat.messages
    let last = messages.value[messages.value.length - 1]
    if (!last || last.role !== 'assistant') {
      messages.value.push({ key: messageKey(), role: 'assistant', content: '', steps: [], links: [], action: null, blocks: [], streaming: false, error: false, stopped: false, feedback: null, id: null, voice: true })
      last = messages.value[messages.value.length - 1]
    }
    return last
  }

  const onMessage = (event) => {
    if (event.data instanceof ArrayBuffer) {
      lastAudioAt = performance.now()
      endOfTurn = false
      player?.enqueue(event.data)
      return
    }
    let msg
    try { msg = JSON.parse(event.data) } catch { return }

    if (msg.type === 'state') {
      if (msg.state === 'listening' && msg.interrupted) {
        player?.flush() // really interrupted: drop whatever is still queued
      } else if (msg.state === 'listening') {
        // Normal end of Dyna's turn. Do NOT flush: audio arrives faster than it plays, so the end of the answer is still queued.
        endOfTurn = true
        if (player?.isPlaying()) return // meters() switches to listening when the speech has finished playing
      }
      // Muting only silences the microphone; Dyna can still be heard speaking.
      state.value = msg.state === 'listening' && muted.value ? 'muted' : msg.state
    } else if (msg.type === 'caption') {
      addCaption(msg.role === 'user' ? 'user' : 'assistant', msg.text)
    } else if (msg.type === 'action') {
      lastAssistant().action = { ...msg, state: 'pending' }
      awaiting.value = true
    } else if (msg.type === 'blocks') {
      const drawn = Array.isArray(msg.blocks) ? msg.blocks : []
      lastAssistant().blocks.push(...drawn)
      cards.value.push(...drawn)
    } else if (msg.type === 'navigate') {
      lastAssistant().links.push({ url: msg.url, label: msg.label })
    } else if (msg.type === 'error') {
      error.value = msg.message
    }
  }

  const connect = async () => {
    const { data } = await axios.post(route('dyna.web.voice.token'))
    ws = new WebSocket(`${data.url}${data.url.includes('?') ? '&' : '?'}token=${encodeURIComponent(data.token)}`)
    ws.binaryType = 'arraybuffer'

    await new Promise((resolve, reject) => {
      ws.onopen = resolve
      ws.onerror = () => reject(new Error("Couldn't reach the voice service."))
    })
    ws.onmessage = onMessage
    ws.onclose = (e) => {
      if (userEnded) return
      // The gateway closes on purpose with code 1000 (quiet, time limit, replaced...): that is an ending, not a drop,
      // so never reconnect (it would silently restart a billable session). Only an abnormal close is retried, twice.
      if (e.code === 1000) {
        const message = ENDED[e.reason] ?? 'Voice ended.'
        if (message) error.value = message
        teardown()
        state.value = message ? 'error' : 'idle'
        open.value = message ? open.value : false
        return
      }
      if (attempts < 2) { attempts++; state.value = 'reconnecting'; setTimeout(() => { if (!userEnded) connect().catch(fail) }, 800 * attempts) }
      else fail(new Error('The voice connection dropped. Please try again.'))
    }
  }

  const fail = (e) => {
    error.value = friendly(e)
    state.value = 'error'
    teardown()
  }

  const start = async () => {
    if (active.value) return
    error.value = ''
    transcript.value = []
    cards.value = []
    userEnded = false
    endOfTurn = false
    // Phones play through the speaker next to the microphone: without echo cancelling, Dyna hears itself and cuts itself off.
    halfDuplex = !!window.matchMedia?.('(pointer: coarse)').matches
    attempts = 0
    startedAs = page.props.auth?.user?.id ?? null
    // A microphone left open must never outlive the person: stop if they sign out or the page no longer allows Dyna.
    stopWatching = router.on('navigate', (event) => {
      const props = event.detail.page.props
      if (!props.dyna?.allowed || (props.auth?.user?.id ?? null) !== startedAs) stop()
    })
    state.value = 'connecting'
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 } })
      audioCtx = new (window.AudioContext || window.webkitAudioContext)()
      if (audioCtx.state === 'suspended') await audioCtx.resume()
      await audioCtx.audioWorklet.addModule(micWorkletUrl)
      node = new AudioWorkletNode(audioCtx, 'dyna-mic', { processorOptions: { targetRate: 16000 } })
      node.port.onmessage = (e) => {
        if (e.data.type === 'level') micLevel.value = muted.value ? 0 : e.data.level
        else if (e.data.type === 'pcm' && !muted.value && ws?.readyState === WebSocket.OPEN) {
          if (halfDuplex && (state.value === 'speaking' || player?.isPlaying())) return
          ws.send(e.data.buffer)
        }
      }
      audioCtx.createMediaStreamSource(stream).connect(node)
      player = createPlayer()
      await connect()
      state.value = 'listening'
      raf = requestAnimationFrame(meters)
    } catch (e) {
      fail(e)
    }
  }

  const teardown = () => {
    stopWatching?.(); stopWatching = null
    cancelAnimationFrame(raf)
    try { ws?.close(1000) } catch { /* already closed */ }
    ws = null
    node?.disconnect(); node = null
    stream?.getTracks().forEach((t) => t.stop()); stream = null
    audioCtx?.close().catch(() => {}); audioCtx = null
    player?.close(); player = null
    micLevel.value = 0
    outLevel.value = 0
  }

  const stop = () => {
    userEnded = true
    stopWatching?.(); stopWatching = null
    try { ws?.send(JSON.stringify({ type: 'end' })) } catch { /* socket gone */ }
    teardown()
    state.value = 'idle'
    muted.value = false
    awaiting.value = false
  }

  const toggleMute = () => {
    muted.value = !muted.value
    if (muted.value) { micLevel.value = 0; if (state.value === 'listening') state.value = 'muted' }
    else if (state.value === 'muted') state.value = 'listening'
  }

  const interrupt = () => {
    player?.flush()
    if (ws?.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ type: 'interrupt' }))
    state.value = muted.value ? 'muted' : 'listening'
  }

  /** The confirmation card was handled (confirmed or cancelled). */
  const resolveAction = () => { awaiting.value = false }

  // The orb dims while a card waits for a tap, but never while Dyna is talking.
  const shown = computed(() => (awaiting.value && ['listening', 'muted'].includes(state.value) ? 'confirming' : state.value))

  const label = computed(() => ({
    idle: 'Tap the mic to talk', connecting: 'Connecting…', listening: 'Listening', thinking: 'Thinking', speaking: 'Speaking',
    confirming: 'Waiting for your confirmation', muted: 'Muted', error: 'Voice stopped', reconnecting: 'Reconnecting…', // the reason is shown once, in red, under the orb
  })[shown.value])

  return { state, shown, awaiting, error, muted, captionsOn, micLevel, outLevel, liveCaption, transcript, cards, open, active, label, start, stop, toggleMute, interrupt, resolveAction }
}
