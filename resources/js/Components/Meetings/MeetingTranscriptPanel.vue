<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { router } from '@inertiajs/vue3'
import { PencilSquareIcon, MagnifyingGlassIcon, SparklesIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  meeting: { type: Object, required: true },
  segments: { type: Array, default: () => [] },
  currentMs: { type: Number, default: 0 },
})
const emit = defineEmits(['seek'])

const query = ref('')
const editing = ref(null) // spk label being renamed
const draft = ref('')
const listEl = ref(null)

const COLORS = ['text-indigo-700', 'text-emerald-700', 'text-amber-700', 'text-sky-700', 'text-rose-700', 'text-slate-700']
const colorFor = (label) => COLORS[(parseInt(String(label).replace(/\D/g, ''), 10) || 0) % COLORS.length]

const speakers = computed(() => {
  const seen = new Map()
  props.segments.forEach((s) => { if (!seen.has(s.speaker_label)) seen.set(s.speaker_label, s.speaker) })
  return [...seen].map(([label, name]) => ({ label, name }))
})

const visible = computed(() => {
  const q = query.value.trim().toLowerCase()
  return q ? props.segments.filter((s) => s.text.toLowerCase().includes(q) || s.speaker.toLowerCase().includes(q)) : props.segments
})

const activeId = computed(() => {
  const s = props.segments.find((x) => props.currentMs >= x.start_ms && props.currentMs <= x.end_ms + 300)
  return s?.id ?? null
})

const stamp = (ms) => {
  const s = Math.floor(ms / 1000)
  const h = Math.floor(s / 3600)
  const m = String(Math.floor((s % 3600) / 60)).padStart(h ? 2 : 1, '0')
  return `${h ? h + ':' : ''}${m}:${String(s % 60).padStart(2, '0')}`
}

watch(activeId, async (id) => {
  if (!id || query.value) return
  await nextTick()
  listEl.value?.querySelector(`[data-seg="${id}"]`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
})

function startRename(sp) { editing.value = sp.label; draft.value = props.meeting.speaker_names?.[sp.label] || '' }
function saveRename() {
  router.patch(route('meetings.speakers.update', props.meeting.id), { label: editing.value, name: draft.value }, {
    preserveScroll: true, onFinish: () => { editing.value = null },
  })
}
const suggestions = computed(() => (props.meeting.speaker_suggestions || []).filter((x) => !props.meeting.speaker_names?.[x.label]))
function accept(x) {
  router.patch(route('meetings.speakers.update', props.meeting.id), { label: x.label, name: x.name }, { preserveScroll: true })
}
const LOW_CONFIDENCE = 0.6
const retry = () => router.post(route('meetings.retry', props.meeting.id), {}, { preserveScroll: true })
</script>

<template>
  <div class="space-y-4">
    <div v-if="!segments.length" class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
      <template v-if="meeting.status === 'ready'">
        <p class="text-sm font-medium text-slate-700">No speech was detected in this recording.</p>
        <p class="mt-1 text-sm text-slate-500">Check that the microphone was close enough and not muted.</p>
      </template>
      <p v-else-if="meeting.status === 'failed'" class="text-sm text-slate-600">
        There is no transcript.
        <button v-if="meeting.can_manage" class="font-medium text-indigo-700 hover:underline" @click="retry">Retry processing</button>
      </p>
      <p v-else-if="meeting.status === 'pending'" class="text-sm text-slate-500">The transcript will appear after you confirm transcription.</p>
      <p v-else class="text-sm text-slate-500">The transcript will appear here when processing finishes.</p>
    </div>

    <template v-else>
      <div class="flex flex-wrap items-center gap-2">
        <div class="relative min-w-[200px] flex-1">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="query" placeholder="Search the transcript…" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2 text-xs">
        <span class="font-semibold uppercase tracking-wide text-slate-500">Speakers</span>
        <template v-for="sp in speakers" :key="sp.label">
          <form v-if="editing === sp.label" class="flex items-center gap-1" @submit.prevent="saveRename">
            <input v-model="draft" maxlength="100" autofocus placeholder="Name" class="w-36 rounded-md border border-slate-300 px-2 py-1 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <button class="rounded-md bg-indigo-600 px-2 py-1 font-medium text-white">Save</button>
            <button type="button" class="px-1 text-slate-500" @click="editing = null">Cancel</button>
          </form>
          <button v-else type="button" :disabled="!meeting.can_manage" class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 font-medium" :class="[colorFor(sp.label), meeting.can_manage ? 'hover:bg-slate-200' : '']" @click="meeting.can_manage && startRename(sp)">
            {{ sp.name }} <PencilSquareIcon v-if="meeting.can_manage" class="h-3 w-3 opacity-60" />
          </button>
        </template>
      </div>

      <div v-if="meeting.can_manage && suggestions.length" class="space-y-1 rounded-xl border border-indigo-100 bg-indigo-50/60 px-3 py-2 text-xs text-slate-700">
        <p class="flex items-center gap-1 font-semibold text-indigo-800"><SparklesIcon class="h-3.5 w-3.5" /> Suggested speaker names <span class="font-normal text-slate-500">— from what was said in the meeting; check before accepting</span></p>
        <p v-for="x in suggestions" :key="x.label" class="flex flex-wrap items-center gap-x-2">
          <span class="font-medium">{{ speakers.find((sp) => sp.label === x.label)?.name || x.label }}</span> may be <span class="font-semibold">{{ x.name }}</span>
          <span class="text-slate-500">“{{ x.evidence }}”</span>
          <button type="button" class="font-medium text-indigo-700 hover:underline" @click="accept(x)">Accept</button>
        </p>
      </div>

      <ol ref="listEl" class="max-h-[60vh] space-y-1 overflow-auto rounded-2xl border border-slate-200 bg-white p-2">
        <li v-for="s in visible" :key="s.id" :data-seg="s.id">
          <button type="button" class="flex w-full gap-3 rounded-lg px-3 py-2 text-left hover:bg-slate-50" :class="s.id === activeId ? 'bg-indigo-50' : ''" :disabled="!meeting.has_audio" @click="emit('seek', s.start_ms)">
            <span class="w-12 shrink-0 pt-0.5 font-mono text-xs tabular-nums text-slate-400">{{ stamp(s.start_ms) }}</span>
            <span class="min-w-0">
              <span class="block text-xs font-semibold" :class="colorFor(s.speaker_label)">{{ s.speaker }}</span>
              <span class="block text-sm leading-relaxed text-slate-800" :class="s.confidence != null && s.confidence < LOW_CONFIDENCE ? 'underline decoration-amber-400 decoration-dotted underline-offset-4' : ''" :title="s.original_text ? 'Corrected from: ' + s.original_text : (s.confidence != null && s.confidence < LOW_CONFIDENCE ? 'Low confidence — check the audio' : undefined)">{{ s.text }}<span v-if="s.original_text" class="ml-1 text-[10px] font-medium uppercase tracking-wide text-indigo-500">edited</span></span>
            </span>
          </button>
        </li>
        <li v-if="!visible.length" class="px-3 py-6 text-center text-sm text-slate-500">No matches.</li>
      </ol>
    </template>
  </div>
</template>
