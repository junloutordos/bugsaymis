<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'
import { ExclamationTriangleIcon, CheckBadgeIcon, PlusIcon, TrashIcon, SparklesIcon, ArrowUturnLeftIcon, PlayIcon, PrinterIcon, DocumentArrowDownIcon } from '@heroicons/vue/24/outline'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({
  meeting: { type: Object, required: true },
  minutes: { type: Object, default: null },
  revisions: { type: Array, default: () => [] },
})
const emit = defineEmits(['seek'])

const includeTranscript = ref(false)
const exportQuery = computed(() => (includeTranscript.value ? '?transcript=1' : ''))
const approved = computed(() => props.minutes?.status === 'approved')
const canEdit = computed(() => props.meeting.can_manage && !approved.value)

const form = ref(null)
const dirty = ref(false)
const saving = ref(false)
const error = ref('')

function load() {
  if (!props.minutes) { form.value = null; return }
  const c = props.minutes.content
  form.value = {
    summary: c.summary || '',
    opening: c.opening || '',
    adjournment: c.adjournment || '',
    announcements: (c.announcements || []).join('\n'),
    review_flags: c.review_flags || [],
    agenda_items: (c.agenda_items || []).map((a) => ({
      title: a.title || '', discussion: a.discussion || '', decision: a.decision || '',
      key_points: (a.key_points || []).join('\n'), concerns: (a.concerns || []).join('\n'),
      start_ms: a.start_ms ?? null, end_ms: a.end_ms ?? null,
    })),
    decisions: (c.decisions || []).map((d) => ({ ...d })),
    next_meeting: c.next_meeting || '',
    action_items: props.minutes.action_items.map((a) => ({ id: a.id, task: a.task, owner_id: a.owner_id, owner_name: a.owner_name, due_date: a.due_date, source_ms: a.source_ms, done: a.done })),
  }
}
// Reload the form whenever the server sends new minutes, then clear the dirty flag AFTER the deep
// watcher below has seen the reload (flush: 'post'), so a fresh load never looks like an edit.
// Never replace the form while there are unsaved edits (an Echo/Done-toggle reload would silently discard them).
watch(() => props.minutes, () => { if (dirty.value) return; load(); queueMicrotask(() => { dirty.value = false }) }, { immediate: true })
watch(form, () => { dirty.value = true }, { deep: true, flush: 'post' })
dirty.value = false

const lines = (t) => (t || '').split('\n').map((x) => x.trim()).filter(Boolean)
const ownerValue = (a) => (a.owner_id ? `u:${a.owner_id}` : a.owner_name ? `n:${a.owner_name}` : '')
function setOwner(a, v) {
  if (v.startsWith('u:')) { a.owner_id = Number(v.slice(2)); a.owner_name = null }
  else { a.owner_id = null; a.owner_name = v.startsWith('n:') ? v.slice(2) : null }
}
const ownerOptions = computed(() => {
  const opts = props.meeting.participants.map((p) => ({ v: `u:${p.id}`, t: p.name }))
  ;(form.value?.action_items || []).forEach((a) => { if (a.owner_name && !a.owner_id) opts.push({ v: `n:${a.owner_name}`, t: `${a.owner_name} (not listed)` }) })
  return opts
})

// Returns true only when the server accepted the edits.
async function save() {
  saving.value = true; error.value = ''
  try {
    await axios.patch(route('meetings.minutes.update', props.meeting.id), {
      summary: form.value.summary,
      opening: form.value.opening || null,
      adjournment: form.value.adjournment || null,
      announcements: lines(form.value.announcements),
      review_flags: form.value.review_flags,
      agenda_items: form.value.agenda_items.map((a) => ({ ...a, decision: a.decision || null, key_points: lines(a.key_points), concerns: lines(a.concerns) })),
      decisions: form.value.decisions,
      next_meeting: form.value.next_meeting || null,
      action_items: form.value.action_items
        .filter((a) => (a.task || '').trim() !== '')
        .map((a) => ({ task: a.task.trim(), owner_id: a.owner_id, owner_name: a.owner_name, due_date: a.due_date || null, source_ms: a.source_ms })),
    })
    dirty.value = false // accepted: let the reloaded minutes replace the form
    router.reload({ only: ['minutes', 'revisions'], preserveScroll: true })
    return true
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not save. Check the highlighted fields and try again.'
    return false
  } finally { saving.value = false }
}

const post = (name) => axios.post(route(name, props.meeting.id)).then(() => router.reload({ preserveScroll: true })).catch((e) => { error.value = e.response?.data?.message || 'Request failed.' })
const level = ref('detailed')
const regenerate = async () => {
  if (!(await confirmAction({ title: 'Regenerate minutes?', text: 'Your edits to this draft will be replaced.', confirmText: 'Regenerate', icon: 'warning' }))) return
  axios.post(route('meetings.minutes.regenerate', props.meeting.id), { level: level.value })
    .then(() => router.reload({ preserveScroll: true }))
    .catch((e) => { error.value = e.response?.data?.message || 'Request failed.' })
}
const redrafting = ref(null)
async function redraft(i) {
  if (dirty.value && !(await save())) return
  if (!(await confirmAction({ title: 'Redraft this section?', text: 'Your edits to this section will be replaced by a new draft from its part of the transcript.', confirmText: 'Redraft', icon: 'warning' }))) return
  redrafting.value = i; error.value = ''
  try {
    await axios.post(route('meetings.minutes.items.regenerate', [props.meeting.id, i]), { level: level.value })
    dirty.value = false
    router.reload({ only: ['minutes', 'revisions'], preserveScroll: true })
  } catch (e) { error.value = e.response?.data?.message || 'Could not redraft this section.' }
  finally { redrafting.value = null }
}
const approve = async () => { if (dirty.value && !(await save())) return; if (await confirmAction({ title: 'Approve these minutes?', text: 'They will be locked. You can start a new revision later.', confirmText: 'Approve' })) post('meetings.minutes.approve') }
const revise = () => post('meetings.minutes.revise')
// Update the checkbox from the response — reloading the minutes prop would overwrite unsaved edits.
const toggle = (a) => axios.patch(route('meetings.action-items.toggle', [props.meeting.id, a.id])).then(({ data }) => { a.done = data.done })

const stamp = (ms) => { const s = Math.floor(ms / 1000); return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` }
const dt = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

const field = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full disabled:bg-slate-50 disabled:text-slate-700'
const h = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
</script>

<template>
  <div class="space-y-5">
    <div v-if="!minutes" class="rounded-xl border border-dashed border-slate-300 bg-white p-10 text-center">
      <template v-if="meeting.status === 'processing'"><p class="text-sm text-slate-500">The minutes are being drafted…</p></template>
      <template v-else-if="meeting.status === 'ready'">
        <p class="text-sm font-medium text-slate-700">{{ meeting.error_message || 'No minutes yet.' }}</p>
        <button v-if="meeting.can_manage" class="mt-3 inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="post('meetings.minutes.regenerate')"><SparklesIcon class="h-4 w-4" /> Draft minutes from transcript</button>
      </template>
      <p v-else class="text-sm text-slate-500">Minutes will appear once processing finishes.</p>
    </div>

    <template v-else-if="form">
      <div class="flex flex-wrap items-center justify-end gap-3">
        <label class="flex items-center gap-1.5 text-xs text-slate-600"><input v-model="includeTranscript" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Include transcript</label>
        <a :href="route('meetings.export.pdf', meeting.id) + exportQuery" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"><PrinterIcon class="h-4 w-4" /> Print / PDF</a>
        <a :href="route('meetings.export.docx', meeting.id) + exportQuery" download class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"><DocumentArrowDownIcon class="h-4 w-4" /> Word</a>
      </div>
      <div class="flex flex-wrap items-center gap-3 rounded-xl px-4 py-3 text-sm" :class="approved ? 'border border-emerald-200 bg-emerald-50 text-emerald-900' : 'border border-amber-200 bg-amber-50 text-amber-900'">
        <CheckBadgeIcon v-if="approved" class="h-5 w-5" />
        <span v-if="approved">Approved{{ minutes.approved_by_name ? ' by ' + minutes.approved_by_name : '' }} on {{ dt(minutes.approved_at) }} · Revision {{ minutes.revision }}</span>
        <span v-else>
          Draft{{ minutes.generated_by === 'ai' ? ' — drafted by AI from the transcript. Review every section before approving.' : ' — edited.' }}
          <span v-if="revisions.length > 1">(Revision {{ minutes.revision }})</span>
        </span>
        <span class="flex-1"></span>
        <template v-if="meeting.can_manage">
          <select v-if="!approved" v-model="level" class="rounded-lg border border-amber-300 bg-white px-2 py-1.5 text-xs" aria-label="Level of detail">
            <option value="standard">Standard</option><option value="detailed">Detailed</option><option value="verbatim">Verbatim-style</option>
          </select>
          <button v-if="!approved" class="inline-flex items-center gap-1 rounded-lg border border-amber-300 bg-white px-3 py-1.5 font-medium hover:bg-amber-100" @click="regenerate"><SparklesIcon class="h-4 w-4" /> Regenerate</button>
          <button v-if="!approved" class="rounded-lg bg-indigo-600 px-3 py-1.5 font-medium text-white hover:bg-indigo-700" @click="approve">Approve</button>
          <button v-else class="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-white px-3 py-1.5 font-medium hover:bg-emerald-100" @click="revise"><ArrowUturnLeftIcon class="h-4 w-4" /> New revision</button>
        </template>
      </div>
      <p v-if="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{{ error }}</p>

      <div v-if="form.review_flags.length" class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
        <p class="flex items-center gap-1.5 font-medium"><ExclamationTriangleIcon class="h-4 w-4" /> Check before approving</p>
        <ul class="mt-1 list-disc space-y-0.5 pl-5 text-xs"><li v-for="(f, i) in form.review_flags" :key="i">{{ f }}</li></ul>
      </div>

      <section class="space-y-2">
        <p :class="h">Summary</p>
        <textarea v-model="form.summary" rows="4" :disabled="!canEdit" :class="field" />
      </section>

      <section v-if="form.opening || canEdit" class="space-y-2">
        <p :class="h">Call to order</p>
        <textarea v-model="form.opening" rows="3" :disabled="!canEdit" placeholder="Who presided, quorum, opening matters" :class="field" />
      </section>

      <section class="space-y-3">
        <div class="flex items-center justify-between"><p :class="h">Agenda &amp; discussion</p>
          <button v-if="canEdit" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-700" @click="form.agenda_items.push({ title: '', discussion: '', decision: '', key_points: '', concerns: '', start_ms: null, end_ms: null })"><PlusIcon class="h-3.5 w-3.5" /> Add item</button></div>
        <div v-for="(a, i) in form.agenda_items" :key="i" class="space-y-2 rounded-xl ring-1 ring-slate-200/70 bg-white p-3 shadow-sm">
          <div class="flex gap-2"><input v-model="a.title" :disabled="!canEdit" placeholder="Topic" :class="field" />
            <button v-if="canEdit" class="text-slate-400 hover:text-red-600" aria-label="Remove item" @click="form.agenda_items.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button></div>
          <textarea v-model="a.discussion" rows="7" :disabled="!canEdit" placeholder="Discussion" :class="field" />
          <div class="grid gap-2 sm:grid-cols-2">
            <div><p :class="h">Key points <span class="font-normal normal-case">(one per line)</span></p><textarea v-model="a.key_points" rows="4" :disabled="!canEdit" :class="field" /></div>
            <div><p :class="h">Concerns &amp; clarifications <span class="font-normal normal-case">(one per line)</span></p><textarea v-model="a.concerns" rows="4" :disabled="!canEdit" :class="field" /></div>
          </div>
          <div><p :class="h">Resolution</p><input v-model="a.decision" :disabled="!canEdit" :class="field" /></div>
          <div class="flex items-center gap-3 text-xs">
            <button v-if="a.start_ms != null && meeting.has_audio" type="button" class="inline-flex items-center gap-0.5 text-indigo-700 hover:underline" @click="emit('seek', a.start_ms)"><PlayIcon class="h-3.5 w-3.5" />{{ stamp(a.start_ms) }}</button>
            <button v-if="canEdit && a.start_ms != null" type="button" :disabled="redrafting !== null" class="inline-flex items-center gap-1 font-medium text-indigo-700 hover:underline disabled:opacity-50" @click="redraft(i)"><SparklesIcon class="h-3.5 w-3.5" /> {{ redrafting === i ? 'Redrafting…' : 'Redraft this section' }}</button>
          </div>
        </div>
        <p v-if="!form.agenda_items.length" class="text-sm text-slate-500">None recorded.</p>
      </section>

      <section class="space-y-2">
        <div class="flex items-center justify-between"><p :class="h">Decisions</p>
          <button v-if="canEdit" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-700" @click="form.decisions.push({ text: '', source_ms: null })"><PlusIcon class="h-3.5 w-3.5" /> Add decision</button></div>
        <div v-for="(d, i) in form.decisions" :key="i" class="flex items-start gap-2">
          <input v-model="d.text" :disabled="!canEdit" :class="field" />
          <button v-if="d.source_ms != null && meeting.has_audio" type="button" class="mt-2 inline-flex shrink-0 items-center gap-0.5 text-xs text-indigo-700 hover:underline" :title="'Play from ' + stamp(d.source_ms)" @click="emit('seek', d.source_ms)"><PlayIcon class="h-3.5 w-3.5" />{{ stamp(d.source_ms) }}</button>
          <button v-if="canEdit" class="mt-2 text-slate-400 hover:text-red-600" aria-label="Remove decision" @click="form.decisions.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
        </div>
        <p v-if="!form.decisions.length" class="text-sm text-slate-500">None recorded.</p>
      </section>

      <section class="space-y-2">
        <div class="flex items-center justify-between"><p :class="h">Action items</p>
          <button v-if="canEdit" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-700" @click="form.action_items.push({ task: '', owner_id: null, owner_name: null, due_date: null, source_ms: null, done: false })"><PlusIcon class="h-3.5 w-3.5" /> Add action</button></div>
        <div v-for="(a, i) in form.action_items" :key="a.id || 'n' + i" class="grid items-start gap-2 rounded-xl ring-1 ring-slate-200/70 bg-white p-3 sm:grid-cols-[1fr_180px_150px_auto] shadow-sm">
          <input v-model="a.task" :disabled="!canEdit" placeholder="Task" :class="field" />
          <select :value="ownerValue(a)" :disabled="!canEdit" :class="field" @change="setOwner(a, $event.target.value)">
            <option value="">Unassigned</option>
            <option v-for="o in ownerOptions" :key="o.v" :value="o.v">{{ o.t }}</option>
          </select>
          <input v-model="a.due_date" type="date" :disabled="!canEdit" :class="field" />
          <div class="flex items-center gap-2 pt-2">
            <label v-if="a.id && (meeting.can_manage || a.owner_id === $page.props.auth?.user?.id)" class="flex items-center gap-1 text-xs text-slate-600"><input type="checkbox" :checked="a.done" class="h-4 w-4 rounded border-slate-300 text-indigo-600" @change="toggle(a)" /> Done</label>
            <button v-if="canEdit" class="text-slate-400 hover:text-red-600" aria-label="Remove action" @click="form.action_items.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
          </div>
        </div>
        <p v-if="!form.action_items.length" class="text-sm text-slate-500">None recorded.</p>
      </section>

      <section v-if="form.announcements || canEdit" class="space-y-2">
        <p :class="h">Other matters &amp; announcements <span class="font-normal normal-case">(one per line)</span></p>
        <textarea v-model="form.announcements" rows="3" :disabled="!canEdit" :class="field" />
      </section>

      <section v-if="form.adjournment || canEdit" class="space-y-2">
        <p :class="h">Adjournment</p>
        <input v-model="form.adjournment" :disabled="!canEdit" placeholder="Closing remarks and time of adjournment" :class="field" />
      </section>

      <section class="space-y-2">
        <p :class="h">Next meeting</p>
        <input v-model="form.next_meeting" :disabled="!canEdit" placeholder="Date, time and venue if announced" :class="field" />
      </section>

      <div v-if="canEdit" class="sticky bottom-3 flex justify-end">
        <button :disabled="!dirty || saving" class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-medium text-white shadow-lg hover:bg-indigo-700 disabled:opacity-50" @click="save">{{ saving ? 'Saving…' : dirty ? 'Save changes' : 'Saved' }}</button>
      </div>
    </template>
  </div>
</template>
