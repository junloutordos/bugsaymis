import { ref, computed } from 'vue'
import axios from 'axios'
import micWorkletUrl from '@/audio/mic-worklet.js?url'
import { createPlayer } from '@/audio/player'
import { useDynaChat } from './useDynaChat'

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

const friendly = (e) => {
  if (e?.name === 'NotAllowedError' || e?.name === 'SecurityError') return "The microphone is blocked. Allow it from the address bar, then try again."
  if (e?.name === 'NotFoundError' || e?.name === 'OverconstrainedError') return 'No microphone was found on this computer.'
  return e?.response?.data?.message || e?.message || "Voice couldn't start. Please use the text chat."
}

export function useDynaVoice() {
  const chat = useDynaChat()
  const active = computed(() => !['idle', 'error'].includes(state.value))

  const meters = () => {
    if (player && state.value === 'speaking') {
      outLevel.value = player.level()
      // Safety net in case the end-of-turn signal never arrives: once the speaker has been silent for a moment, listen again.
      if (!player.isPlaying() && performance.now() - lastAudioAt > 700) state.value = muted.value ? 'muted' : 'listening'
    } else {
      outLevel.value = 0
    }
    raf = requestAnimationFrame(meters)
  }

  // Voice turns also land in the chat history, so the conversation reads the same in text.
  const addCaption = (role, text) => {
    liveCaption.value = { role, text }
    const messages = chat.messages
    const last = messages.value[messages.value.length - 1]
    if (role === 'user') {
      messages.value.push({ role: 'user', content: text })
    } else if (last && last.role === 'assistant' && last.voice) {
      last.content += (last.content ? ' ' : '') + text
    } else {
      messages.value.push({ role: 'assistant', content: text, steps: [], links: [], action: null, streaming: false, error: false, stopped: false, feedback: null, id: null, voice: true })
    }
  }

  const lastAssistant = () => {
    const messages = chat.messages
    let last = messages.value[messages.value.length - 1]
    if (!last || last.role !== 'assistant') {
      messages.value.push({ role: 'assistant', content: '', steps: [], links: [], action: null, streaming: false, error: false, stopped: false, feedback: null, id: null, voice: true })
      last = messages.value[messages.value.length - 1]
    }
    return last
  }

  const onMessage = (event) => {
    if (event.data instanceof ArrayBuffer) {
      lastAudioAt = performance.now()
      player?.enqueue(event.data)
      return
    }
    let msg
    try { msg = JSON.parse(event.data) } catch { return }

    if (msg.type === 'state') {
      if (msg.state === 'listening') player?.flush()
      // Muting only silences the microphone; Dyna can still be heard speaking.
      state.value = msg.state === 'listening' && muted.value ? 'muted' : msg.state
    } else if (msg.type === 'caption') {
      addCaption(msg.role === 'user' ? 'user' : 'assistant', msg.text)
    } else if (msg.type === 'action') {
      lastAssistant().action = { ...msg, state: 'pending' }
      awaiting.value = true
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
    attempts = 0
    ws.onmessage = onMessage
    ws.onclose = () => {
      if (userEnded) return
      if (attempts < 2) { attempts++; state.value = 'reconnecting'; setTimeout(() => connect().catch(fail), 800 * attempts) }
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
    userEnded = false
    state.value = 'connecting'
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 } })
      audioCtx = new (window.AudioContext || window.webkitAudioContext)()
      if (audioCtx.state === 'suspended') await audioCtx.resume()
      await audioCtx.audioWorklet.addModule(micWorkletUrl)
      node = new AudioWorkletNode(audioCtx, 'dyna-mic', { processorOptions: { targetRate: 16000 } })
      node.port.onmessage = (e) => {
        if (e.data.type === 'level') micLevel.value = muted.value ? 0 : e.data.level
        else if (e.data.type === 'pcm' && !muted.value && ws?.readyState === WebSocket.OPEN) ws.send(e.data.buffer)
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
    confirming: 'Waiting for your confirmation', muted: 'Muted', error: error.value || 'Voice stopped', reconnecting: 'Reconnecting…',
  })[shown.value])

  return { state, shown, awaiting, error, muted, captionsOn, micLevel, outLevel, liveCaption, open, active, label, start, stop, toggleMute, interrupt, resolveAction }
}
