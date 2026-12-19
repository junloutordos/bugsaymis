<script setup>
import { computed, reactive, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { usePinConfirm } from '@/Composables/usePinConfirm'
import IHeatShell from './Partials/IHeatShell.vue'
import HowItWorks from './Partials/HowItWorks.vue'
import StatusTracker from './Partials/StatusTracker.vue'
import HazardScale from './Partials/HazardScale.vue'
import ConditionChecklist from './Partials/ConditionChecklist.vue'
import { STATUS, TITLES, categoryColor, dateText, index2, timeText } from './Partials/labels.js'
import { ArrowLeftIcon, PaperClipIcon, ChatBubbleLeftEllipsisIcon, PencilSquareIcon, PrinterIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  abilities:  { type: Object, required: true },
  assessment: { type: Object, required: true },
})

const a = computed(() => props.assessment)
const rubric = computed(() => a.value.rubric)
const NAMES = { 1: 'Minimal', 2: 'Low', 3: 'Moderate', 4: 'High', 5: 'Very High' }
const error = computed(() => usePage().props.errors?._error)
const busy = ref(false)

// What the committee sees is the employee's answer with any adjustment applied on top.
const adjusted = computed(() => a.value.adjustments ?? {})
const effective = computed(() => ({
  a: adjusted.value.a?.value ?? a.value.answers.a,
  b: adjusted.value.b?.value ?? a.value.answers.b ?? {},
  c: adjusted.value.c?.value ?? a.value.answers.c,
  d: adjusted.value.d?.value ?? a.value.answers.d,
  e: adjusted.value.e?.value ?? a.value.answers.e ?? [],
}))
const pick = (list, score) => list.find((o) => o.score === score)
const checked = computed(() => rubric.value.e.flatMap((g) => g.items).filter((i) => effective.value.e.includes(i.key)))
const finalScores = computed(() => a.value.final_scores ?? a.value.declared_scores)

const components = computed(() => ['a', 'b', 'c', 'd', 'e'].map((k) => ({
  key: k, title: TITLES[k], declared: a.value.declared_scores?.[k], final: finalScores.value?.[k], adj: adjusted.value[k] ?? null,
})))

// Per-component comments are sent with the decision.
const comments = reactive({ a: '', b: '', c: '', d: '', e: '' })
const remarks = ref('')
const confirming = ref(null) // 'approved' | 'returned' | 'declined'

// Adjust panel
const adjusting = ref(null)
const draft = reactive({ value: null, b: {}, e: [], reason: '' })
function openAdjust(k) {
  adjusting.value = adjusting.value === k ? null : k
  draft.reason = ''
  draft.value = ['a', 'c', 'd'].includes(k) ? effective.value[k] : null
  draft.b = { ...effective.value.b }
  draft.e = [...effective.value.e]
}
const adjustReady = computed(() => {
  if (draft.reason.trim().length < 5) return false
  if (adjusting.value === 'b') return rubric.value.b.every((t) => draft.b[t.key])
  return true
})

function post(name, data, done) {
  busy.value = true
  router.post(route(name, a.value.id), data, { preserveScroll: true, onSuccess: done, onFinish: () => { busy.value = false } })
}
const begin = () => post('iheat.review.begin', {})
function saveAdjust() {
  const k = adjusting.value
  const value = k === 'b' ? { ...draft.b } : k === 'e' ? [...draft.e] : Number(draft.value)
  post('iheat.review.adjust', { revision: a.value.revision, component: k, value, reason: draft.reason.trim() }, () => { adjusting.value = null })
}
const needsRemarks = computed(() => confirming.value && confirming.value !== 'approved')
// Approving is a signature, so it asks for the reviewer's PIN (or passkey). Returning or declining is not signed.
const { showPinModal, requestPin, confirmPin, cancelPin } = usePinConfirm()
const pinError = ref('')
function decide() {
  if (confirming.value === 'approved') { pinError.value = ''; return requestPin(sendDecision) }
  sendDecision(null)
}
function sendDecision(pin) {
  const cleaned = Object.fromEntries(Object.entries(comments).filter(([, v]) => v.trim()))
  busy.value = true
  router.post(route('iheat.review.decide', a.value.id), { revision: a.value.revision, decision: confirming.value, remarks: remarks.value.trim() || null, comments: cleaned, pin }, {
    preserveScroll: true,
    onSuccess: () => { confirming.value = null },
    onError: (errors) => { if (errors.pin) { pinError.value = errors.pin; requestPin(sendDecision) } },
    onFinish: () => { busy.value = false },
  })
}
const labels = { approved: 'Approve', returned: 'Return to employee', declined: 'Decline' }
const decided = computed(() => ['approved', 'returned', 'declined'].includes(a.value.status))
</script>

<template>
  <IHeatShell active="review" :abilities="abilities" :title="a.employee.name" :subtitle="`${a.employee.position ?? ''} · ${a.cycle}`">
    <template #actions>
      <a :href="route('iheat.reports.assessment', a.id)" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"><PrinterIcon class="h-4 w-4" aria-hidden="true" /> Print / PDF</a>
      <Link :href="route('iheat.review.index')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"><ArrowLeftIcon class="h-4 w-4" aria-hidden="true" /> Queue</Link>
    </template>

    <HowItWorks variant="committee" />

    <div v-if="error" role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ error }}</div>

    <section class="rounded-xl border border-slate-200 bg-white p-5">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ a.reference }} · Revision {{ a.revision }}</p>
        <AppBadge :color="STATUS[a.status].color">{{ STATUS[a.status].label }}</AppBadge>
      </div>
      <div class="mt-4"><StatusTracker :tracker="a.tracker" /></div>
      <dl class="mt-5 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
        <div><dt class="text-xs text-slate-500">Workstation</dt><dd class="font-medium text-slate-900">{{ a.workstation }}</dd></div>
        <div><dt class="text-xs text-slate-500">Office / division</dt><dd class="font-medium text-slate-900">{{ [a.employee.office, a.employee.division].filter(Boolean).join(' · ') || '—' }}</dd></div>
        <div><dt class="text-xs text-slate-500">Submitted</dt><dd class="font-medium text-slate-900">{{ a.submitted_at ? dateText(a.submitted_at) : '—' }}</dd></div>
      </dl>
      <div v-if="a.has_evidence" class="mt-4">
        <a :href="route('iheat.evidence', a.id)" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 text-sm font-medium text-indigo-700 hover:underline"><PaperClipIcon class="h-4 w-4" aria-hidden="true" /> Open supporting file</a>
      </div>
      <p v-if="a.feedback" class="mt-4 rounded-lg bg-slate-50 px-3 py-2 text-[13px] text-slate-600"><b class="text-slate-800">Employee’s note on the form:</b> {{ a.feedback }}</p>
    </section>

    <div v-if="a.can_begin" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200 bg-indigo-50/70 px-5 py-4">
      <p class="text-sm text-slate-700"><b class="text-slate-900">Ready for review.</b> Starting the review tells the employee it is with the committee and opens decisions for every reviewer.</p>
      <button type="button" :disabled="busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2" @click="begin">Start review</button>
    </div>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
      <!-- Components: the employee's answer beside the rubric wording -->
      <div class="space-y-4 lg:col-start-1">
        <article v-for="c in components" :key="c.key" class="rounded-xl border border-slate-200 bg-white p-5">
          <header class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-slate-900">{{ c.title }}</h3>
            <div class="flex items-center gap-2 text-xs">
              <span class="rounded-md bg-slate-100 px-2 py-0.5 font-semibold text-slate-700" title="What the employee declared">Declared {{ c.declared }}</span>
              <span class="rounded-md px-2 py-0.5 font-semibold" :class="c.adj ? 'bg-amber-50 text-amber-800' : 'bg-indigo-50 text-indigo-700'" title="Score used for the result">Final {{ c.final }}</span>
            </div>
          </header>

          <p v-if="c.key === 'a'" class="mt-2 text-[13px] leading-relaxed text-slate-600"><b class="text-slate-800">{{ pick(rubric.a, effective.a)?.label }}.</b> {{ pick(rubric.a, effective.a)?.description }}<template v-if="pick(rubric.a, effective.a)?.examples"> <span class="ml-1 text-slate-500">Examples: {{ pick(rubric.a, effective.a)?.examples }}</span></template></p>
          <ul v-else-if="c.key === 'b'" class="mt-2 grid gap-x-6 gap-y-1 text-[13px] text-slate-600 sm:grid-cols-2">
            <li v-for="t in rubric.b" :key="t.key" class="flex items-baseline justify-between gap-3"><span>{{ t.label }}</span><b class="text-slate-800">{{ effective.b[t.key] ? `${effective.b[t.key]} · ${NAMES[effective.b[t.key]]}` : '—' }}</b></li>
          </ul>
          <p v-else-if="c.key === 'c'" class="mt-2 text-[13px] leading-relaxed text-slate-600"><b class="text-slate-800">{{ pick(rubric.c, effective.c)?.label }}.</b> {{ pick(rubric.c, effective.c)?.description }}</p>
          <p v-else-if="c.key === 'd'" class="mt-2 text-[13px] leading-relaxed text-slate-600"><b class="text-slate-800">{{ pick(rubric.d, effective.d)?.label }}.</b> {{ pick(rubric.d, effective.d)?.description }}</p>
          <p v-else class="mt-2 text-[13px] leading-relaxed text-slate-600">{{ checked.length ? checked.map((i) => i.label).join(' · ') : 'No special conditions checked.' }}</p>

          <p v-if="c.adj" class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-[12.5px] text-amber-900"><b>Adjusted by {{ c.adj.by }}:</b> {{ c.adj.reason }}</p>

          <div v-if="a.can_decide || a.can_adjust" class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-start sm:gap-3">
            <label class="min-w-0 flex-1">
              <span class="sr-only">Comment on {{ c.title }}</span>
              <textarea v-model="comments[c.key]" rows="2" placeholder="Comment for the employee (optional)" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            </label>
            <button v-if="a.can_adjust" type="button" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-expanded="adjusting === c.key" @click="openAdjust(c.key)"><PencilSquareIcon class="h-4 w-4" aria-hidden="true" /> Adjust</button>
          </div>

          <div v-if="adjusting === c.key" class="mt-3 space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4">
            <div v-if="['a', 'c', 'd'].includes(c.key)" class="space-y-1.5">
              <label v-for="o in rubric[c.key]" :key="o.score" class="flex cursor-pointer items-start gap-2 text-[13px] text-slate-700">
                <input v-model="draft.value" type="radio" :value="o.score" class="mt-1 text-indigo-600 focus:ring-indigo-500"> <span><b>{{ o.score }} · {{ o.label }}.</b> {{ o.description }}</span>
              </label>
            </div>
            <div v-else-if="c.key === 'b'"><HazardScale v-for="t in rubric.b" :key="t.key" v-model="draft.b[t.key]" :name="`adj-b-${t.key}`" :label="t.label" :levels="t.levels" /></div>
            <ConditionChecklist v-else v-model="draft.e" :groups="rubric.e" />
            <label class="block text-sm font-medium text-slate-700">Reason for the adjustment <span class="text-red-600">*</span>
              <textarea v-model="draft.reason" rows="2" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="The employee sees this reason." />
            </label>
            <p class="text-xs text-slate-500">After an adjustment every reviewer signs off again on the new numbers.</p>
            <div class="flex gap-2">
              <button type="button" :disabled="!adjustReady || busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="saveAdjust">Save adjustment</button>
              <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="adjusting = null">Cancel</button>
            </div>
          </div>
        </article>

      </div>

      <!-- Result and decision -->
      <aside class="space-y-4 lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:sticky lg:top-4 lg:self-start">
        <section class="rounded-xl border border-slate-200 bg-white p-5">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Result</p>
          <div class="mt-2 flex items-baseline gap-2">
            <span class="text-4xl font-semibold tabular-nums text-slate-900">{{ index2(a.final_index ?? a.declared_index) }}</span>
            <AppBadge v-if="a.category" :color="categoryColor(a.category)">{{ a.category }}</AppBadge>
          </div>
          <p class="mt-1 text-xs text-slate-500">Declared {{ index2(a.declared_index) }}<template v-if="a.final_index && a.final_index !== a.declared_index"> · committee-adjusted {{ index2(a.final_index) }}</template>. Above 3.00 is High Risk.</p>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white p-5">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Sign-offs</p>
          <ul class="mt-2 divide-y divide-slate-100 text-sm">
            <li v-for="s in a.signoffs" :key="s.name" class="flex items-center justify-between gap-2 py-2">
              <span class="min-w-0 truncate" :class="s.mine ? 'font-semibold text-slate-900' : 'text-slate-700'">{{ s.name }}<template v-if="s.mine"> (you)</template></span>
              <AppBadge :color="s.decision === 'approved' ? 'green' : s.decision === 'pending' ? 'slate' : s.decision === 'returned' ? 'orange' : 'red'">{{ s.decision === 'pending' ? 'Waiting' : s.decision }}</AppBadge>
            </li>
            <li v-if="!a.signoffs.length" class="py-2 text-xs text-slate-500">Reviewers appear here once the review starts.</li>
          </ul>
        </section>

        <section v-if="a.can_decide" class="rounded-xl border border-slate-200 bg-white p-5">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Your decision</p>
          <label class="mt-2 block text-sm font-medium text-slate-700">Remarks <span v-if="needsRemarks" class="text-red-600">*</span>
            <textarea v-model="remarks" rows="3" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal focus:outline-none focus:ring-2 focus:ring-indigo-500" placeholder="Shown to the employee." />
          </label>
          <div v-if="!confirming" class="mt-3 grid gap-2">
            <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2" @click="confirming = 'approved'">Approve</button>
            <button type="button" class="rounded-lg border border-orange-300 bg-white px-4 py-2 text-sm font-medium text-orange-800 hover:bg-orange-50" @click="confirming = 'returned'">Return to employee</button>
            <button type="button" class="rounded-lg border border-red-300 bg-white px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50" @click="confirming = 'declined'">Decline</button>
          </div>
          <div v-else class="mt-3 rounded-lg bg-slate-50 p-3 text-[13px] text-slate-700">
            <p><b>{{ labels[confirming] }}?</b>
              <template v-if="confirming === 'approved'"> Your approval is recorded; the assessment is final once every reviewer approves.</template>
              <template v-else-if="confirming === 'returned'"> It goes back to the employee to edit and resubmit, with your comments.</template>
              <template v-else> This ends the assessment. The employee can start a new one while the cycle is open.</template>
            </p>
            <div class="mt-3 flex gap-2">
              <button type="button" :disabled="busy || (needsRemarks && !remarks.trim())" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="decide">Confirm</button>
              <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="confirming = null">Back</button>
            </div>
            <p v-if="needsRemarks && !remarks.trim()" class="mt-2 text-xs text-amber-700">Add remarks so the employee knows why.</p>
          </div>
        </section>
        <p v-else-if="a.status === 'under_review' && a.my_signoff" class="rounded-xl border border-slate-200 bg-white p-4 text-[13px] text-slate-600">You have already recorded your decision. You can still adjust a score; that resets everyone’s sign-off.</p>
        <p v-else-if="decided" class="rounded-xl border border-slate-200 bg-white p-4 text-[13px] text-slate-600">This assessment is closed: {{ STATUS[a.status].label.toLowerCase() }}<template v-if="a.decided_at"> on {{ dateText(a.decided_at) }}</template>.
          <a v-if="a.status === 'approved'" :href="route('iheat.reports.assessment', a.id)" target="_blank" rel="noopener" class="mt-2 block font-medium text-indigo-700 hover:underline">Open the final result (PDF)</a></p>
      </aside>

      <section class="lg:col-start-1 rounded-xl border border-slate-200 bg-white p-5">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">History</h3>
          <ol class="mt-3 space-y-3 border-l border-slate-200 pl-4">
            <li v-for="e in [...a.events].reverse()" :key="e.id" class="relative">
              <span class="absolute -left-[1.4rem] top-1.5 h-2 w-2 rounded-full bg-indigo-600" aria-hidden="true" />
              <p class="text-sm font-medium text-slate-900">{{ e.label }}<span v-if="e.actor" class="font-normal text-slate-500"> · {{ e.actor }}</span></p>
              <p class="text-xs text-slate-500">{{ timeText(e.at) }}</p>
              <p v-if="e.body" class="mt-1 flex gap-1.5 rounded-lg bg-slate-50 px-3 py-2 text-[13px] text-slate-600"><ChatBubbleLeftEllipsisIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" aria-hidden="true" /> {{ e.body }}</p>
            </li>
          </ol>
        </section>
    </div>
    <DigitalSignaturePin v-if="showPinModal" :show="showPinModal" :loading="busy" :server-error="pinError" confirm-label="Sign and approve" @confirm="confirmPin" @cancel="cancelPin" />
  </IHeatShell>
</template>
