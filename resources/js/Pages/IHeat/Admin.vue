<script setup>
import { computed, reactive, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import IHeatShell from './Partials/IHeatShell.vue'
import HowItWorks from './Partials/HowItWorks.vue'
import { dateText, timeText, STATUS } from './Partials/labels.js'
import { PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  abilities: { type: Object, required: true },
  cycles:    { type: Array, default: () => [] },
  rubric:    { type: Object, required: true },
  versions:  { type: Array, default: () => [] },
  has_open:  { type: Boolean, default: false },
})

const error = computed(() => usePage().props.errors?._error)
const busy = ref(false)
const done = () => { busy.value = false }

// ── Cycles ──
const showForm = ref(false)
const year = new Date().getFullYear()
const cycle = reactive({ name: `${year} Assessment`, opens_on: `${year}-01-01`, closes_on: `${year}-12-31` })
function openCycle() {
  busy.value = true
  router.post(route('iheat.admin.cycles.store'), { ...cycle }, { preserveScroll: true, onSuccess: () => { showForm.value = false }, onFinish: done })
}
function closeCycle(c) {
  if (!window.confirm(`Close ${c.name}? Employees will no longer be able to start, edit or submit.`)) return
  busy.value = true
  router.post(route('iheat.admin.cycles.close', c.id), {}, { preserveScroll: true, onFinish: done })
}
const countsText = (c) => ['submitted', 'under_review', 'returned', 'approved', 'declined']
  .filter((s) => c.counts[s]).map((s) => `${c.counts[s]} ${STATUS[s].label.toLowerCase()}`).join(' · ') || 'No submissions yet'

// ── Rubric ──
const WEIGHTS = [
  ['a', 'A · Nature of work'], ['b', 'B · Workplace hazard level'], ['c', 'C · Severity of potential harm'], ['d', 'D · Residual risk'], ['e', 'E · Other hazard conditions'],
]
const weights = reactive({ ...props.rubric.weights })
const total = computed(() => Object.values(weights).reduce((s, v) => s + (Number(v) || 0), 0))
const weightsOk = computed(() => total.value === 100 && Object.values(weights).every((v) => Number.isInteger(Number(v)) && Number(v) >= 0))

const sections = [['a', 'A · Nature of work'], ['c', 'C · Severity of potential harm'], ['d', 'D · Residual risk']]
// Only the options a person edits are sent, as {component: [{score, label, description, ...}]}.
const edits = reactive({ a: {}, c: {}, d: {} })
const edited = (k, o, field) => edits[k][o.score]?.[field] ?? o[field]
function setText(k, o, field, value) {
  edits[k][o.score] = { ...(edits[k][o.score] ?? {}), score: o.score, [field]: value }
}
const dirtyTexts = computed(() => Object.fromEntries(Object.entries(edits).map(([k, m]) => [k, Object.values(m)]).filter(([, v]) => v.length)))
const dirty = computed(() => Object.keys(dirtyTexts.value).length > 0 || WEIGHTS.some(([k]) => Number(weights[k]) !== props.rubric.weights[k]))

function saveRubric() {
  busy.value = true
  const w = Object.fromEntries(Object.entries(weights).map(([k, v]) => [k, Number(v)]))
  router.put(route('iheat.admin.rubric.update'), { weights: w, texts: dirtyTexts.value }, {
    preserveScroll: true,
    onSuccess: () => { for (const k of Object.keys(edits)) edits[k] = {} },
    onFinish: done,
  })
}
</script>

<template>
  <IHeatShell active="admin" :abilities="abilities">
    <HowItWorks variant="admin" />

    <div v-if="error" role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ error }}</div>

    <!-- Cycles -->
    <section class="rounded-xl border border-slate-200 bg-white p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-sm font-semibold text-slate-900">Assessment cycles</h2>
          <p class="text-[13px] text-slate-500">One cycle is open at a time. Each employee has one assessment per cycle.</p>
        </div>
        <button v-if="!has_open && !showForm" type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2" @click="showForm = true"><PlusIcon class="h-4 w-4" aria-hidden="true" /> Open a cycle</button>
      </div>

      <form v-if="showForm" class="mt-4 grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-4 sm:grid-cols-3" @submit.prevent="openCycle">
        <label class="text-sm font-medium text-slate-700 sm:col-span-3 md:col-span-1">Name
          <input v-model="cycle.name" required maxlength="120" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <label class="text-sm font-medium text-slate-700">Opens on
          <input v-model="cycle.opens_on" type="date" required class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <label class="text-sm font-medium text-slate-700">Closes on
          <input v-model="cycle.closes_on" type="date" required class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <p class="text-xs text-slate-500 sm:col-span-3">Uses rubric version {{ rubric.version }}. Plantilla employees are notified when the cycle opens.</p>
        <div class="flex gap-2 sm:col-span-3">
          <button type="submit" :disabled="busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60">Open cycle</button>
          <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="showForm = false">Cancel</button>
        </div>
      </form>

      <ul v-if="cycles.length" class="mt-4 divide-y divide-slate-100">
        <li v-for="c in cycles" :key="c.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
          <div class="min-w-0">
            <p class="font-semibold text-slate-900">{{ c.name }} <AppBadge :color="c.open ? 'green' : 'slate'">{{ c.open ? 'Open' : 'Closed' }}</AppBadge></p>
            <p class="text-xs text-slate-500">{{ dateText(c.opens_on) }} to {{ dateText(c.closes_on) }} · rubric v{{ c.rubric_version }}</p>
            <p class="text-xs text-slate-600">{{ c.total }} assessment{{ c.total === 1 ? '' : 's' }} · {{ countsText(c) }}</p>
          </div>
          <button v-if="c.open" type="button" :disabled="busy" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="closeCycle(c)">Close cycle</button>
        </li>
      </ul>
      <p v-else-if="!showForm" class="mt-4 text-sm text-slate-500">No cycle yet. Open one so employees can start their assessment.</p>
    </section>

    <!-- Rubric -->
    <section class="rounded-xl border border-slate-200 bg-white p-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-sm font-semibold text-slate-900">Rubric · version {{ rubric.version }}</h2>
          <p class="text-[13px] text-slate-500">Saving creates version {{ rubric.version + 1 }}. Open cycles and submitted assessments keep the version they started with.</p>
        </div>
        <span v-if="versions.length > 1" class="text-xs text-slate-500">{{ versions.length }} versions · latest {{ versions[0].at ? timeText(versions[0].at) : '' }}</span>
      </div>

      <h3 class="mt-5 text-xs font-semibold uppercase tracking-wide text-slate-500">Weights</h3>
      <div class="mt-2 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <label v-for="[k, label] in WEIGHTS" :key="k" class="text-[13px] font-medium text-slate-700">{{ label }}
          <div class="mt-1 flex items-center gap-1.5"><input v-model.number="weights[k]" type="number" min="0" max="100" step="1" inputmode="numeric" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal tabular-nums focus:outline-none focus:ring-2 focus:ring-indigo-500"> <span class="text-slate-500">%</span></div>
        </label>
      </div>
      <p class="mt-2 text-xs" :class="weightsOk ? 'text-emerald-700' : 'text-red-700'" role="status">Total {{ total }}%<template v-if="!weightsOk"> · weights must be whole numbers that add up to 100%</template></p>

      <h3 class="mt-6 text-xs font-semibold uppercase tracking-wide text-slate-500">Option wording</h3>
      <p class="text-xs text-slate-500">The wording employees read for each choice. Scores stay 1 to 5 and cannot be changed here.</p>
      <div class="mt-3 space-y-5">
        <details v-for="[k, label] in sections" :key="k" class="group rounded-lg border border-slate-200">
          <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500">{{ label }} <span class="font-normal text-slate-500">· {{ rubric[k].length }} options</span></summary>
          <div class="space-y-4 border-t border-slate-100 p-4">
            <div v-for="o in rubric[k]" :key="o.score" class="grid gap-2 sm:grid-cols-[2rem_minmax(0,1fr)]">
              <span class="flex h-7 w-7 items-center justify-center rounded-md bg-indigo-50 text-xs font-bold text-indigo-700">{{ o.score }}</span>
              <div class="space-y-2">
                <input :value="edited(k, o, 'label')" :aria-label="`${label} option ${o.score} title`" maxlength="150" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium focus:outline-none focus:ring-2 focus:ring-indigo-500" @input="setText(k, o, 'label', $event.target.value)">
                <textarea :value="edited(k, o, 'description')" :aria-label="`${label} option ${o.score} description`" rows="2" maxlength="1500" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" @input="setText(k, o, 'description', $event.target.value)" />
                <input v-if="o.examples !== undefined" :value="edited(k, o, 'examples')" :aria-label="`${label} option ${o.score} examples`" maxlength="1000" placeholder="Examples" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-600 focus:outline-none focus:ring-2 focus:ring-indigo-500" @input="setText(k, o, 'examples', $event.target.value)">
              </div>
            </div>
          </div>
        </details>
      </div>

      <div class="mt-5 flex flex-wrap items-center gap-3">
        <button type="button" :disabled="busy || !dirty || !weightsOk" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2" @click="saveRubric">Save as version {{ rubric.version + 1 }}</button>
        <span v-if="!dirty" class="text-xs text-slate-500">No changes yet.</span>
      </div>
    </section>
  </IHeatShell>
</template>
