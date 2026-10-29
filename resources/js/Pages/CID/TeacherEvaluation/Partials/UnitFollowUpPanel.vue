<script setup>
import { ref, onMounted } from 'vue'
import axios from 'axios'
import { XMarkIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({ periodId: Number, teacherId: Number, name: String })
const emit = defineEmits(['close', 'changed'])

const data = ref(null)
const error = ref('')
const busy = ref('')
const draft = ref({ focus: '', action: '', timeline: '', due_date: '' })
const returnNote = ref('')
const PLAN = { draft: 'Draft', awaiting_teacher: 'Awaiting teacher', awaiting_auh: 'Awaiting your confirmation', awaiting_chief: 'Awaiting CID Chief', approved: 'Approved', completed: 'Completed' }
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

const u = (name, extra = []) => route(`unit-evaluations.${name}`, [props.periodId, props.teacherId, ...extra])

async function load() {
  try {
    const res = await axios.get(u('followup'))
    data.value = res.data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not load this follow-up.'
  }
}
onMounted(load)

async function call(label, fn) {
  busy.value = label
  error.value = ''
  try { await fn(); await load(); emit('changed') }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
  finally { busy.value = '' }
}

const addAction = () => call('add', async () => { await axios.post(u('plan.actions.store'), draft.value); draft.value = { focus: '', action: '', timeline: '', due_date: '' } })
const suggest = (s) => { draft.value.focus = s.title }
const remove = async (a) => (await confirmDelete('This follow-up action will be removed from the plan.', { title: 'Remove action?', confirmText: 'Remove' })) && call('remove', () => axios.delete(u('plan.actions.destroy', [a.id])))
const send = () => call('send', () => axios.post(u('plan.send')))
const confirm = () => call('confirm', () => axios.post(u('plan.confirm')))
const returnPlan = () => call('return', async () => { await axios.post(u('plan.return'), { note: returnNote.value }); returnNote.value = '' })
const complete = () => call('complete', () => axios.post(u('plan.complete')))
const progress = (a, status) => call('progress', () => axios.put(u('plan.progress', [a.id]), { status }))
</script>

<template>
  <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/50 backdrop-blur-sm" @click.self="emit('close')">
    <aside class="flex h-full w-full max-w-xl flex-col overflow-y-auto bg-white shadow-2xl">
      <header class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold text-slate-900">{{ name }} — follow-up</h2>
        <button class="rounded-lg p-2 text-slate-400 hover:bg-slate-100" @click="emit('close')"><XMarkIcon class="h-5 w-5" /></button>
      </header>
      <div v-if="!data" class="p-6 text-sm" :class="error ? 'text-rose-600' : 'text-slate-500'">{{ error || 'Loading…' }}</div>
      <div v-else class="space-y-8 p-5">
        <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

        <section class="space-y-2">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Conference</h3>
          <p class="text-sm text-slate-700">{{ data.conference?.status === 'scheduled' ? `Scheduled ${when(data.conference.scheduled_at)}${data.conference.venue ? ' at ' + data.conference.venue : ''}` : (data.conference?.status ?? '—').replace('_', ' ') }}</p>
          <div v-if="data.conference?.notes" class="whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Notes (confidential)</span>{{ data.conference.notes }}</div>
          <p v-if="data.conference?.teacher_comment" class="rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Teacher's comment</span>{{ data.conference.teacher_comment }}</p>
        </section>

        <section class="space-y-3">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Improvement plan <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 normal-case tracking-normal text-slate-600">{{ PLAN[data.plan.status] }}</span></h3>
          <p v-if="data.plan.return_note && data.plan.status === 'draft'" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Returned: {{ data.plan.return_note }}</p>

          <ul class="space-y-2">
            <li v-for="a in data.plan.actions" :key="a.id" class="rounded-lg border border-slate-200 p-3 text-sm">
              <div class="flex items-start justify-between gap-2">
                <div><div class="font-medium text-slate-800">{{ a.focus }}</div><div class="text-slate-600">{{ a.action }}</div>
                  <div class="mt-1 text-xs text-slate-500">{{ a.timeline }}<span v-if="a.due_date"> · due {{ a.due_date }}</span> · {{ a.status.replace('_', ' ') }}</div>
                  <div v-if="a.progress_note" class="mt-1 text-xs text-slate-500">Progress: {{ a.progress_note }}</div></div>
                <button v-if="data.plan.status === 'draft'" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-rose-600" @click="remove(a)"><TrashIcon class="h-4 w-4" /></button>
              </div>
              <div v-if="data.plan.status === 'approved'" class="mt-2 flex gap-2">
                <button v-for="s in ['in_progress', 'done', 'dropped']" :key="s" :disabled="!!busy || a.status === s" class="rounded-lg border border-slate-200 bg-white px-3 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="progress(a, s)">{{ s.replace('_', ' ') }}</button>
              </div>
            </li>
            <li v-if="!data.plan.actions.length" class="text-sm text-slate-400">No actions yet.</li>
          </ul>

          <form v-if="data.plan.status === 'draft'" class="space-y-2 rounded-lg bg-slate-50 p-3" @submit.prevent="addAction">
            <div v-if="data.suggestions.length" class="flex flex-wrap items-center gap-2 text-xs text-slate-500">Lowest-rated: <button v-for="s in data.suggestions" :key="s.section_id" type="button" class="rounded-full bg-white px-2 py-0.5 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-100" @click="suggest(s)">{{ s.title }} ({{ s.mean }})</button></div>
            <input v-model="draft.focus" required maxlength="200" placeholder="Focus area" class="app-input" />
            <textarea v-model="draft.action" required rows="2" placeholder="Action to take" class="app-input" />
            <div class="grid grid-cols-2 gap-2"><input v-model="draft.timeline" maxlength="160" placeholder="Timeline (e.g. 2 weeks)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" /><input v-model="draft.due_date" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" /></div>
            <button type="submit" :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-100 disabled:opacity-50">Add action</button>
          </form>

          <div class="flex flex-wrap gap-2">
            <button v-if="data.plan.status === 'draft'" :disabled="!!busy || !data.plan.actions.length" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="send">Send to teacher</button>
            <button v-if="data.plan.status === 'awaiting_auh'" :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="confirm">Confirm and forward to the CID Chief</button>
            <button v-if="data.plan.status === 'approved'" :disabled="!!busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-50" @click="complete">Complete plan</button>
          </div>
          <div v-if="data.plan.status === 'awaiting_auh'" class="space-y-2">
            <textarea v-model="returnNote" rows="2" placeholder="Or return it to draft with a note…" class="app-input" />
            <button :disabled="!returnNote || !!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="returnPlan">Return to draft</button>
          </div>
        </section>
      </div>
    </aside>
  </div>
</template>
