import { ref } from 'vue'
import axios from 'axios'
import { createChunkQueue } from './meetingChunkQueue'
import { chunkStore } from './chunkStore'
import { audioConstraints, micBlockedByPolicy, MIC_POLICY_MESSAGE } from './micDevices'
import { mixStreams, tabMessage } from './captureMix'
import { createIdleGuard } from './idleGuard'
import { limitStatus } from './recordingLimit'

const CHUNK_MS = 30000
const HEARTBEAT_MS = 60000
const LOCK_NAME = 'crc-meeting-recorder'
const MIME = 'audio/webm;codecs=opus'

// Module-level state: the widget lives in AdminLayout and survives Inertia navigation, and any
// component may read the same recorder.
const status = ref('idle') // idle | starting | recording | paused | finishing | error
const meetingId = ref(null)
const elapsedMs = ref(0)
const level = ref(0)
const pendingChunks = ref(0)
const errorMessage = ref('')
const unfinished = ref(null)
const justFinishedId = ref(null)
const tabNotice = ref('')
const idlePrompt = ref(false)
const endNotice = ref('')
const limitNotice = ref('')

let recorder = null
let stream = null
let tabStream = null
let mixCtx = null
let recordStream = null
let audioCtx = null
let analyser = null
let levelTimer = null
let tickTimer = null
let wakeLock = null
let idleGuard = null
let limitMs = null
let seq = 0
let activeMs = 0
let lastTickAt = 0
let lastChunkActiveMs = 0
let queue = null
let heartbeatTimer = null
let releaseLock = null

const isSupported = () =>
  typeof window !== 'undefined' && !!window.MediaRecorder && MediaRecorder.isTypeSupported(MIME)

const blobToDataUri = (blob) =>
  new Promise((resolve, reject) => {
    const r = new FileReader()
    r.onload = () => resolve(r.result)
    r.onerror = () => reject(r.error)
    r.readAsDataURL(blob)
  })

function micMessage(e) {
  if (e?.name === 'NotAllowedError' && micBlockedByPolicy(document)) return MIC_POLICY_MESSAGE
  if (e?.name === 'NotAllowedError') return 'Microphone access was blocked. Allow it in the browser address bar, then try again.'
  if (e?.name === 'NotFoundError') return 'No microphone was found. Connect one and try again.'
  if (e?.name === 'OverconstrainedError') return 'The selected microphone is no longer available. Choose another one and try again.'
  return 'The microphone could not be started.'
}

function getQueue() {
  if (queue) return queue
  queue = createChunkQueue({
    store: chunkStore,
    onChange: ({ pending }) => { pendingChunks.value = pending },
    onPermanent: (err) => {
      if (err.code === 'not_recording') {
        // The server closed this meeting (e.g. it was idle too long). Keep every unsent chunk on disk and
        // tell the user — never keep showing "Recording" while audio is being discarded.
        endEarly('This recording was closed by the server, so the audio after that point could not be saved. What was saved is being processed.')
        return 'keep'
      }
      if (err.code === 'max_duration' && status.value === 'recording') {
        limitStop()
        return undefined
      }
      // Any other rejection means the server will not accept this audio: say so NOW (not after the meeting has
      // "finished" with nothing saved) and keep the chunk on disk instead of discarding the only copy.
      endEarly(`The audio could not be uploaded (${err.message}). Recording was stopped so you can try again.`)
      return 'keep'
    },
    upload: async (item) => {
      const audio_base64 = await blobToDataUri(item.blob)
      try {
        await axios.post(route('meetings.chunks.store', item.meetingId), {
          seq: item.seq,
          duration_ms: item.durationMs,
          audio_base64, // base64 JSON — Cloudflare WAF blocks multipart uploads
        })
      } catch (e) {
        const s = e.response?.status
        const transient = !s || s >= 500 || [401, 408, 419, 429].includes(s)
        if (!transient) {
          const err = new Error(e.response?.data?.message || 'Upload rejected')
          err.permanent = true
          err.code = e.response?.data?.code
          throw err
        }
        throw e
      }
    },
  })
  return queue
}

function tick() {
  const now = performance.now()
  if (status.value === 'recording') activeMs += now - lastTickAt
  lastTickAt = now
  elapsedMs.value = activeMs
  if (status.value === 'recording') {
    const v = limitStatus(activeMs, limitMs)
    limitNotice.value = v === 'warn' ? 'This recording will stop in about a minute because it reaches its time limit.' : ''
    if (v === 'stop') limitStop()
  }
}

function startTimers() {
  lastTickAt = performance.now()
  tickTimer = setInterval(tick, 250)
  // A paused or briefly-offline recorder produces no chunks; the heartbeat tells the server it is still alive
  // so the stale-recording sweep does not close the meeting mid-break.
  heartbeatTimer = setInterval(() => {
    if (!meetingId.value || !['recording', 'paused'].includes(status.value)) return
    axios.post(route('meetings.heartbeat', meetingId.value)).catch((e) => {
      if (e.response?.status === 409) endEarly('This recording was closed by the server. What was saved is being processed.')
    })
  }, HEARTBEAT_MS)
  try {
    audioCtx = new (window.AudioContext || window.webkitAudioContext)()
    audioCtx.resume?.()
    analyser = audioCtx.createAnalyser()
    analyser.fftSize = 512
    audioCtx.createMediaStreamSource(recordStream || stream).connect(analyser)
    const buf = new Uint8Array(analyser.fftSize)
    levelTimer = setInterval(() => {
      analyser.getByteTimeDomainData(buf)
      let sum = 0
      for (const v of buf) sum += ((v - 128) / 128) ** 2
      level.value = status.value === 'recording' ? Math.min(1, Math.sqrt(sum / buf.length) * 4) : 0
      // A suspended audio context reads as flat silence: never let that stop a real meeting.
      const meterRunning = audioCtx?.state === 'running'
      const verdict = idleGuard ? idleGuard.feed(level.value, status.value === 'recording' && meterRunning) : 'ok'
      idlePrompt.value = verdict === 'prompt'
      if (verdict === 'stop') idleStop()
    }, 100)
  } catch (e) { /* the level meter is cosmetic */ }
}

function stopTimers() {
  limitNotice.value = ''
  idleGuard = null
  idlePrompt.value = false
  clearInterval(tickTimer)
  clearInterval(levelTimer)
  clearInterval(heartbeatTimer)
  level.value = 0
  try { audioCtx?.close() } catch (e) { /* ignore */ }
  audioCtx = null
}

async function acquireWakeLock() {
  try { wakeLock = await navigator.wakeLock?.request('screen') } catch (e) { /* best effort */ }
}
const onVisibility = () => {
  if (document.visibilityState === 'visible' && (status.value === 'recording' || status.value === 'paused')) acquireWakeLock()
}
const guard = (e) => {
  if (['recording', 'paused', 'finishing'].includes(status.value) || pendingChunks.value > 0) {
    e.preventDefault()
    e.returnValue = ''
  }
}

// One recorder per browser: other tabs must not mistake a live recording for an orphan after a reload.
function holdRecorderLock() {
  try {
    navigator.locks?.request(LOCK_NAME, () => new Promise((resolve) => { releaseLock = resolve }))
  } catch (e) { /* Web Locks unavailable: fall back to no cross-tab protection */ }
}
function freeRecorderLock() {
  releaseLock?.()
  releaseLock = null
}

function releaseMedia() {
  tabStream?.getTracks().forEach((t) => t.stop())
  tabStream = null
  try { mixCtx?.close() } catch (e) { /* ignore */ }
  mixCtx = null
  recordStream = null
  stream?.getTracks().forEach((t) => t.stop())
  stream = null
  try { wakeLock?.release() } catch (e) { /* ignore */ }
  wakeLock = null
  document.removeEventListener('visibilitychange', onVisibility)
  freeRecorderLock()
}

// Stop everything that is running, whatever state we were in. Safe to call more than once.
function teardown() {
  stopTimers()
  releaseMedia()
  window.removeEventListener('beforeunload', guard)
  try { if (recorder && recorder.state !== 'inactive') recorder.stop() } catch (e) { /* already stopped */ }
}

// The recording cannot continue (mic lost, recorder error, server closed the meeting): finish what was
// captured, then show WHY — instead of leaving a card that says "Recording" over a dead recorder.
let ending = false
async function endEarly(message) {
  if (ending || !recorder || !['recording', 'paused'].includes(status.value)) return
  ending = true
  try {
    await stop()
  } finally {
    teardown()
    justFinishedId.value = null // show the explanation, not a cheerful "Recording saved"
    errorMessage.value = message
    status.value = 'error'
    ending = false
  }
}

function fail(message) {
  errorMessage.value = message
  status.value = 'error'
}

async function start({ deviceId = '', captureMeeting = false, ...details }) {
  errorMessage.value = ''
  tabNotice.value = ''
  justFinishedId.value = null
  if (!isSupported()) {
    fail('This browser cannot record audio. Please use a current Chrome, Edge, Firefox, or Safari 18.4+.')
    return false
  }
  status.value = 'starting'

  // getDisplayMedia needs a fresh user gesture, so it must come BEFORE the (possibly slow) microphone prompt.
  if (captureMeeting) {
    try {
      tabStream = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: true, selfBrowserSurface: 'exclude' })
    } catch (e) {
      fail(tabMessage(e))
      return false
    }
    if (!tabStream.getAudioTracks().length) {
      releaseMedia()
      fail('No audio was shared. Choose the meeting tab and tick "Also share tab audio" in the browser dialog.')
      return false
    }
  }

  try {
    stream = await navigator.mediaDevices.getUserMedia(audioConstraints(deviceId))
  } catch (e) {
    releaseMedia()
    fail(micMessage(e))
    return false
  }

  recordStream = stream
  if (captureMeeting) {
    mixCtx = new (window.AudioContext || window.webkitAudioContext)()
    await mixCtx.resume?.()
    recordStream = mixStreams(mixCtx, stream, tabStream)
    // The share ended (user clicked "Stop sharing" / closed the tab): keep recording the microphone.
    tabStream.getAudioTracks().forEach((t) => t.addEventListener('ended', () => {
      tabNotice.value = 'Sharing of the meeting audio stopped. Only your microphone is being recorded now.'
    }))
  }
  try {
    const { data } = await axios.post(route('meetings.store'), { ...details, consent: true })
    meetingId.value = data.id
    limitMs = data.max_duration_ms || null
  } catch (e) {
    releaseMedia()
    fail(e.response?.data?.message || 'Could not start the meeting.')
    return false
  }

  seq = 0
  activeMs = 0
  lastChunkActiveMs = 0
  elapsedMs.value = 0
  const q = getQueue()

  recorder = new MediaRecorder(recordStream, { mimeType: MIME, audioBitsPerSecond: captureMeeting ? 48000 : 32000 })
  recorder.ondataavailable = (ev) => {
    if (!ev.data || !ev.data.size) return
    tick()
    const durationMs = Math.round(activeMs - lastChunkActiveMs)
    lastChunkActiveMs = activeMs
    const mySeq = seq++ // assigned synchronously so stop() always knows the final count
    q.push({ key: `${meetingId.value}:${mySeq}`, meetingId: meetingId.value, seq: mySeq, blob: ev.data, durationMs })
  }
  recorder.onerror = () => endEarly('The recorder stopped unexpectedly. Your audio so far was saved and is being processed.')
  stream.getAudioTracks().forEach((t) => {
    t.addEventListener('ended', () => endEarly('The microphone was disconnected. Your audio up to that point was saved and is being processed.'))
  })
  recorder.start(CHUNK_MS)

  // "Still recording?" after a long silence. Starts with the defaults; the admin-configured values replace them
  // as soon as they arrive (non-blocking, so a slow response never delays the recording).
  endNotice.value = ''
  idlePrompt.value = false
  idleGuard = createIdleGuard({ idleMs: 15 * 60000, graceMs: 2 * 60000 })
  axios.get(route('meetings.quota'))
    .then(({ data }) => { if (idleGuard) idleGuard = createIdleGuard({ idleMs: data.idle_minutes * 60000, graceMs: data.idle_grace_minutes * 60000 }) })
    .catch(() => { /* keep the defaults */ })

  status.value = 'recording'
  holdRecorderLock()
  startTimers()
  acquireWakeLock()
  document.addEventListener('visibilitychange', onVisibility)
  window.addEventListener('beforeunload', guard)
  return true
}

function pause() {
  if (status.value !== 'recording') return
  tick()
  recorder.pause()
  status.value = 'paused'
}

function resume() {
  if (status.value !== 'paused') return
  recorder.resume()
  lastTickAt = performance.now()
  status.value = 'recording'
}

async function postFinish(id, expected) {
  const delays = [0, 2000, 5000]
  for (const d of delays) {
    if (d) await new Promise((r) => setTimeout(r, d))
    try {
      await axios.post(route('meetings.finish', id), expected == null ? {} : { expected_chunks: expected })
      return true
    } catch (e) { /* retry */ }
  }
  return false
}

async function stop() {
  if (!recorder || status.value === 'finishing') return null
  tick()
  status.value = 'finishing'
  await new Promise((resolve) => {
    if (recorder.state === 'inactive') return resolve()
    recorder.onstop = resolve
    recorder.stop()
  })
  stopTimers()
  releaseMedia()
  await getQueue().idle()

  const id = meetingId.value
  const ok = await postFinish(id, seq)
  window.removeEventListener('beforeunload', guard)
  if (!ok) {
    fail('Your audio is saved, but the meeting could not be finalized. It will be processed automatically in a few minutes.')
    return null
  }
  justFinishedId.value = id
  recorder = null
  meetingId.value = null
  status.value = 'idle'
  return id
}

// After a full page reload the MediaRecorder is gone. Flush any chunks left in IndexedDB, then let
// the user finish the orphaned meeting (the server also auto-closes it after 10 idle minutes).
async function recover() {
  if (status.value !== 'idle') return
  try {
    if (navigator.locks) {
      const free = await navigator.locks.request(LOCK_NAME, { ifAvailable: true }, (lock) => !!lock)
      if (!free) return // another tab is recording right now — its meeting is not an orphan
    }
  } catch (e) { /* no Web Locks: fall through */ }
  try {
    const { data } = await axios.get(route('meetings.active'))
    unfinished.value = data.meeting
  } catch (e) { /* not fatal */ }
  try { await getQueue().hydrate() } catch (e) { /* not fatal */ }
}

async function finishUnfinished() {
  if (!unfinished.value) return
  await getQueue().idle()
  const ok = await postFinish(unfinished.value.id, null)
  if (ok) {
    justFinishedId.value = unfinished.value.id
    unfinished.value = null
  } else {
    errorMessage.value = 'Could not finish the recording. Try again in a moment.'
  }
}

const dismissFinished = () => { justFinishedId.value = null; endNotice.value = '' }

async function limitStop() {
  limitMs = null
  const id = await stop()
  if (id) endNotice.value = 'The recording stopped because it reached its time limit. Everything recorded up to then was saved.'
}

async function idleStop() {
  idleGuard = null
  idlePrompt.value = false
  const id = await stop()
  if (id) endNotice.value = 'The recording stopped automatically after a long silence. Everything recorded so far was saved.'
}

function confirmStillHere() {
  idleGuard?.confirm()
  idlePrompt.value = false
}
const dismissError = () => { errorMessage.value = ''; if (status.value === 'error') status.value = 'idle' }

export function useMeetingRecorder() {
  return {
    status, meetingId, elapsedMs, level, pendingChunks, errorMessage, unfinished, justFinishedId, tabNotice, idlePrompt, endNotice, limitNotice, confirmStillHere,
    isSupported, start, pause, resume, stop, recover, finishUnfinished, dismissFinished, dismissError,
  }
}
