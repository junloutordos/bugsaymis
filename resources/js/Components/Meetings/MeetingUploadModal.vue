<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import { ArrowUpIcon, ArrowDownIcon, XMarkIcon, ShieldCheckIcon, DocumentArrowUpIcon } from '@heroicons/vue/24/outline'
import { buildEntries, sortEntries, moveEntry, toManifest, toLocalInput, fromLocalInput } from '@/Composables/meetings/uploadOrder'
import { planParts, uploadParts } from '@/Composables/meetings/uploadParts'

const props = defineProps({ show: Boolean })
const emit = defineEmits(['close'])

const MAX_FILES = 20
const MAX_TOTAL = 524_288_000
const EXT = /\.(mp3|wav|m4a|aac|mp4|mov|webm|ogg|flac|mkv)$/i

const title = ref('')
const venue = ref('')
const agenda = ref('')
const languageMode = ref('multi3')
const consent = ref(false)
const entries = ref([])
const quota = ref(null)
const noQuota = computed(() => quota.value && quota.value.allowed_minutes <= 0)
const fileError = ref('')
const query = ref('')
const results = ref([])
const chosen = ref([])
const busy = ref(false)
const progress = ref({ done: 0, total: 0 })
const error = ref('')
let searchTimer = null

const totalBytes = computed(() => entries.value.reduce((n, e) => n + e.size, 0))
const pct = computed(() => (progress.value.total ? Math.round((progress.value.done / progress.value.total) * 100) : 0))
const fmtSize = (b) => (b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`)
const SOURCE_TEXT = { filename: 'from the file name', modified: 'from the file date', edited: 'edited by you' }

watch(() => props.show, (v) => {
  if (!v) return
  title.value = ''; venue.value = ''; agenda.value = ''; languageMode.value = 'multi3'; consent.value = false
  entries.value = []; fileError.value = ''; query.value = ''; results.value = []; chosen.value = []
  error.value = ''; busy.value = false; progress.value = { done: 0, total: 0 }
  axios.get(route('meetings.quota')).then(({ data }) => { quota.value = data }).catch(() => {})
})

function onPick(ev) {
  fileError.value = ''
  const picked = Array.from(ev.target.files || [])
  ev.target.value = ''
  const bad = picked.filter((f) => !EXT.test(f.name))
  const empty = picked.filter((f) => EXT.test(f.name) && f.size === 0)
  const ok = picked.filter((f) => EXT.test(f.name) && f.size > 0)
  if (bad.length) fileError.value = `Unsupported file type: ${bad.map((f) => f.name).join(', ')}.`
  else if (empty.length) fileError.value = `Empty file: ${empty.map((f) => f.name).join(', ')}.`

  // keep timestamps the user already corrected for files that were picked earlier
  const prev = new Map(entries.value.map((e) => [e.file, e]))
  const merged = buildEntries([...entries.value.map((e) => e.file), ...ok]).map((e) => (prev.has(e.file) ? { ...e, at: prev.get(e.file).at, source: prev.get(e.file).source } : e))
  entries.value = sortEntries(merged)
  if (entries.value.length > MAX_FILES) {
    fileError.value = `You can upload up to ${MAX_FILES} files at once.`
    entries.value = entries.value.slice(0, MAX_FILES)
  }
  if (totalBytes.value > MAX_TOTAL) fileError.value = 'The files are larger than 500 MB in total. Upload them as separate meetings or compress them first.'
}
const move = (i, d) => { entries.value = moveEntry(entries.value, i, i + d) }
const removeAt = (i) => { entries.value = entries.value.filter((_, k) => k !== i) }
const setAt = (e, v) => { if (v) { e.at = fromLocalInput(v); e.source = 'edited' } }
const sortByTime = () => { entries.value = sortEntries(entries.value) }

// participant search: same endpoint and behaviour as MeetingStartModal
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

const canSubmit = computed(() => title.value.trim() && consent.value && entries.value.length && totalBytes.value <= MAX_TOTAL && !busy.value)

const blobToDataUri = (blob) => new Promise((resolve, reject) => {
  const r = new FileReader()
  r.onload = () => resolve(r.result)
  r.onerror = () => reject(r.error)
  r.readAsDataURL(blob)
})

const guard = (e) => { e.preventDefault(); e.returnValue = '' }
watch(busy, (b) => {
  if (b) window.addEventListener('beforeunload', guard)
  else window.removeEventListener('beforeunload', guard)
})
onBeforeUnmount(() => window.removeEventListener('beforeunload', guard))

async function submit() {
  if (!canSubmit.value) return
  busy.value = true
  error.value = ''
  let id
  try {
    const { data } = await axios.post(route('meetings.uploads.store'), {
      title: title.value.trim(),
      venue: venue.value.trim() || null,
      agenda: agenda.value.trim() || null,
      language_mode: languageMode.value,
      participant_ids: chosen.value.map((c) => c.id),
      consent: true,
      files: toManifest(entries.value),
    })
    id = data.id
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not start the upload.'
    busy.value = false
    return
  }

  const files = entries.value.map((e) => e.file)
  const parts = planParts(files.map((f) => f.size))
  progress.value = { done: 0, total: parts.length }
  try {
    await uploadParts({
      parts,
      onProgress: (p) => { progress.value = p },
      send: async (part) => {
        const audio_base64 = await blobToDataUri(files[part.fileIndex].slice(part.start, part.end))
        await axios.post(route('meetings.upload-parts.store', id), { file_index: part.fileIndex, seq: part.seq, audio_base64 })
      },
    })
    await axios.post(route('meetings.finish', id), { expected_chunks: parts.length })
  } catch (e) {
    error.value = e.response?.data?.message || 'The upload was interrupted. Please try again.'
    // Close the half-sent upload now (the server fails it as incomplete) so "Upload & process" works again at once.
    axios.post(route('meetings.finish', id), { expected_chunks: parts.length }).catch(() => {})
    busy.value = false
    return
  }
  busy.value = false
  emit('close')
  router.visit(route('meetings.show', id))
}

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const label = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
</script>

<template>
  <AppModal :show="show" title="Upload a recording" subtitle="Get a transcript and draft minutes from audio you already have." size="lg" @close="!busy && emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <div>
        <label :class="label">Meeting title</label>
        <input v-model="title" :class="input" maxlength="200" placeholder="e.g. Faculty Assembly" :disabled="busy" />
      </div>

      <div>
        <label :class="label">Recording files</label>
        <label class="mt-1 flex cursor-pointer flex-col items-center gap-1 rounded-lg border border-dashed border-slate-300 bg-slate-50 px-4 py-5 text-center hover:bg-slate-100" :class="busy && 'pointer-events-none opacity-60'">
          <DocumentArrowUpIcon class="h-7 w-7 text-slate-400" />
          <span class="text-sm font-medium text-slate-700">Choose audio or video files</span>
          <span class="text-xs text-slate-500">MP3, WAV, M4A, AAC, MP4, MOV, WebM, OGG, FLAC, MKV · up to {{ MAX_FILES }} files, 500 MB in total</span>
          <span class="text-xs text-slate-500">Recorded in several parts? Select them all — they are joined in the order of the recording time.</span>
          <input type="file" multiple class="hidden" accept=".mp3,.wav,.m4a,.aac,.mp4,.mov,.webm,.ogg,.flac,.mkv,audio/*,video/mp4" :disabled="busy" @change="onPick" />
        </label>
        <p v-if="fileError" class="mt-1 text-xs text-red-700">{{ fileError }}</p>

        <ol v-if="entries.length" class="mt-2 divide-y divide-slate-100 overflow-hidden rounded-lg border border-slate-200 bg-white">
          <li v-for="(e, i) in entries" :key="e.id" class="flex flex-wrap items-center gap-2 px-3 py-2">
            <span class="w-5 text-xs font-semibold text-slate-400">{{ i + 1 }}</span>
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-slate-800">{{ e.name }}</p>
              <p class="text-xs text-slate-500">{{ fmtSize(e.size) }} · recorded {{ SOURCE_TEXT[e.source] }}</p>
            </div>
            <input type="datetime-local" :value="toLocalInput(e.at)" :disabled="busy" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500" :aria-label="`Recording time of ${e.name}`" @change="setAt(e, $event.target.value)" />
            <div class="flex items-center">
              <button type="button" class="rounded p-1 text-slate-400 hover:text-slate-700 disabled:opacity-30" :disabled="busy || i === 0" aria-label="Move up" @click="move(i, -1)"><ArrowUpIcon class="h-4 w-4" /></button>
              <button type="button" class="rounded p-1 text-slate-400 hover:text-slate-700 disabled:opacity-30" :disabled="busy || i === entries.length - 1" aria-label="Move down" @click="move(i, 1)"><ArrowDownIcon class="h-4 w-4" /></button>
              <button type="button" class="rounded p-1 text-slate-400 hover:text-red-600" :disabled="busy" :aria-label="`Remove ${e.name}`" @click="removeAt(i)"><XMarkIcon class="h-4 w-4" /></button>
            </div>
          </li>
        </ol>
        <button v-if="entries.length > 1" type="button" class="mt-1 text-xs font-medium text-indigo-700 hover:underline" :disabled="busy" @click="sortByTime">Sort by recording time</button>
      </div>

      <div class="grid gap-4 sm:grid-cols-2">
        <div>
          <label :class="label">Venue (optional)</label>
          <input v-model="venue" :class="input" maxlength="200" :disabled="busy" />
        </div>
        <div>
          <label :class="label">Spoken language</label>
          <select v-model="languageMode" :class="input" :disabled="busy">
            <option value="multi3">English + Filipino + Bisaya (mixed)</option>
            <option value="multi">English + Filipino (mixed)</option>
            <option value="en-US">English only</option>
            <option value="tl-PH">Filipino only</option>
          </select>
        </div>
      </div>
      <div>
        <label :class="label">Agenda (optional)</label>
        <textarea v-model="agenda" rows="2" :class="input" maxlength="5000" :disabled="busy" />
      </div>
      <div>
        <label :class="label">Participants</label>
        <div v-if="chosen.length" class="mt-1 mb-2 flex flex-wrap gap-1.5">
          <span v-for="c in chosen" :key="c.id" class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700">
            {{ c.name }}
            <button type="button" class="hover:text-indigo-900" :aria-label="`Remove ${c.name}`" @click="remove(c.id)"><XMarkIcon class="h-3.5 w-3.5" /></button>
          </span>
        </div>
        <input v-model="query" :class="input" placeholder="Search employees to add…" :disabled="busy" />
        <ul v-if="results.length" class="mt-1 max-h-40 overflow-auto rounded-lg border border-slate-200 bg-white text-sm shadow-sm">
          <li v-for="u in results" :key="u.id">
            <button type="button" class="w-full px-3 py-2 text-left hover:bg-slate-50" @click="add(u)">{{ u.name }}</button>
          </li>
        </ul>
        <p class="mt-1 text-xs text-slate-500">Everyone listed can view this meeting's transcript and minutes.</p>
      </div>

      <label class="flex items-start gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
        <input v-model="consent" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :disabled="busy" />
        <span class="text-sm text-slate-700">
          <ShieldCheckIcon class="mr-1 inline h-4 w-4 text-indigo-600" />
          I confirm that all participants were informed that this meeting was recorded, and I am allowed to upload it.
        </span>
      </label>

      <div v-if="busy" class="space-y-1">
        <div class="h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-indigo-600 transition-all" :style="{ width: pct + '%' }" /></div>
        <p class="text-xs text-slate-600">Uploading… {{ pct }}% — keep this tab open.</p>
      </div>
      <p v-if="quota" class="text-xs" :class="noQuota ? 'text-red-700' : 'text-slate-500'">
        <template v-if="noQuota">The monthly transcription allowance is used up. Ask an administrator for more minutes.</template>
        <template v-else>You can use up to {{ quota.allowed_minutes }} minutes for this meeting ({{ quota.remaining.user }} left for you this month, {{ quota.remaining.campus }} left for the campus).</template>
      </p>
      <p v-if="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{{ error }}</p>

      <div class="flex justify-end gap-2 pt-1">
        <button type="button" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 disabled:opacity-50" :disabled="busy" @click="emit('close')">Cancel</button>
        <button type="submit" :disabled="!canSubmit || noQuota" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
          {{ busy ? 'Uploading…' : 'Upload & process' }}
        </button>
      </div>
    </form>
  </AppModal>
</template>
