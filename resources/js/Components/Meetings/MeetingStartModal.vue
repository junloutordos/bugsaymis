<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import { XMarkIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline'
import { listMicrophones, needsPermissionForLabels, micBlockedByPolicy, MIC_POLICY_MESSAGE } from '@/Composables/meetings/micDevices'
import { canCaptureTabAudio } from '@/Composables/meetings/captureMix'

const props = defineProps({ show: Boolean, busy: Boolean, error: { type: String, default: '' } })
const emit = defineEmits(['close', 'start'])

const title = ref('')
const venue = ref('')
const agenda = ref('')
const languageMode = ref('multi3')
const consent = ref(false)
const captureMeeting = ref(false)
const quota = ref(null)
const noQuota = computed(() => quota.value && quota.value.allowed_minutes <= 0)
const canCapture = canCaptureTabAudio()
const query = ref('')
const results = ref([])
const chosen = ref([])
let searchTimer = null

// ── Microphone picker ───────────────────────────────────────────────────────────────────────────
const MIC_KEY = 'crc-meeting-mic'
const microphones = ref([])
const deviceId = ref('') // '' = system default
const micNote = ref('')

const readSavedMic = () => { try { return localStorage.getItem(MIC_KEY) || '' } catch (e) { return '' } }
const saveMic = (id) => { try { localStorage.setItem(MIC_KEY, id) } catch (e) { /* private window */ } }

async function loadMicrophones() {
  micNote.value = ''
  if (!navigator.mediaDevices?.enumerateDevices) return
  try {
    let devices = await navigator.mediaDevices.enumerateDevices()
    if (needsPermissionForLabels(devices)) {
      // Browsers hide microphone names until permission is granted: ask once so the list is readable.
      const s = await navigator.mediaDevices.getUserMedia({ audio: true })
      s.getTracks().forEach((t) => t.stop())
      devices = await navigator.mediaDevices.enumerateDevices()
    }
    microphones.value = listMicrophones(devices)
    const saved = readSavedMic()
    if (!microphones.value.some((m) => m.id === deviceId.value)) {
      deviceId.value = microphones.value.some((m) => m.id === saved) ? saved : ''
    }
    if (!microphones.value.length) micNote.value = 'No microphone was found. Connect one to record.'
  } catch (e) {
    micNote.value = micBlockedByPolicy(document) ? MIC_POLICY_MESSAGE : 'Microphone access is blocked. Allow it in the browser address bar to choose a microphone.'
  }
}

const onDeviceChange = () => { if (props.show) loadMicrophones() }
navigator.mediaDevices?.addEventListener?.('devicechange', onDeviceChange)
onBeforeUnmount(() => navigator.mediaDevices?.removeEventListener?.('devicechange', onDeviceChange))

watch(() => props.show, (v) => {
  if (v) {
    title.value = ''; venue.value = ''; agenda.value = ''; languageMode.value = 'multi3'; consent.value = false; captureMeeting.value = false; query.value = ''; results.value = []; chosen.value = []
    deviceId.value = readSavedMic()
    loadMicrophones()
    axios.get(route('meetings.quota')).then(({ data }) => { quota.value = data }).catch(() => {})
  }
})

watch(query, (q) => {
  clearTimeout(searchTimer)
  if (q.trim().length < 2) { results.value = []; return }
  searchTimer = setTimeout(async () => {
    const { data } = await axios.get(route('meetings.participants.search'), { params: { q } })
    results.value = data.filter((u) => !chosen.value.some((c) => c.id === u.id))
  }, 250)
})

const add = (u) => { chosen.value.push(u); results.value = results.value.filter((r) => r.id !== u.id); query.value = '' }
const remove = (id) => { chosen.value = chosen.value.filter((c) => c.id !== id) }

const submit = () => {
  if (!title.value.trim() || !consent.value) return
  saveMic(deviceId.value)
  emit('start', {
    deviceId: deviceId.value,
    captureMeeting: captureMeeting.value && canCapture,
    title: title.value.trim(),
    venue: venue.value.trim() || null,
    agenda: agenda.value.trim() || null,
    language_mode: languageMode.value,
    participant_ids: chosen.value.map((c) => c.id),
  })
}

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const label = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
</script>

<template>
  <AppModal :show="show" title="Record a meeting" subtitle="Audio is transcribed and turned into draft minutes when you stop." size="lg" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <div class="flex items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2.5">
        <span class="mt-0.5 inline-flex shrink-0 items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wider text-amber-800 ring-1 ring-inset ring-amber-300">Preview</span>
        <p class="text-xs leading-relaxed text-slate-600">
          Meetings is in pilot testing. The transcript and minutes are AI-drafted, so review them before use. Audio is deleted 90 days after you approve the minutes (30 days if never approved); the transcript and minutes are kept.
        </p>
      </div>
      <div>
        <label :class="label">Meeting title</label>
        <input v-model="title" :class="input" maxlength="200" placeholder="e.g. Faculty Assembly" autofocus />
      </div>
      <div class="grid gap-4 sm:grid-cols-2">
        <div>
          <label :class="label">Venue (optional)</label>
          <input v-model="venue" :class="input" maxlength="200" />
        </div>
        <div>
          <label :class="label">Spoken language</label>
          <select v-model="languageMode" :class="input">
            <option value="multi3">English + Filipino + Bisaya (mixed)</option>
            <option value="multi">English + Filipino (mixed)</option>
            <option value="en-US">English only</option>
            <option value="tl-PH">Filipino only</option>
          </select>
        </div>
      </div>
      <div>
        <label :class="label">Microphone</label>
        <select v-model="deviceId" :class="input" :disabled="!microphones.length">
          <option value="">System default</option>
          <option v-for="m in microphones" :key="m.id" :value="m.id">{{ m.label }}</option>
        </select>
        <p v-if="micNote" class="mt-1 text-xs text-amber-700">{{ micNote }}</p>
      </div>
      <div v-if="canCapture" class="rounded-lg border border-slate-200 bg-slate-50 p-3">
        <label class="flex items-start gap-3">
          <input v-model="captureMeeting" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          <span class="text-sm text-slate-700">
            Also capture the online meeting (Google Meet / Zoom in the browser)
            <span class="mt-0.5 block text-xs text-slate-500">You will pick the meeting tab and must tick “Also share tab audio”. Use headphones, or your microphone will re-record the other participants from your speakers.</span>
          </span>
        </label>
      </div>
      <p v-else class="text-xs text-slate-500">To record an online meeting, use Chrome or Edge on a computer, or upload the recording afterwards with “Upload a recording” on the Meetings page.</p>
      <div>
        <label :class="label">Agenda (optional)</label>
        <textarea v-model="agenda" rows="3" :class="input" maxlength="5000" />
      </div>
      <div>
        <label :class="label">Participants</label>
        <div v-if="chosen.length" class="mt-1 mb-2 flex flex-wrap gap-1.5">
          <span v-for="c in chosen" :key="c.id" class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700">
            {{ c.name }}
            <button type="button" class="hover:text-indigo-900" :aria-label="`Remove ${c.name}`" @click="remove(c.id)"><XMarkIcon class="h-3.5 w-3.5" /></button>
          </span>
        </div>
        <input v-model="query" :class="input" placeholder="Search employees to add…" />
        <ul v-if="results.length" class="mt-1 max-h-40 overflow-auto rounded-lg border border-slate-200 bg-white text-sm shadow-sm">
          <li v-for="u in results" :key="u.id">
            <button type="button" class="w-full px-3 py-2 text-left hover:bg-slate-50" @click="add(u)">{{ u.name }}</button>
          </li>
        </ul>
        <p class="mt-1 text-xs text-slate-500">Everyone listed can view this meeting's transcript and minutes.</p>
      </div>

      <label class="flex items-start gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
        <input v-model="consent" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        <span class="text-sm text-slate-700">
          <ShieldCheckIcon class="mr-1 inline h-4 w-4 text-indigo-600" />
          I confirm that all participants have been informed that this meeting is being recorded.
        </span>
      </label>

      <p v-if="quota" class="text-xs" :class="noQuota ? 'text-red-700' : 'text-slate-500'">
        <template v-if="noQuota">The monthly transcription allowance is used up. Ask an administrator for more minutes.</template>
        <template v-else>You can use up to {{ quota.allowed_minutes }} minutes for this meeting ({{ quota.remaining.user }} left for you this month, {{ quota.remaining.campus }} left for the campus).</template>
      </p>
      <p v-if="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{{ error }}</p>

      <div class="flex justify-end gap-2 pt-1">
        <button type="button" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100" @click="emit('close')">Cancel</button>
        <button type="submit" :disabled="!title.trim() || !consent || busy || noQuota" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
          {{ busy ? 'Starting…' : 'Start recording' }}
        </button>
      </div>
    </form>
  </AppModal>
</template>
