<!-- Waiting-room screen: large numbers readable across the room, and the QR that joins the line. -->
<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'

const props = defineProps({ displayKey: String, initial: Object })

const data = ref(props.initial)
const sound = ref(null)
const clock = ref(new Date())
const current = computed(() => data.value.serving[0])
let timers = []
const misses = ref(0)
let lastCall = current.value?.called_at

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

async function refresh() {
  try {
    const next = (await axios.get(route('request-center.display.data', props.displayKey))).data
    if (!Array.isArray(next?.serving)) throw new Error('not queue data') // an error or challenge page
    misses.value = 0
    data.value = next
    if (current.value && current.value.called_at !== lastCall) chime()
    lastCall = current.value?.called_at
  } catch {
    // Keep the last numbers; the next poll tries again, and the screen says so if it keeps failing.
    misses.value++
  }
}

const enableSound = () => { sound.value = new (window.AudioContext || window.webkitAudioContext)(); chime() }

onMounted(() => { timers = [setInterval(refresh, 5000), setInterval(() => { clock.value = new Date() }, 30000)] })
onUnmounted(() => timers.forEach(clearInterval))
</script>

<template>
  <Head title="Now serving" />
  <div class="flex min-h-screen flex-col bg-white text-slate-900">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-6 py-4">
      <div class="flex items-center gap-3">
        <img src="/images/atlas-mark.png" alt="" class="h-10 w-10" />
        <div><p class="font-bold">Registrar Request Center</p><p class="text-sm text-slate-500">PSHS Caraga Region Campus</p></div>
      </div>
      <div class="flex items-center gap-4 text-sm text-slate-500">
        <button v-if="!sound" type="button" class="rounded-lg border border-slate-200 px-3 py-2 font-semibold text-slate-700" @click="enableSound">Turn sound on</button>
        {{ clock.toLocaleString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' }) }}
      </div>
    </header>
    <p v-if="misses >= 3" class="bg-warning-50 px-6 py-3 text-center text-lg font-semibold text-warning-700">Reconnecting. The numbers shown may be old. If this stays, reload the page or ask for the new screen address.</p>
    <main :class="['grid flex-1 gap-5 bg-canvas p-5', data.join ? 'lg:grid-cols-[minmax(0,1fr)_25rem]' : '']">
      <div class="flex flex-col gap-5">
        <section :class="['grid flex-1 gap-5', data.serving.length > 1 ? 'sm:grid-cols-2' : '']" aria-live="polite">
          <p v-if="!current" class="flex items-center justify-center rounded-3xl border border-slate-200 bg-white p-10 text-4xl font-semibold text-slate-500">Please wait for your number</p>
          <div v-for="(s, i) in data.serving" :key="s.code" :class="['flex flex-col items-center justify-center rounded-3xl p-6 text-center', i === 0 ? 'rc-new text-white' : 'border border-slate-200 bg-white']">
            <p class="text-2xl">{{ i === 0 ? 'Now calling' : 'Now serving' }}</p>
            <p :class="['font-extrabold leading-none tabular-nums', data.serving.length > 1 ? 'text-[9vw] lg:text-[7vw]' : 'text-[20vw] lg:text-[13vw]']">{{ s.code }}</p>
            <p class="text-4xl font-bold">{{ s.window }}</p>
          </div>
        </section>
        <section class="grid gap-5 sm:grid-cols-2">
          <div v-for="l in data.lines" :key="l.name" class="rounded-3xl border border-slate-200 bg-white p-5">
            <p class="text-slate-500">Next for {{ l.name }}</p>
            <p v-if="!l.waiting.length" class="mt-2 text-2xl text-slate-400">No one is waiting</p>
            <p v-else class="mt-2 flex flex-wrap gap-x-6 text-4xl font-bold tabular-nums"><span v-for="code in l.waiting" :key="code">{{ code }}</span></p>
          </div>
        </section>
      </div>
      <aside v-if="data.join" class="flex flex-col items-center justify-center gap-4 rounded-3xl border border-slate-200 bg-white p-6 text-center">
        <p class="text-3xl font-bold">Get your number on your phone</p>
        <img :src="data.join" alt="QR code to get a queue number" class="w-72 max-w-full rounded-2xl border border-slate-200 bg-[#fff] p-3" />
        <p class="text-lg text-slate-500">Point your camera at the code</p>
        <p class="text-sm text-slate-400">The code changes every few minutes</p>
      </aside>
    </main>
  </div>
</template>

<style scoped>
.rc-new { background: radial-gradient(120% 90% at 50% 25%, #10b981, #047857 62%, #065f46); box-shadow: 0 0 50px rgba(16, 185, 129, 0.4); }
</style>
