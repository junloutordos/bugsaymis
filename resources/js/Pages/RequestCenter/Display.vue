<!-- Waiting-room screen: large numbers readable across the room, and the QR that joins the line. -->
<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import { ArrowsPointingOutIcon, SpeakerWaveIcon, SpeakerXMarkIcon } from '@heroicons/vue/24/outline'
import { callSentence } from './Components/requestForm'

const props = defineProps({ displayKey: String, initial: Object })

const data = ref(props.initial)
const sound = ref(null)
const voice = ref(true)
const clock = ref(new Date())
const current = computed(() => data.value.serving[0])
const others = computed(() => data.value.serving.slice(1))
let timers = []
let lock = null
const misses = ref(0)
let lastCall = current.value?.called_at

const time = computed(() => clock.value.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' }))
const date = computed(() => clock.value.toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'Asia/Manila' }))

function chime() {
  if (!sound.value) return
  ;[660, 880].forEach((hz, i) => {
    const osc = sound.value.createOscillator()
    const gain = sound.value.createGain()
    const at = sound.value.currentTime + i * 0.35
    osc.frequency.value = hz
    gain.gain.setValueAtTime(0.25, at)
    gain.gain.exponentialRampToValueAtTime(0.001, at + 0.6)
    osc.connect(gain).connect(sound.value.destination)
    osc.start(at)
    osc.stop(at + 0.6)
  })
}

function say(call) {
  if (!sound.value || !voice.value || !call || !window.speechSynthesis) return
  const words = new SpeechSynthesisUtterance(callSentence(call.code, call.window))
  words.lang = 'en-PH'
  words.rate = 0.9
  window.speechSynthesis.cancel()
  setTimeout(() => window.speechSynthesis.speak(words), 1000) // after the chime
}

async function refresh() {
  try {
    const next = (await axios.get(route('request-center.display.data', props.displayKey))).data
    if (!Array.isArray(next?.serving)) throw new Error('not queue data') // an error or challenge page
    misses.value = 0
    data.value = next
    if (current.value && current.value.called_at !== lastCall) { chime(); say(current.value) }
    lastCall = current.value?.called_at
  } catch {
    // Keep the last numbers; the next poll tries again, and the screen says so if it keeps failing.
    misses.value++
  }
}

// Browsers only play sound after a press.
function toggleSound() {
  if (!sound.value) {
    sound.value = new (window.AudioContext || window.webkitAudioContext)()
    voice.value = true
    chime()
    say(current.value)
    return
  }
  voice.value = !voice.value
  if (!voice.value) window.speechSynthesis?.cancel()
}

const fullScreen = () => (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.())

// Keep the television awake; the lock is dropped whenever the tab is hidden.
async function stayAwake() {
  if (document.visibilityState !== 'visible') return
  try { lock = await navigator.wakeLock?.request('screen') } catch { /* not allowed here */ }
}

onMounted(() => {
  timers = [setInterval(refresh, 5000), setInterval(() => { clock.value = new Date() }, 15000)]
  stayAwake()
  document.addEventListener('visibilitychange', stayAwake)
})
onUnmounted(() => {
  timers.forEach(clearInterval)
  document.removeEventListener('visibilitychange', stayAwake)
  lock?.release?.()
  window.speechSynthesis?.cancel()
})
</script>

<template>
  <Head title="Now serving" />
  <div class="flex min-h-screen flex-col bg-canvas text-slate-900 lg:h-screen lg:overflow-hidden">
    <header class="flex flex-wrap items-center gap-4 bg-indigo-500 px-6 py-3 text-[#fff]">
      <img src="/images/atlas-mark.png" alt="" class="h-12 w-12 rounded-xl bg-[#fff] p-1" />
      <div class="mr-auto">
        <p class="text-xl font-bold lg:text-2xl">Registrar Request Center</p>
        <p class="text-sm">PSHS Caraga Region Campus</p>
      </div>
      <div class="text-right">
        <p class="text-2xl font-bold tabular-nums lg:text-3xl">{{ time }}</p>
        <p class="text-sm">{{ date }}</p>
      </div>
      <button type="button" class="flex items-center gap-2 rounded-xl border border-white/60 px-3 py-2 text-sm font-semibold hover:bg-white/10" :aria-pressed="!!sound && voice" @click="toggleSound">
        <component :is="sound && voice ? SpeakerWaveIcon : SpeakerXMarkIcon" class="h-5 w-5" />
        {{ !sound ? 'Turn sound on' : voice ? 'Voice on' : 'Voice off' }}
      </button>
      <button type="button" class="flex items-center gap-2 rounded-xl border border-white/60 px-3 py-2 text-sm font-semibold hover:bg-white/10" @click="fullScreen">
        <ArrowsPointingOutIcon class="h-5 w-5" />Full screen
      </button>
    </header>
    <p v-if="misses >= 3" class="bg-warning-50 px-6 py-3 text-center text-lg font-semibold text-warning-700">Reconnecting. The numbers shown may be old. If this stays, reload the page or ask for the new screen address.</p>

    <main class="grid flex-1 gap-5 p-5 lg:min-h-0 lg:grid-cols-[minmax(0,1fr)_26vw]">
      <div class="flex min-h-0 flex-col gap-5">
        <section class="flex min-h-[16rem] flex-1 flex-col" aria-live="polite">
          <p v-if="!current" class="flex flex-1 items-center justify-center rounded-[2rem] border border-slate-200 bg-white p-10 text-center text-4xl font-semibold text-slate-500">Please wait for your number</p>
          <div v-else :key="current.called_at" class="rc-call flex min-h-0 flex-1 flex-col items-center justify-center rounded-[2rem] p-4 text-center text-[#fff]">
            <p class="text-2xl lg:text-4xl">Now calling</p>
            <p class="rc-number font-extrabold tabular-nums">{{ current.code }}</p>
            <p class="rc-window rounded-full bg-[#fff] px-10 py-1 font-bold">{{ current.window }}</p>
          </div>
        </section>

        <section v-if="others.length" class="flex flex-wrap gap-4">
          <div v-for="s in others" :key="s.code" class="flex flex-1 items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white px-6 py-3">
            <span class="text-2xl">{{ s.window }}</span><span class="text-4xl font-extrabold tabular-nums lg:text-5xl">{{ s.code }}</span>
          </div>
        </section>

        <section class="grid gap-5 sm:grid-cols-2">
          <div v-for="l in data.lines" :key="l.name" class="rounded-3xl border border-slate-200 bg-white p-5">
            <p class="text-xl font-semibold text-slate-500">Next for {{ l.name }}</p>
            <p v-if="!l.waiting.length" class="mt-2 text-2xl text-slate-400">No one is waiting</p>
            <p v-else class="rc-chips mt-2 flex flex-wrap gap-2 text-3xl font-bold tabular-nums">
              <span v-for="(code, i) in l.waiting" :key="code" :class="['rounded-xl px-3 py-1', i === 0 ? 'bg-indigo-600 text-[#fff]' : 'bg-indigo-50']">{{ code }}</span>
            </p>
          </div>
        </section>
      </div>

      <aside class="flex min-h-0 flex-col items-center justify-center gap-4 rounded-[2rem] border border-slate-200 bg-white p-6 text-center">
        <template v-if="data.join">
          <p class="text-2xl font-bold leading-tight lg:text-3xl">Get your number on your phone</p>
          <img :src="data.join" alt="QR code to get a queue number" class="rc-qr rounded-2xl border border-slate-200 bg-[#fff] p-3" />
          <ol class="space-y-2 text-left text-lg lg:text-xl">
            <li v-for="(text, i) in ['Scan the code with your camera', 'Tap Get my number', 'Wait for the green alert']" :key="text" class="flex items-center gap-3">
              <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-indigo-600 text-base font-bold text-[#fff]">{{ i + 1 }}</span>{{ text }}
            </li>
          </ol>
          <p class="text-sm text-slate-400">The code changes every few minutes</p>
        </template>
        <template v-else>
          <p class="text-3xl font-bold">The queue is closed</p>
          <p class="text-lg text-slate-500">Please ask at the window.</p>
        </template>
      </aside>
    </main>
  </div>
</template>

<style scoped>
.rc-call { background: radial-gradient(120% 90% at 50% 25%, #10b981, #047857 62%, #065f46); box-shadow: 0 20px 60px rgba(4, 120, 87, 0.28); animation: rc-arrive 0.9s ease-out; }
.rc-number { font-size: min(15vw, 26vh); line-height: 1; }
@media (min-width: 1024px) { .rc-chips { font-size: min(2.4vw, 2.5rem); } }
.rc-window { font-size: min(5vw, 7vh); color: #047857; }
.rc-qr { width: min(100%, 34vh, 22rem); }
@keyframes rc-arrive { from { transform: scale(0.96); box-shadow: 0 0 0 12px rgba(16, 185, 129, 0.55); } }
@media (prefers-reduced-motion: reduce) { .rc-call { animation: none; } }
</style>
