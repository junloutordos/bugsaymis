<script setup>
import { computed, reactive } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import HazardShell from './Partials/HazardShell.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import {
  CheckCircleIcon, XCircleIcon, ClockIcon, PrinterIcon, DocumentChartBarIcon, ArrowPathIcon, PaperAirplaneIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  date_from: String,
  date_to: String,
  review: Object,
  history: Array,
  committee: Object,
  can_manage: Boolean,
  can_reopen: Boolean,
  basis: { type: String, default: 'actual' },
  cut_off: { type: String, default: null },
})

const month = computed(() => props.date_from.slice(0, 7))
const basisQuery = computed(() => (props.basis === 'advance' ? { basis: 'advance', cut_off: props.cut_off } : {}))
const periodLabel = computed(() => {
  const a = new Date(`${props.date_from}T00:00:00`)
  const b = new Date(`${props.date_to}T00:00:00`)
  const same = a.getMonth() === b.getMonth() && a.getFullYear() === b.getFullYear() && a.getDate() === 1
  return same
    ? a.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
    : `${a.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })} – ${b.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })}`
})
const setMonth = (e) => e.target.value && router.get(route('hazard.review'), { month: e.target.value, ...(props.basis === 'advance' ? { basis: 'advance' } : {}) }, { preserveScroll: true })

const STATUS = {
  draft:        { label: 'Draft',                   color: 'slate' },
  employee_review: { label: 'Employee review',      color: 'blue' },
  under_review: { label: 'Under committee review',  color: 'amber' },
  returned:     { label: 'Returned for correction', color: 'orange' },
  endorsed:     { label: 'Endorsed',                color: 'green' },
}
const status = computed(() => STATUS[props.review.status] ?? STATUS.draft)
const windowDone = computed(() => !!props.review.feedback && !props.review.window_open)
const stepIndex = computed(() => ({ draft: windowDone.value ? 1 : 0, returned: windowDone.value ? 1 : 0, employee_review: 1, under_review: 2, endorsed: 3 }[props.review.status] ?? 0))
const steps = ['Prepared', 'Employee review', 'Committee review', 'Endorsed']
const feedbackHref = computed(() => route('hazard.feedback', { month: month.value, ...basisQuery.value }))
const deadlineText = computed(() => props.review.deadline ? short(props.review.deadline) : '')

const stamp = (v) => (v ? new Date(v).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : null)
const short = (v) => (v ? new Date(`${v}T00:00:00`).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : '')

const canSubmit = computed(() => props.can_manage && ['draft', 'returned'].includes(props.review.status))
const canDecide = computed(() => props.review.status === 'under_review' && props.review.my_decision === 'pending')
const canReopen = computed(() => props.can_reopen && ['under_review', 'endorsed', 'returned'].includes(props.review.status) && props.review.id)
const submitBlocked = computed(() => !props.committee.linked || props.committee.revoked || !props.committee.members)

const endorsed = computed(() => props.review.signoffs.filter((s) => s.decision === 'endorsed').length)

// ── dialogs ────────────────────────────────────────────────────────────────
const dialog = reactive({ kind: null }) // submit | endorse | return | reopen
const close = () => { dialog.kind = null }
const submitForm = useForm({})
const decideForm = useForm({ decision: 'endorsed', remarks: '' })
const reopenForm = useForm({ reason: '' })

function submitReview () {
  submitForm.transform(() => ({ period_from: props.date_from, period_to: props.date_to, ...basisQuery.value }))
    .post(route('hazard.review.submit'), { preserveScroll: true, onSuccess: close })
}
function decide (decision) {
  decideForm.decision = decision
  decideForm.post(route('hazard.review.decide', props.review.id), { preserveScroll: true, onSuccess: () => { decideForm.reset(); close() } })
}
function reopen () {
  reopenForm.post(route('hazard.review.reopen', props.review.id), { preserveScroll: true, onSuccess: () => { reopenForm.reset(); close() } })
}

const pdfHref = computed(() => route('hazard.report.pdf', { date_from: props.date_from, date_to: props.date_to, ...basisQuery.value }))
const reportHref = computed(() => route('hazard.report', { date_from: props.date_from, date_to: props.date_to, ...basisQuery.value }))
</script>

<template>
  <HazardShell title="Review & Endorsement" :subtitle="`Committee sign-off for ${periodLabel}.`" active="review" :query="{ month }" :basis="basis" :cut-off="cut_off">
    <template #actions>
      <input type="month" :value="month" aria-label="Period" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400" @change="setMonth" />
      <AppButton as="a" :href="reportHref" variant="secondary"><DocumentChartBarIcon class="h-4 w-4" /> Report</AppButton>
      <AppButton as="a" :href="pdfHref" target="_blank" variant="secondary"><PrinterIcon class="h-4 w-4" /> PDF</AppButton>
    </template>

    <section class="rounded-xl border border-slate-200 bg-white px-5 py-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <AppBadge :color="status.color">{{ status.label }}</AppBadge>
          <p v-if="review.prepared_by" class="text-xs text-slate-500">Prepared by {{ review.prepared_by }}<span v-if="review.submitted_at"> · submitted {{ stamp(review.submitted_at) }}</span></p>
        </div>
        <div class="flex flex-wrap gap-2">
          <AppButton v-if="canSubmit" :disabled="submitBlocked" @click="dialog.kind = 'submit'">
            <PaperAirplaneIcon class="h-4 w-4" /> {{ review.status === 'returned' ? 'Resubmit for review' : 'Submit for committee review' }}
          </AppButton>
          <template v-if="canDecide">
            <AppButton variant="secondary" @click="dialog.kind = 'return'"><XCircleIcon class="h-4 w-4" /> Return</AppButton>
            <AppButton @click="dialog.kind = 'endorse'"><CheckCircleIcon class="h-4 w-4" /> Endorse</AppButton>
          </template>
          <AppButton v-if="canReopen" variant="secondary" @click="dialog.kind = 'reopen'"><ArrowPathIcon class="h-4 w-4" /> Reopen</AppButton>
        </div>
      </div>

      <p v-if="canSubmit && submitBlocked" class="mt-3 text-xs text-amber-700">
        {{ !committee.linked ? 'No committee is linked.' : committee.revoked ? 'The linked committee is revoked.' : 'The linked committee has no active members.' }}
        <Link :href="route('hazard.committee')" class="font-medium underline">Open Committee</Link>
      </p>

      <ol class="mt-6 grid grid-cols-4 gap-2" aria-label="Progress">
        <li v-for="(label, i) in steps" :key="label">
          <div class="h-1.5 rounded-full" :class="i <= stepIndex && (review.status !== 'draft' || i === 0 || (i === 1 && windowDone)) ? (review.status === 'endorsed' ? 'bg-emerald-500' : 'bg-indigo-600') : 'bg-slate-200'"></div>
          <p class="mt-1.5 text-xs font-medium" :class="i <= stepIndex ? 'text-slate-800' : 'text-slate-400'">{{ label }}</p>
        </li>
      </ol>
      <p v-if="review.status === 'endorsed'" class="mt-3 text-sm text-emerald-700">Endorsed on {{ stamp(review.endorsed_at) }}. The report is frozen as endorsed.</p>
      <p v-else-if="review.status === 'employee_review'" class="mt-3 text-sm text-slate-600">
        Employees are reviewing their statements<span v-if="deadlineText"> until {{ deadlineText }}</span>. Close the window on the
        <Link :href="feedbackHref" class="font-medium text-indigo-600 underline">Feedback tab</Link> before submitting to the committee.
      </p>
      <p v-else-if="review.status === 'under_review'" class="mt-3 text-sm text-slate-600">The report is frozen at the figures submitted. {{ endorsed }} of {{ review.signoffs.length }} members have endorsed.</p>
      <p v-else-if="review.status === 'returned'" class="mt-3 text-sm text-orange-700">A member returned this period — see the remarks below. Fix the figures, then resubmit.</p>
      <p v-else class="mt-3 text-sm text-slate-500">
        Check the Overview readiness list, then submit the period. Members are notified and the report is frozen while they review.
        <template v-if="!review.feedback">Want employees to check their own computation first? <Link :href="feedbackHref" class="font-medium text-indigo-600 underline">Send statements to employees</Link>.</template>
      </p>
    </section>

    <section v-if="review.feedback" class="rounded-xl border border-slate-200 bg-white px-5 py-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-sm font-semibold text-slate-900">Employee feedback</h2>
        <Link :href="feedbackHref" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">Open feedback</Link>
      </div>
      <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-5">
        <div><dt class="text-xs text-slate-500">Employees</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">{{ review.feedback.total }}</dd></div>
        <div><dt class="text-xs text-slate-500">Confirmed</dt><dd class="text-lg font-semibold tabular-nums text-emerald-700">{{ review.feedback.confirmed }}</dd></div>
        <div><dt class="text-xs text-slate-500">Concerns resolved</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">{{ review.feedback.resolved }}</dd></div>
        <div><dt class="text-xs text-slate-500">Open concerns</dt><dd class="text-lg font-semibold tabular-nums" :class="review.feedback.concern ? 'text-orange-600' : 'text-slate-900'">{{ review.feedback.concern }}</dd></div>
        <div><dt class="text-xs text-slate-500">No response</dt><dd class="text-lg font-semibold tabular-nums text-slate-900">{{ review.feedback.no_response + review.feedback.sent + review.feedback.viewed }}</dd></div>
      </dl>
    </section>

    <section v-if="review.signoffs.length" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <header class="border-b border-slate-100 px-5 py-3.5"><h2 class="text-sm font-semibold text-slate-900">Committee sign-off</h2></header>
      <ul class="divide-y divide-slate-100">
        <li v-for="s in review.signoffs" :key="s.user_id" class="flex gap-3 px-5 py-3.5">
          <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full"
            :class="s.decision === 'endorsed' ? 'bg-emerald-50 text-emerald-600' : s.decision === 'returned' ? 'bg-orange-50 text-orange-600' : 'bg-slate-100 text-slate-400'">
            <CheckCircleIcon v-if="s.decision === 'endorsed'" class="h-4 w-4" />
            <XCircleIcon v-else-if="s.decision === 'returned'" class="h-4 w-4" />
            <ClockIcon v-else class="h-4 w-4" />
          </span>
          <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-slate-900">{{ s.name }} <span class="font-normal text-slate-400">· {{ s.position }}</span></p>
            <p class="text-xs text-slate-500">
              {{ s.decision === 'endorsed' ? 'Endorsed' : s.decision === 'returned' ? 'Returned' : 'Awaiting decision' }}<span v-if="s.decided_at"> · {{ stamp(s.decided_at) }}</span>
            </p>
            <p v-if="s.remarks" class="mt-1.5 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ s.remarks }}</p>
          </div>
        </li>
      </ul>
    </section>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <header class="border-b border-slate-100 px-5 py-3.5"><h2 class="text-sm font-semibold text-slate-900">All periods</h2></header>
      <p v-if="!history.length" class="px-5 py-6 text-sm text-slate-400">No period has been submitted yet.</p>
      <div v-else class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b border-slate-100 text-xs font-semibold uppercase tracking-wide text-slate-500">
              <th class="px-5 py-2.5 text-left">Period</th><th class="px-3 py-2.5 text-left">Status</th>
              <th class="px-3 py-2.5 text-center">Endorsed</th><th class="px-3 py-2.5 text-left">Prepared by</th><th class="px-3 py-2.5"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="h in history" :key="h.id" class="hover:bg-slate-50">
              <td class="px-5 py-2.5 text-slate-800">{{ short(h.period_from) }} – {{ short(h.period_to) }} <AppBadge v-if="h.basis === 'advance'" color="blue">Advance</AppBadge></td>
              <td class="px-3 py-2.5"><AppBadge :color="(STATUS[h.status] ?? STATUS.draft).color">{{ (STATUS[h.status] ?? STATUS.draft).label }}</AppBadge></td>
              <td class="px-3 py-2.5 text-center tabular-nums text-slate-600">{{ h.total ? `${h.endorsed} / ${h.total}` : '—' }}</td>
              <td class="px-3 py-2.5 text-slate-600">{{ h.prepared_by ?? '—' }}</td>
              <td class="px-3 py-2.5"><AppActionCell><AppIconButton intent="open" :href="route('hazard.review', { date_from: h.period_from, date_to: h.period_to, ...(h.basis === 'advance' ? { basis: 'advance' } : {}) })" /></AppActionCell></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Submit -->
    <AppModal :show="dialog.kind === 'submit'" title="Submit for committee review" size="md" @close="close">
      <p class="text-sm text-slate-600">The report for <span class="font-medium text-slate-900">{{ periodLabel }}</span> <template v-if="basis === 'advance'">(advance computation, actual DTR up to {{ short(cut_off) }}) </template>will be frozen at its current figures and sent to the {{ committee.members }} committee members for endorsement. Remarks and DTR changes will not appear until it is reopened or returned.</p>
      <template #footer>
        <AppButton variant="secondary" @click="close">Cancel</AppButton>
        <AppButton :loading="submitForm.processing" @click="submitReview">Submit</AppButton>
      </template>
    </AppModal>

    <!-- Endorse -->
    <AppModal :show="dialog.kind === 'endorse'" title="Endorse this period" size="md" @close="close">
      <p class="mb-3 text-sm text-slate-600">You are endorsing the Hazard Report for {{ periodLabel }} as submitted.</p>
      <AppTextarea v-model="decideForm.remarks" label="Remarks (optional)" :rows="3" :error="decideForm.errors.remarks" />
      <template #footer>
        <AppButton variant="secondary" @click="close">Cancel</AppButton>
        <AppButton :loading="decideForm.processing" @click="decide('endorsed')">Endorse</AppButton>
      </template>
    </AppModal>

    <!-- Return -->
    <AppModal :show="dialog.kind === 'return'" title="Return for correction" size="md" @close="close">
      <p class="mb-3 text-sm text-slate-600">Say what needs correcting. The period goes back to the preparer and every sign-off is reset on resubmission.</p>
      <AppTextarea v-model="decideForm.remarks" label="What needs correcting" required :rows="4" :error="decideForm.errors.remarks" />
      <template #footer>
        <AppButton variant="secondary" @click="close">Cancel</AppButton>
        <AppButton :loading="decideForm.processing" @click="decide('returned')">Return</AppButton>
      </template>
    </AppModal>

    <!-- Reopen -->
    <AppModal :show="dialog.kind === 'reopen'" title="Reopen this period" size="md" @close="close">
      <p class="mb-3 text-sm text-slate-600">The period goes back to a draft and all sign-offs are cleared (they stay in the audit log). It will have to be submitted and endorsed again.</p>
      <AppTextarea v-model="reopenForm.reason" label="Reason" required :rows="3" :error="reopenForm.errors.reason" />
      <template #footer>
        <AppButton variant="secondary" @click="close">Cancel</AppButton>
        <AppButton :loading="reopenForm.processing" @click="reopen">Reopen</AppButton>
      </template>
    </AppModal>
  </HazardShell>
</template>
