<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppModal from '@/Components/AppModal.vue'
import MeetingAudioPlayer from '@/Components/Meetings/MeetingAudioPlayer.vue'
import MeetingTranscriptPanel from '@/Components/Meetings/MeetingTranscriptPanel.vue'
import MeetingMinutesEditor from '@/Components/Meetings/MeetingMinutesEditor.vue'
import { ArrowLeftIcon, ExclamationTriangleIcon, ArrowPathIcon, TrashIcon, ArchiveBoxIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  meeting: Object,
  segments: { type: Array, default: () => [] },
  minutes: { type: Object, default: null },
  revisions: { type: Array, default: () => [] },
})

const player = ref(null)
const tab = ref(props.minutes ? 'minutes' : 'overview')
const currentMs = ref(0)
const TABS = computed(() => [{ key: 'minutes', label: 'Minutes' }, { key: 'overview', label: 'Overview' }, { key: 'transcript', label: 'Transcript' }])
const seek = (ms) => player.value?.seek(ms)

const STAGE_TEXT = { stitching: 'Assembling the recording…', transcribing: 'Transcribing the audio…', minutes: 'Drafting the minutes…' }
const showDelete = ref(false)
const canDelete = computed(() => props.meeting.can_manage && !props.meeting.archived_at && ['ready', 'failed', 'pending'].includes(props.meeting.status))
const archive = () => router.post(route('meetings.archive', props.meeting.id), {}, { onFinish: () => { showDelete.value = false } })
const restore = () => router.post(route('meetings.restore', props.meeting.id), {}, { preserveScroll: true })
const transcribe = () => router.post(route('meetings.transcribe', props.meeting.id), {}, { preserveScroll: true })
const fmtDay = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const processing = computed(() => props.meeting.status === 'processing')

const fmtFull = (d) => new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' })
const fmtDur = (ms) => {
  const m = Math.max(1, Math.round(ms / 60000))
  return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`
}

let subscribed = false
onMounted(() => {
  if (!window.Echo) return
  window.Echo.private(`meeting.${props.meeting.id}`)
    .listen('.meeting.status', () => router.reload({ preserveScroll: true }))
  subscribed = true
})
onBeforeUnmount(() => { if (subscribed) window.Echo.leave(`meeting.${props.meeting.id}`) })
</script>

<template>
  <Head :title="meeting.title" />
  <AdminLayout :title="meeting.title">
    <div class="mx-auto max-w-4xl space-y-6">
      <Link :href="route('meetings.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeftIcon class="h-4 w-4" /> All meetings</Link>

      <header>
        <div class="flex flex-wrap items-center gap-2.5">
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-[#0b1f4d] night:text-slate-900 text-slate-900 tracking-tight">{{ meeting.title }}</h1>
          <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wider text-amber-800 ring-1 ring-inset ring-amber-300" title="Meetings is in pilot testing">Preview</span>
          <span v-if="meeting.source === 'upload'" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700">Uploaded recording</span>
          <button v-if="canDelete" type="button" class="ml-auto inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:border-red-200 hover:text-red-700" @click="showDelete = true"><TrashIcon class="h-4 w-4" /> Delete</button>
        </div>
        <p class="mt-1 text-sm text-slate-500">
          {{ fmtFull(meeting.started_at) }}<template v-if="meeting.venue"> · {{ meeting.venue }}</template>
          <template v-if="meeting.duration_ms"> · {{ fmtDur(meeting.duration_ms) }}</template>
          · Organized by {{ meeting.organizer.name }}
        </p>
      </header>

      <div v-if="meeting.archived_at" class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
        <span class="inline-flex items-center gap-2"><ArchiveBoxIcon class="h-5 w-5 text-slate-400" /> This meeting is in the archive.</span>
        <button v-if="meeting.can_manage" type="button" class="font-medium text-indigo-700 hover:underline" @click="restore">Restore</button>
      </div>

      <div v-if="processing" class="flex items-center gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        <ArrowPathIcon class="h-5 w-5 animate-spin" /> {{ STAGE_TEXT[meeting.stage] || 'Processing…' }} This page updates automatically.
      </div>
      <div v-else-if="meeting.status === 'failed'" class="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0" /> {{ meeting.error_message || 'Processing failed.' }}
      </div>
      <div v-else-if="meeting.status === 'pending'" class="rounded-xl border border-sky-200 bg-sky-50 px-4 py-4 text-sm text-sky-900">
        <p class="font-semibold">Transcription needs your confirmation</p>
        <p class="mt-1">This recording is about {{ fmtDur(meeting.duration_ms || 0) }}. Transcribing it uses about {{ meeting.billable_minutes }} of the campus's monthly minutes (≈ ₱{{ meeting.estimated_cost_php }}).
          <template v-if="meeting.audio_purge_after">If you do nothing, the audio is deleted on {{ fmtDay(meeting.audio_purge_after) }}.</template></p>
        <p v-if="meeting.quota_note" class="mt-1 text-amber-800">{{ meeting.quota_note }}</p>
        <button v-if="meeting.can_confirm" type="button" class="mt-3 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="transcribe">Transcribe now</button>
      </div>
      <div v-else-if="meeting.status === 'recording'" class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">This meeting is being recorded.</div>
      <div v-if="meeting.ended_reason === 'interrupted'" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Recording ended unexpectedly; the audio that was received was processed.</div>
      <div v-if="meeting.gaps?.length" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Some audio segments ({{ meeting.gaps.length }}) were lost in transit, so parts of the meeting may be missing.</div>

      <div v-if="meeting.upload_order_warning" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">The recording dates stored inside some files suggest a different order from the one you chose. Check that the parts below are in the right order; upload again if they are not.</div>

      <div v-if="meeting.has_audio" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Recording</p>
        <MeetingAudioPlayer ref="player" :src="route('meetings.audio', meeting.id)" :duration-ms="meeting.duration_ms" :format="meeting.audio_format" @time="currentMs = $event" />
        <p v-if="meeting.audio_purge_after" class="mt-2 text-xs text-slate-500">Audio is kept until {{ new Date(meeting.audio_purge_after).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) }}; the transcript and minutes are kept.</p>
        <ol v-if="meeting.source === 'upload' && meeting.upload_files.length > 1" class="mt-3 space-y-1 text-xs text-slate-600">
          <li v-for="f in meeting.upload_files" :key="f.index">
            <button type="button" class="text-indigo-700 hover:underline" @click="seek(f.start_ms || 0)">Part {{ f.index + 1 }}</button>
            — {{ f.name }} · {{ new Date(f.recorded_at).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) }}
          </li>
        </ol>
      </div>
      <div v-else-if="meeting.status === 'ready'" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 text-sm text-slate-600 shadow-sm">The audio for this meeting has been deleted according to the retention policy.</div>

      <nav class="flex gap-1 border-b border-slate-200" aria-label="Sections">
        <button v-for="t in TABS" :key="t.key" type="button" class="-mb-px border-b-2 px-4 py-2 text-sm font-medium" :class="tab === t.key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'" @click="tab = t.key">{{ t.label }}</button>
      </nav>

      <section v-show="tab === 'minutes'">
        <MeetingMinutesEditor :meeting="meeting" :minutes="minutes" :revisions="revisions" @seek="seek" />
      </section>

      <section v-show="tab === 'overview'" class="space-y-5">
        <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
          <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Participants</p>
          <ul class="flex flex-wrap gap-1.5">
            <li v-for="p in meeting.participants" :key="p.id" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700">{{ p.name }}</li>
          </ul>
          <template v-if="meeting.agenda">
            <p class="mb-1 mt-4 text-xs font-semibold uppercase tracking-wide text-slate-500">Agenda</p>
            <p class="whitespace-pre-line text-sm text-slate-700">{{ meeting.agenda }}</p>
          </template>
        </div>
      </section>

      <section v-show="tab === 'transcript'">
        <MeetingTranscriptPanel :meeting="meeting" :segments="segments" :current-ms="currentMs" @seek="seek" />
      </section>
    </div>
    <AppModal :show="showDelete" title="Delete this meeting?" size="sm" @close="showDelete = false">
      <p class="text-sm text-slate-600">The meeting moves to the archive. It is not erased — the transcript and minutes are kept, and you or an Administrator can restore it from the Archived list. The audio is still deleted on its usual retention date.</p>
      <div class="mt-5 flex justify-end gap-2">
        <button type="button" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100" @click="showDelete = false">Cancel</button>
        <button type="button" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700" @click="archive">Delete</button>
      </div>
    </AppModal>
  </AdminLayout>
</template>
