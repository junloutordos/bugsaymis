<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppBadge from '@/Components/AppBadge.vue'
import DateListInput from '@/Components/Planning/DateListInput.vue'
import { peso, fmtDates } from '@/Composables/planningFormat.js'
import { CheckCircleIcon, ExclamationTriangleIcon, ClockIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show: { type: Boolean, default: false },
  proposalId: { type: Number, default: null }, // resume an unfinished proposal
})
const emit = defineEmits(['close', 'settled'])

const NOT_IN_CALENDAR = '__new__'

const step = ref('select')          // select | cancel | dates | done
const options = ref({ activities: [], cancellable: [] })
const proposal = ref(null)
const busy = ref(false)
const error = ref('')
const warnings = ref([])

// step 1 form
const pick = ref('')
const title = ref('')
const kind = ref('activity')
const budget = ref('')
const programmed = computed(() => options.value.activities.find((a) => String(a.id) === pick.value) ?? null)
watch(pick, () => {
  const a = programmed.value
  title.value = a?.title ?? ''
  kind.value = a?.kind ?? 'activity'
  budget.value = a?.budget ?? ''
  picked.value = a?.dates ? [...a.dates] : []
})

// step 2 / 3
const picked = ref([])
const selectedCancel = ref(new Set())
const search = ref('')
const cancellable = computed(() => {
  const n = search.value.trim().toLowerCase()
  return options.value.cancellable.filter((a) => !n || a.title.toLowerCase().includes(n))
})

const steps = computed(() => {
  const list = [{ k: 'select', l: 'Activity' }]
  if (proposal.value?.requirements.needs_cancellation) list.push({ k: 'cancel', l: 'Budget' })
  list.push({ k: 'dates', l: 'Dates' }, { k: 'done', l: 'Ready' })
  return list
})
const stepIndex = computed(() => steps.value.findIndex((s) => s.k === step.value))

const awaiting = computed(() => proposal.value?.status === 'awaiting_confirmation')
let timer = null
const stopPolling = () => { clearInterval(timer); timer = null }
function poll() { stopPolling(); timer = setInterval(refresh, 15000) }
onBeforeUnmount(stopPolling)

const message = (e) => e.response?.data?.errors ? Object.values(e.response.data.errors)[0][0] : (e.response?.data?.message ?? 'Something went wrong. Please try again.')

async function call(fn) {
  busy.value = true
  error.value = ''
  try { return await fn() } catch (e) { error.value = message(e); return null } finally { busy.value = false }
}

async function load() {
  error.value = ''
  const { data } = await axios.get(route('planning.proposals.options'), { params: { proposal: props.proposalId ?? undefined } })
  options.value = data
  if (props.proposalId) {
    const { data: p } = await axios.get(route('planning.proposals.show', props.proposalId))
    adopt(p)
  } else {
    step.value = 'select'; proposal.value = null; pick.value = ''; title.value = ''; budget.value = ''; picked.value = []; selectedCancel.value = new Set(); warnings.value = []
  }
}
watch(() => props.show, (v) => { if (v) load(); else stopPolling() }, { immediate: true })

function adopt(p) {
  proposal.value = p
  picked.value = p.proposed_dates.length ? [...p.proposed_dates] : picked.value
  selectedCancel.value = new Set(p.cancellations.map((c) => c.activity_id))
  if (p.status === 'settled' || p.status === 'logged') { step.value = 'done'; stopPolling() }
  else if (p.status === 'awaiting_confirmation') { step.value = 'dates'; poll() }
  else if (step.value === 'select' || step.value === 'done') step.value = p.requirements.needs_cancellation && !p.sufficiency.ok ? 'cancel' : 'dates'
}

async function refresh() {
  if (!proposal.value) return
  const { data } = await axios.get(route('planning.proposals.show', proposal.value.id))
  const was = proposal.value.status
  adopt(data)
  if (was === 'awaiting_confirmation' && data.status === 'draft') error.value = 'A date holder kept their date. Please choose another date.'
}

async function start() {
  const data = await call(async () => (await axios.post(route('planning.proposals.start'), {
    activity_id: programmed.value?.id ?? null, title: title.value, budget: budget.value || 0, kind: kind.value,
  })).data)
  if (!data) return
  proposal.value = data
  if (data.requirements.needs_cancellation) {
    step.value = 'cancel'
    const { data: o } = await axios.get(route('planning.proposals.options'), { params: { proposal: data.id, exclude: programmed.value?.id } })
    options.value = o
  } else step.value = 'dates'
}

async function toggleCancel(a) {
  const next = new Set(selectedCancel.value)
  next.has(a.id) ? next.delete(a.id) : next.add(a.id)
  const data = await call(async () => (await axios.post(route('planning.proposals.cancellations', proposal.value.id), { cancelled_ids: [...next] })).data)
  if (data) { selectedCancel.value = next; proposal.value = data }
}

async function checkDates() {
  const data = await call(async () => (await axios.post(route('planning.proposals.dates', proposal.value.id), { dates: picked.value })).data)
  if (!data) return
  warnings.value = data.warnings ?? []
  adopt(data)
}

async function discard() {
  if (proposal.value) await axios.delete(route('planning.proposals.discard', proposal.value.id)).catch(() => {})
  emit('close')
}

const holderTone = { pending: 'amber', escalated: 'orange', accepted: 'green', rejected: 'red' }
const holderLabel = { pending: 'Waiting', escalated: 'With Planning Office', accepted: 'Accepted', rejected: 'Kept their date' }
</script>

<template>
  <AppModal :show="show" title="Plan your activity on the calendar" subtitle="Settle the title, budget and dates before you log the proposal." size="2xl" :close-on-backdrop="false" @close="emit('close')">
    <ol class="mb-5 flex items-center gap-2" aria-label="Progress">
      <li v-for="(s, i) in steps" :key="s.k" class="flex flex-1 items-center gap-2">
        <span :class="['flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold', i < stepIndex ? 'bg-indigo-600 text-white' : i === stepIndex ? 'bg-indigo-50 text-indigo-700 ring-2 ring-indigo-500' : 'bg-slate-100 text-slate-400']">{{ i + 1 }}</span>
        <span :class="['text-xs font-medium', i <= stepIndex ? 'text-slate-800' : 'text-slate-400']">{{ s.l }}</span>
        <span v-if="i < steps.length - 1" class="h-px flex-1 bg-slate-200"></span>
      </li>
    </ol>

    <p v-if="error" class="mb-4 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800"><ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />{{ error }}</p>

    <!-- 1 · select -->
    <div v-if="step === 'select'" class="space-y-4">
      <AppSelect v-model="pick" label="Activity / Competition from the calendar" placeholder="Choose from the calendar…" data-help="wizard-activity">
        <option v-for="a in options.activities" :key="a.id" :value="String(a.id)">{{ a.title }}</option>
        <option value="">— Not in the calendar —</option>
      </AppSelect>
      <div v-if="programmed" class="grid grid-cols-1 gap-3 rounded-xl bg-slate-50 p-4 ring-1 ring-slate-100 sm:grid-cols-2">
        <div><p class="text-xs text-slate-500">Programmed date/s</p><p class="mt-0.5 text-sm font-medium text-slate-900">{{ fmtDates(programmed.dates) }}</p></div>
        <div><p class="text-xs text-slate-500">Programmed budget</p><p class="mt-0.5 text-sm font-semibold tabular-nums text-slate-900">{{ peso(programmed.budget) }}</p></div>
      </div>
      <p v-else class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">Not on the calendar? You will pick the activities to cancel so the budget and dates fit.</p>
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div class="sm:col-span-2"><AppInput v-model="title" label="Proposed title" required /></div>
        <AppInput v-model="budget" type="number" step="0.01" min="0" label="Proposed budget (₱)" required />
      </div>
      <div v-if="!programmed" class="max-w-[12rem]">
        <AppSelect v-model="kind" label="Kind" :show-blank="false"><option value="activity">Activity</option><option value="competition">Competition</option></AppSelect>
      </div>
    </div>

    <!-- 2 · cancellations -->
    <div v-else-if="step === 'cancel'" class="space-y-3">
      <div :class="['flex items-start gap-2 rounded-lg px-3 py-2.5 text-sm', proposal.sufficiency.ok ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800']" data-help="wizard-verdict" role="status">
        <component :is="proposal.sufficiency.ok ? CheckCircleIcon : ExclamationTriangleIcon" class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
          <p class="font-medium">{{ proposal.sufficiency.ok ? 'The cancelled activities cover your proposed budget.' : (proposal.sufficiency.message ?? 'Select the activities to cancel.') }}</p>
          <p v-if="!proposal.sufficiency.ok && proposal.sufficiency.shortfall !== undefined" class="mt-0.5 text-xs">Still short by {{ peso(proposal.sufficiency.shortfall) }}.</p>
        </div>
      </div>
      <p class="text-sm text-slate-600">Choose the activities or competitions to cancel to make room for <span class="font-medium text-slate-900">{{ proposal.title }}</span>.</p>
      <input v-model="search" type="search" placeholder="Search the calendar" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
      <ul class="max-h-64 divide-y divide-slate-100 overflow-auto rounded-xl ring-1 ring-slate-200">
        <li v-for="a in cancellable" :key="a.id">
          <label class="flex cursor-pointer items-center gap-3 px-3 py-2.5 hover:bg-slate-50">
            <input type="checkbox" :checked="selectedCancel.has(a.id)" :disabled="busy" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="toggleCancel(a)" />
            <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium text-slate-900">{{ a.title }}</span><span class="block text-xs text-slate-500">{{ fmtDates(a.dates) }}</span></span>
            <AppBadge v-if="a.kind === 'competition'" color="purple">Competition</AppBadge>
          </label>
        </li>
        <li v-if="!cancellable.length" class="px-3 py-6 text-center text-sm text-slate-400">Nothing available to cancel.</li>
      </ul>
    </div>

    <!-- 3 · dates -->
    <div v-else-if="step === 'dates'" class="space-y-4">
      <DateListInput v-model="picked" label="Date/s for your activity" :disabled="awaiting" />
      <ul v-if="warnings.length" class="space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
        <li v-for="w in warnings" :key="w.date + w.type">{{ fmtDates([w.date]) }} — {{ w.label }}</li>
      </ul>
      <div v-if="awaiting" class="rounded-xl bg-amber-50/60 p-4 ring-1 ring-amber-100" data-help="wizard-waiting">
        <p class="flex items-center gap-2 text-sm font-medium text-amber-900"><ClockIcon class="h-4 w-4" /> Waiting confirmation from proponent of changed dates.</p>
        <ul class="mt-3 space-y-2">
          <li v-for="r in proposal.requests" :key="r.id" class="flex items-center justify-between gap-3 rounded-lg bg-white px-3 py-2 text-sm ring-1 ring-slate-100">
            <span class="min-w-0"><span class="block truncate font-medium text-slate-900">{{ r.activity_title }}</span><span class="block text-xs text-slate-500">{{ r.holder_name ?? 'Planning Office' }} · {{ fmtDates(r.requested_dates) }}</span></span>
            <AppBadge :color="holderTone[r.status]">{{ holderLabel[r.status] }}</AppBadge>
          </li>
        </ul>
        <button class="mt-3 text-xs font-medium text-amber-800 underline" @click="proposal.status = 'draft'; stopPolling()">Pick different dates instead</button>
      </div>
    </div>

    <!-- 4 · done -->
    <div v-else class="py-4 text-center">
      <CheckCircleIcon class="mx-auto h-12 w-12 text-emerald-500" />
      <h3 class="mt-3 text-base font-semibold text-slate-900">Ready to log</h3>
      <p class="mx-auto mt-1 max-w-sm text-sm text-slate-500">{{ proposal.title }} · {{ fmtDates(proposal.proposed_dates) }}. Continue to Document Tracking to file the proposal — the calendar updates when you do.</p>
    </div>

    <template #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <button class="text-sm font-medium text-slate-500 hover:text-red-600" @click="discard">{{ proposal ? 'Discard' : 'Close' }}</button>
        <div class="flex gap-2">
          <AppButton v-if="step === 'select'" :loading="busy" :disabled="!title || budget === ''" @click="start">Continue</AppButton>
          <AppButton v-else-if="step === 'cancel'" :loading="busy" :disabled="!proposal.sufficiency.ok" @click="step = 'dates'">Continue to dates</AppButton>
          <AppButton v-else-if="step === 'dates'" :loading="busy" :disabled="!picked.length || awaiting" @click="checkDates">Check dates</AppButton>
          <AppButton v-else @click="emit('settled', proposal)">Continue to document</AppButton>
        </div>
      </div>
    </template>
  </AppModal>
</template>
