<!-- Waiting-room screen. Dark panel with large numbers, readable across the room. -->
<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'

const props = defineProps({ displayKey: String, initial: Object })

const data = ref(props.initial)
const sound = ref(null)
const clock = ref(new Date())
const current = computed(() => data.value.serving[0])
const others = computed(() => data.value.serving.slice(1))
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
    <main class="grid flex-1 lg:grid-cols-[minmax(0,1fr)_26rem]">
      <section class="flex flex-col items-center justify-center bg-[#0A2A5E] p-6 text-center text-white" aria-live="polite">
        <template v-if="current">
          <p class="text-2xl text-blue-200">Now serving</p>
          <p class="text-[22vw] font-bold leading-none tabular-nums lg:text-[14vw]">{{ current.code }}</p>
          <p class="text-3xl font-semibold">Please go to {{ current.window }}</p>
          <p v-if="others.length" class="mt-8 text-2xl text-blue-200">{{ others.map((s) => `${s.code} at ${s.window}`).join('   ') }}</p>
        </template>
        <p v-else class="text-4xl font-semibold text-blue-200">Please wait for your number</p>
      </section>
      <aside class="p-8">
        <h2 class="mb-3 text-2xl font-bold">Waiting</h2>
        <p v-if="!data.waiting.length" class="text-slate-500">No one is waiting.</p>
        <p v-for="code in data.waiting" :key="code" class="border-b border-slate-200 py-4 text-5xl font-bold tabular-nums">{{ code }}</p>
      </aside>
    </main>
  </div>
</template>
