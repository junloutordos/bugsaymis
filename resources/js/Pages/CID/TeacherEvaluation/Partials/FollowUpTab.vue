<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import UnitFollowUpPanel from './UnitFollowUpPanel.vue'

const props = defineProps({ period: Object })
const PER_PAGE = 15

const rows = ref([])
const reminders = ref({ last_ran_at: null, stale: false })
const loading = ref(true)
const search = ref('')
const page = ref(1)

const open = ref(null) // board row being worked on
const detail = ref(null)
const busy = ref('')
const error = ref('')
const sched = ref({ scheduled_at: '', venue: '' })
const notes = ref('')
const heldAt = ref('')
const returnNote = ref('')
const acting = ref(false) // the CID Chief working a plan as the acting Academic Unit Head

const CONF = { to_schedule: 'To schedule', scheduled: 'Scheduled', held: 'Held', cancelled: 'Cancelled' }
const PLAN = { draft: 'Draft', awaiting_teacher: 'Awaiting teacher', awaiting_auh: 'Awaiting AUH', awaiting_chief: 'Awaiting Chief', approved: 'Approved', completed: 'Completed' }
const CHIP = {
  to_schedule: 'bg-slate-100 text-slate-600', scheduled: 'bg-sky-50 text-sky-700', held: 'bg-emerald-50 text-emerald-700', cancelled: 'bg-slate-100 text-slate-400',
  draft: 'bg-slate-100 text-slate-600', awaiting_teacher: 'bg-amber-50 text-amber-700', awaiting_auh: 'bg-amber-50 text-amber-700',
  awaiting_chief: 'bg-amber-50 text-amber-700', approved: 'bg-emerald-50 text-emerald-700', completed: 'bg-emerald-50 text-emerald-700',
}
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

async function load() {
  loading.value = true
  const { data } = await axios.get(route('cid.teacher-evaluations.followup', props.period.id))
  rows.value = data.rows
  reminders.value = data.reminders
  loading.value = false
}
onMounted(load)

const filtered = computed(() => rows.value.filter((r) => !search.value || `${r.teacher} ${r.unit ?? ''}`.toLowerCase().includes(search.value.toLowerCase())))
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch(search, () => { page.value = 1 })

async function openRow(r) {
  open.value = r
  detail.value = null
  error.value = ''
  try {
    const { data } = await axios.get(route('cid.teacher-evaluations.followup.detail', [props.period.id, r.teacher_id]))
    detail.value = data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not load this teacher.'
  }
}

async function act(label, fn) {
  busy.value = label
  error.value = ''
  try {
    await fn()
    await load()
    if (open.value) await openRow(rows.value.find((r) => r.teacher_id === open.value.teacher_id) ?? open.value)
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Something went wrong.'
  } finally {
    busy.value = ''
  }
}

const conf = (name) => route(`cid.teacher-evaluations.conferences.${name}`, [props.period.id, detail.value.conference.id])
const schedule = () => act('schedule', () => axios.post(conf('schedule'), sched.value))
const record = () => act('record', () => axios.post(conf('record'), { notes: notes.value, held_at: heldAt.value || null }))
const cancel = () => act('cancel', () => axios.post(conf('cancel')))
const plan = (name) => route(`cid.teacher-evaluations.plans.${name}`, [props.period.id, detail.value.plan.id])
const approve = () => act('approve', () => axios.post(plan('approve')))
const returnPlan = () => act('return', () => axios.post(plan('return'), { note: returnNote.value }))
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <input v-model="search" placeholder="Search teacher or unit…" class="w-64 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <p class="rounded-full px-3 py-1 text-xs" :class="reminders.stale ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-600'">
        Reminders last ran: {{ reminders.last_ran_at ? when(reminders.last_ran_at) : 'never' }}<span v-if="reminders.stale"> — check the scheduler</span>
      </p>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
      <table v-else class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Teacher</th><th class="px-4 py-3 text-right">GWA</th><th class="px-4 py-3">Conference</th><th class="px-4 py-3">Plan</th><th class="px-4 py-3">Monitoring</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in displayed" :key="r.teacher_id" class="cursor-pointer hover:bg-slate-50" @click="openRow(r)">
            <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ r.teacher }}</div><div class="text-xs text-slate-400">{{ r.unit }}</div></td>
            <td class="px-4 py-3 text-right font-semibold text-slate-900">{{ fmt(r.gwa) }}</td>
            <td class="px-4 py-3"><span v-if="r.conference" class="rounded-full px-2 py-0.5 text-xs font-medium" :class="CHIP[r.conference.status]">{{ CONF[r.conference.status] }}</span><span v-if="r.conference?.status === 'scheduled'" class="ml-2 text-xs text-slate-500">{{ when(r.conference.scheduled_at) }}</span></td>
            <td class="px-4 py-3"><span v-if="r.plan" class="rounded-full px-2 py-0.5 text-xs font-medium" :class="CHIP[r.plan.status]">{{ PLAN[r.plan.status] }}</span></td>
            <td class="px-4 py-3 text-xs text-slate-600"><template v-if="r.plan?.actions_total">{{ r.plan.actions_done }} / {{ r.plan.actions_total }} done<span v-if="r.plan.actions_overdue" class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-rose-700">{{ r.plan.actions_overdue }} overdue</span></template><template v-else>—</template></td>
          </tr>
        </tbody>
      </table>
      <p v-if="!loading && !filtered.length" class="p-6 text-center text-sm text-slate-500">No teachers to follow up yet. Release results first.</p>
    </div>

    <div v-if="totalPages > 1" class="flex items-center justify-end gap-2 text-sm">
      <button :disabled="page === 1" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page--">Previous</button>
      <span class="text-slate-500">Page {{ page }} of {{ totalPages }}</span>
      <button :disabled="page === totalPages" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page++">Next</button>
    </div>

    <div v-if="open" class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" @click.self="open = null">
      <aside class="flex h-full w-full max-w-xl flex-col overflow-y-auto bg-white shadow-2xl">
        <header class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-slate-200 bg-white p-5">
          <div><h2 class="text-lg font-semibold text-slate-900">{{ open.teacher }}</h2><p class="text-sm text-slate-500">GWA {{ fmt(open.gwa) }} · {{ open.unit }}</p></div>
          <button class="rounded-lg p-2 text-slate-400 hover:bg-slate-100" @click="open = null"><XMarkIcon class="h-5 w-5" /></button>
        </header>
        <div v-if="!detail" class="p-6 text-sm" :class="error ? 'text-rose-600' : 'text-slate-500'">{{ error || 'Loading…' }}</div>
        <p v-else-if="!detail.conference && !detail.plan" class="p-6 text-sm text-slate-500">This teacher's results have not been released yet, so there is nothing to follow up.</p>
        <div v-else class="space-y-8 p-5">
          <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

          <section v-if="detail.conference" class="space-y-3">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Conference <span class="ml-1 rounded-full px-2 py-0.5 normal-case tracking-normal" :class="CHIP[detail.conference.status]">{{ CONF[detail.conference.status] }}</span></h3>
            <template v-if="['to_schedule', 'scheduled', 'cancelled'].includes(detail.conference.status)">
              <p v-if="detail.conference.status === 'scheduled'" class="text-sm text-slate-600">{{ when(detail.conference.scheduled_at) }} · {{ detail.conference.venue || 'No venue' }}</p>
              <div class="grid grid-cols-2 gap-3">
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Date and time<input v-model="sched.scheduled_at" type="datetime-local" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800" /></label>
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Venue<input v-model="sched.venue" maxlength="160" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800" /></label>
              </div>
              <div class="flex gap-2">
                <button :disabled="!sched.scheduled_at || !!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="schedule">{{ detail.conference.status === 'scheduled' ? 'Reschedule' : 'Schedule' }}</button>
                <button v-if="detail.conference.status === 'scheduled'" :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="cancel">Cancel conference</button>
              </div>
              <template v-if="detail.conference.status === 'scheduled'">
                <label class="block text-sm font-medium text-slate-700">Record the conference (notes are confidential)
                  <textarea v-model="notes" rows="4" maxlength="5000" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                </label>
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Held on (optional)<input v-model="heldAt" type="datetime-local" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800" /></label>
                <button :disabled="!!busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-50" @click="record">Mark as held</button>
              </template>
            </template>
            <template v-else>
              <p class="text-sm text-slate-600">Held {{ when(detail.conference.held_at) }} · Teacher {{ detail.conference.acknowledged ? 'acknowledged' : 'has not acknowledged yet' }}</p>
              <div v-if="detail.conference.notes" class="whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Notes (confidential)</span>{{ detail.conference.notes }}</div>
              <p v-if="detail.conference.teacher_comment" class="rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Teacher's comment</span>{{ detail.conference.teacher_comment }}</p>
            </template>
          </section>

          <section v-if="detail.plan" class="space-y-3">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Improvement plan <span class="ml-1 rounded-full px-2 py-0.5 normal-case tracking-normal" :class="CHIP[detail.plan.status]">{{ PLAN[detail.plan.status] }}</span></h3>
            <p v-if="detail.plan.return_note" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Returned: {{ detail.plan.return_note }}</p>
            <ul class="space-y-2">
              <li v-for="a in detail.plan.actions" :key="a.id" class="rounded-lg border border-slate-200 p-3 text-sm">
                <div class="font-medium text-slate-800">{{ a.focus }}</div><div class="text-slate-600">{{ a.action }}</div>
                <div class="mt-1 text-xs text-slate-500">{{ a.timeline }}<span v-if="a.due_date"> · due {{ a.due_date }}</span> · {{ a.status.replace('_', ' ') }}</div>
                <div v-if="a.progress_note" class="mt-1 text-xs text-slate-500">Progress: {{ a.progress_note }}</div>
              </li>
              <li v-if="!detail.plan.actions.length" class="text-sm text-slate-400">The Academic Unit Head has not drafted the plan yet.</li>
            </ul>
            <button v-if="detail.plan.auh_id === null && ['draft', 'awaiting_auh', 'approved'].includes(detail.plan.status)" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="acting = true">
              Work on this plan as Academic Unit Head
            </button>
            <div v-if="detail.plan.status === 'awaiting_chief'" class="space-y-2">
              <textarea v-model="returnNote" rows="2" placeholder="If returning, say what needs to change…" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <div class="flex gap-2">
                <button :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="approve">Approve plan</button>
                <button :disabled="!returnNote || !!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="returnPlan">Return to draft</button>
              </div>
            </div>
          </section>
        </div>
      </aside>
    </div>
    <UnitFollowUpPanel v-if="acting && open" :period-id="period.id" :teacher-id="open.teacher_id" :name="open.teacher" @close="acting = false" @changed="openRow(open)" />
  </div>
</template>
