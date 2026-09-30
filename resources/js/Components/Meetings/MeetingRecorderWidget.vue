<script setup>
import { ref, computed, onMounted } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { MicrophoneIcon, PauseIcon, PlayIcon, StopIcon, XMarkIcon, CheckCircleIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { useMeetingRecorder } from '@/Composables/meetings/useMeetingRecorder'
import MeetingStartModal from './MeetingStartModal.vue'
import AppModal from '@/Components/AppModal.vue'

const page = usePage()
const canRecord = computed(() => page.props.canRecordMeetings === true)

const r = useMeetingRecorder()
const showStart = ref(false)
const showStop = ref(false)
const startError = ref('')

const active = computed(() => ['recording', 'paused', 'finishing'].includes(r.status.value))
const clock = computed(() => {
  const s = Math.floor(r.elapsedMs.value / 1000)
  const h = String(Math.floor(s / 3600)).padStart(2, '0')
  const m = String(Math.floor((s % 3600) / 60)).padStart(2, '0')
  const sec = String(s % 60).padStart(2, '0')
  return `${h}:${m}:${sec}`
})
// five bars share the live level with a fixed shape so it reads as a waveform
const bars = computed(() => [0.5, 0.8, 1, 0.7, 0.45].map((k) => 4 + Math.round(r.level.value * 22 * k)))

async function begin(details) {
  startError.value = ''
  const ok = await r.start(details)
  if (ok) showStart.value = false
  else startError.value = r.errorMessage.value
}

async function confirmStop() {
  showStop.value = false
  await r.stop()
}

onMounted(() => { if (canRecord.value) r.recover() })
</script>

<template>
  <div v-if="canRecord" class="print:hidden">
    <!-- Idle tab, docked on the left edge (SOS owns the right edge) -->
    <button
      v-if="!active && r.status.value !== 'error' && !r.unfinished.value && !r.justFinishedId.value"
      type="button"
      class="fixed left-0 md:left-60 top-1/2 z-40 flex -translate-y-1/2 items-center gap-1.5 rounded-r-xl bg-indigo-700 py-2.5 pl-2 pr-3 text-white shadow-lg transition hover:bg-indigo-800 hover:pl-3 focus:outline-none focus:ring-2 focus:ring-indigo-400"
      aria-label="Record a meeting"
      title="Record a meeting"
      @click="showStart = true"
    >
      <MicrophoneIcon class="h-5 w-5" />
    </button>

    <!-- Active recording card -->
    <div v-if="active" class="fixed bottom-4 left-4 md:left-[16rem] z-40 w-64 rounded-2xl border border-slate-200 bg-white p-4 shadow-xl" role="status" aria-live="polite">
      <div class="flex items-center gap-2">
        <span class="relative flex h-2.5 w-2.5">
          <span v-if="r.status.value === 'recording'" class="absolute inline-flex h-full w-full animate-ping rounded-full bg-red-500 opacity-60"></span>
          <span class="relative inline-flex h-2.5 w-2.5 rounded-full" :class="r.status.value === 'recording' ? 'bg-red-600' : 'bg-slate-400'"></span>
        </span>
        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">
          {{ r.status.value === 'recording' ? 'Recording' : r.status.value === 'paused' ? 'Paused' : 'Saving…' }}
        </span>
      </div>
      <div class="mt-2 flex items-end justify-between">
        <span class="font-mono text-2xl font-semibold tabular-nums text-slate-900">{{ clock }}</span>
        <span class="flex h-7 items-end gap-0.5" aria-hidden="true">
          <span v-for="(h, i) in bars" :key="i" class="w-1 rounded-full bg-indigo-500 transition-all duration-100" :style="{ height: h + 'px' }"></span>
        </span>
      </div>
      <p v-if="r.pendingChunks.value > 0" class="mt-2 text-xs text-amber-700">{{ r.pendingChunks.value }} upload{{ r.pendingChunks.value > 1 ? 's' : '' }} pending — keep this tab open.</p>
      <div v-if="r.status.value !== 'finishing'" class="mt-3 flex gap-2">
        <button v-if="r.status.value === 'recording'" type="button" class="flex flex-1 items-center justify-center gap-1.5 rounded-lg border border-slate-200 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="r.pause()">
          <PauseIcon class="h-4 w-4" /> Pause
        </button>
        <button v-else type="button" class="flex flex-1 items-center justify-center gap-1.5 rounded-lg border border-slate-200 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="r.resume()">
          <PlayIcon class="h-4 w-4" /> Resume
        </button>
        <button type="button" class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-indigo-600 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="showStop = true">
          <StopIcon class="h-4 w-4" /> Stop
        </button>
      </div>
    </div>

    <!-- Unfinished recording after a reload -->
    <div v-if="r.unfinished.value && !active" class="fixed bottom-4 left-4 md:left-[16rem] z-40 w-72 rounded-2xl border border-amber-200 bg-amber-50 p-4 shadow-xl">
      <div class="flex items-start gap-2 text-sm text-amber-900">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0" />
        <div>
          <p class="font-semibold">Unfinished recording</p>
          <p class="mt-0.5 text-xs">“{{ r.unfinished.value.title }}” stopped when the page reloaded. Finish it to get the transcript and minutes for the audio that was saved.</p>
        </div>
      </div>
      <button type="button" class="mt-3 w-full rounded-lg bg-indigo-600 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="r.finishUnfinished()">Finish &amp; process</button>
    </div>

    <!-- Finished -->
    <div v-if="r.justFinishedId.value && !active" class="fixed bottom-4 left-4 md:left-[16rem] z-40 w-64 rounded-2xl border border-slate-200 bg-white p-4 shadow-xl">
      <button type="button" class="absolute right-2 top-2 text-slate-400 hover:text-slate-600" aria-label="Dismiss" @click="r.dismissFinished()"><XMarkIcon class="h-4 w-4" /></button>
      <div class="flex items-center gap-2 text-sm font-semibold text-slate-900"><CheckCircleIcon class="h-5 w-5 text-emerald-600" /> Recording saved</div>
      <p class="mt-1 text-xs text-slate-600">The transcript and minutes are being prepared.</p>
      <Link :href="route('meetings.show', r.justFinishedId.value)" class="mt-3 block rounded-lg bg-indigo-600 py-2 text-center text-sm font-medium text-white hover:bg-indigo-700" @click="r.dismissFinished()">Open meeting</Link>
    </div>

    <!-- Error -->
    <div v-if="r.status.value === 'error'" class="fixed bottom-4 left-4 md:left-[16rem] z-40 w-72 rounded-2xl border border-red-200 bg-red-50 p-4 shadow-xl">
      <p class="text-sm text-red-800">{{ r.errorMessage.value }}</p>
      <button type="button" class="mt-3 w-full rounded-lg border border-red-200 bg-white py-2 text-sm font-medium text-red-700 hover:bg-red-50" @click="r.dismissError()">Dismiss</button>
    </div>

    <MeetingStartModal :show="showStart" :busy="r.status.value === 'starting'" :error="startError" @close="showStart = false" @start="begin" />

    <AppModal :show="showStop" title="End this meeting?" size="sm" @close="showStop = false">
      <p class="text-sm text-slate-600">Recording will stop and the audio will be transcribed. Draft minutes are prepared afterwards for you to review.</p>
      <div class="mt-5 flex justify-end gap-2">
        <button type="button" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100" @click="showStop = false">Keep recording</button>
        <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="confirmStop">End meeting</button>
      </div>
    </AppModal>
  </div>
</template>
