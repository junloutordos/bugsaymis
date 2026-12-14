<script setup>
import { computed, reactive, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import HazardShell from './Partials/HazardShell.vue'
import FeedbackThread from './Partials/FeedbackThread.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { PaperAirplaneIcon, BellAlertIcon, CalendarDaysIcon, LockClosedIcon, ArrowPathIcon, EnvelopeIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  date_from: String, date_to: String,
  can_manage: Boolean, can_link: Boolean, can_reopen: Boolean,
  review: Object, summary: Object, filter: String, statements: Array, selected: Object,
  basis: { type: String, default: 'actual' }, cut_off: { type: String, default: null },
})

const month = computed(() => props.date_from.slice(0, 7))
const periodLabel = computed(() => new Date(`${props.date_from}T00:00:00`).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }))
const dayText = (v) => (v ? new Date(`${v}T00:00:00`).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' }) : '')
const basisQuery = computed(() => (props.basis === 'advance' ? { basis: 'advance', cut_off: props.cut_off } : {}))
const q = (extra = {}) => ({ month: month.value, ...basisQuery.value, ...extra })
const setMonth = (e) => e.target.value && router.get(route('hazard.feedback'), { month: e.target.value, ...(props.basis === 'advance' ? { basis: 'advance' } : {}) })

const STATUS = {
  sent:        { label: 'Sent',        color: 'slate' },
  viewed:      { label: 'Viewed',      color: 'blue' },
  confirmed:   { label: 'Confirmed',   color: 'green' },
  concern:     { label: 'Concern',     color: 'orange' },
  resolved:    { label: 'Resolved',    color: 'indigo' },
  no_response: { label: 'No response', color: 'slate' },
}
const tiles = computed(() => !props.summary ? [] : [
  { key: null, label: 'All', n: props.summary.total },
  { key: 'concern', label: 'Concerns', n: props.summary.concern, hot: props.summary.concern > 0 },
  { key: 'sent', label: 'Not opened', n: props.summary.sent },
  { key: 'viewed', label: 'Viewed', n: props.summary.viewed },
  { key: 'confirmed', label: 'Confirmed', n: props.summary.confirmed },
  { key: 'resolved', label: 'Resolved', n: props.summary.resolved },
  { key: 'no_response', label: 'No response', n: props.summary.no_response },
])
const filterBy = (key) => router.get(route('hazard.feedback'), q(key ? { status: key } : {}), { preserveScroll: true, preserveState: true })

const open = computed(() => props.review?.window_open)

// ── selection for republish ───────────────────────────────────────────────
const picked = ref([])
const togglePick = (id) => { picked.value = picked.value.includes(id) ? picked.value.filter((x) => x !== id) : [...picked.value, id] }

// ── dialogs ───────────────────────────────────────────────────────────────
const dialog = reactive({ kind: null })
const closeDialog = () => { dialog.kind = null }
const publishForm = useForm({ deadline: '' })
const extendForm = useForm({ deadline: '' })
const closeForm = useForm({ force: false })
const post = (url, data = {}, opts = {}) => router.post(url, data, { preserveScroll: true, onSuccess: closeDialog, ...opts })

const publish = () => publishForm.transform((d) => ({ period_from: props.date_from, period_to: props.date_to, deadline: d.deadline || null, ...basisQuery.value }))
  .post(route('hazard.statements.publish'), { preserveScroll: true, onSuccess: closeDialog })
const closeWindow = () => closeForm.post(route('hazard.statements.close', props.review.id), { preserveScroll: true, onSuccess: closeDialog })
const extend = () => extendForm.post(route('hazard.statements.extend', props.review.id), { preserveScroll: true, onSuccess: () => { extendForm.reset(); closeDialog() } })
const republish = () => post(route('hazard.statements.republish', props.review.id), { user_ids: picked.value }, { onSuccess: () => { picked.value = []; closeDialog() } })

// ── thread drawer ─────────────────────────────────────────────────────────
const openThread = (id) => router.get(route('hazard.feedback'), q({ ...(props.filter ? { status: props.filter } : {}), statement: id }), { preserveScroll: true, preserveState: true, only: ['selected', 'filter'] })
const closeThread = () => router.get(route('hazard.feedback'), q(props.filter ? { status: props.filter } : {}), { preserveScroll: true, preserveState: true, only: ['selected'] })
const evidenceHref = (m) => route('my-hazard.evidence', [props.selected.id, m.id])

const replyForm = useForm({ body: '' })
const decideForm = useForm({ decision: 'accepted', body: '' })
const sendReply = () => replyForm.post(route('hazard.statements.reply', props.selected.id), { preserveScroll: true, onSuccess: () => replyForm.reset() })
const sendDecision = () => decideForm.post(route('hazard.statements.decide', props.selected.id), { preserveScroll: true, onSuccess: () => decideForm.reset() })
const resend = (id) => router.post(route('hazard.statements.resend', id), {}, { preserveScroll: true })

const EMAIL = {
  sent:   { label: 'Emailed', color: 'green' },
  queued: { label: 'Queued', color: 'amber' },
  failed: { label: 'Failed', color: 'red' },
}
const fmt = (n) => Number(n).toLocaleString('en-PH', { maximumFractionDigits: 1 })
</script>

<template>
  <HazardShell title="Employee Feedback" :subtitle="`What employees said about their ${periodLabel} computation.`" active="feedback" :query="{ month }" :basis="basis" :cut-off="cut_off">
    <template #actions>
      <input type="month" :value="month" aria-label="Period" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400" @change="setMonth" />
    </template>

    <!-- Not published yet -->
    <section v-if="!review?.published" class="rounded-xl border border-slate-200 bg-white px-6 py-10 text-center">
      <PaperAirplaneIcon class="mx-auto h-9 w-9 text-slate-300" />
      <h2 class="mt-3 text-base font-semibold text-slate-900">Send statements to employees</h2>
      <p class="mx-auto mt-1 max-w-xl text-sm text-slate-500">
        Every plantilla employee on the roster gets their {{ periodLabel }} computation in-app and by email, and can confirm it or raise a concern before it goes to the committee.
      </p>
      <p v-if="review?.frozen" class="mx-auto mt-3 max-w-xl text-sm text-amber-700">This period is already with the committee, so statements can no longer be sent.</p>
      <AppButton v-else-if="can_manage" class="mt-5" @click="dialog.kind = 'publish'"><PaperAirplaneIcon class="h-4 w-4" /> Publish to employees</AppButton>
      <p v-else class="mt-3 text-sm text-slate-400">You can view feedback here once HR publishes the statements.</p>
    </section>

    <template v-else>
      <!-- Window status + actions -->
      <section class="rounded-xl border border-slate-200 bg-white px-5 py-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div class="flex flex-wrap items-center gap-3">
            <AppBadge :color="open ? 'green' : 'slate'">{{ open ? 'Open for feedback' : 'Closed' }}</AppBadge>
            <p v-if="review.deadline" class="text-sm text-slate-600">
              {{ open ? 'Employees can respond until' : 'Deadline was' }} <span class="font-medium text-slate-900">{{ dayText(review.deadline) }}</span>
            </p>
          </div>
          <div v-if="can_manage && !review.frozen" class="flex flex-wrap gap-2">
            <template v-if="open">
              <AppButton variant="secondary" size="sm" :disabled="!picked.length" @click="dialog.kind = 'republish'"><ArrowPathIcon class="h-4 w-4" /> Republish selected<span v-if="picked.length"> ({{ picked.length }})</span></AppButton>
              <AppButton variant="secondary" size="sm" @click="post(route('hazard.statements.remind', review.id))"><BellAlertIcon class="h-4 w-4" /> Remind</AppButton>
              <AppButton variant="secondary" size="sm" @click="dialog.kind = 'extend'"><CalendarDaysIcon class="h-4 w-4" /> Extend</AppButton>
              <AppButton size="sm" @click="dialog.kind = 'close'"><LockClosedIcon class="h-4 w-4" /> Close window</AppButton>
            </template>
            <AppButton v-else variant="secondary" size="sm" @click="dialog.kind = 'extend'"><CalendarDaysIcon class="h-4 w-4" /> Reopen window</AppButton>
          </div>
        </div>
        <p v-if="!open && !review.frozen" class="mt-2 text-xs text-slate-500">The window is closed. Submit the period to the committee from the Review tab.</p>
      </section>

      <!-- Status tiles = filters -->
      <ul class="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
        <li v-for="t in tiles" :key="t.label">
          <button type="button" class="w-full rounded-xl border px-3 py-2.5 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="(filter ?? null) === t.key ? 'border-indigo-600 bg-indigo-50/50' : 'border-slate-200 bg-white hover:border-slate-300'"
            @click="filterBy(t.key)">
            <p class="text-xs text-slate-500">{{ t.label }}</p>
            <p class="mt-0.5 text-xl font-semibold tabular-nums" :class="t.hot ? 'text-orange-600' : 'text-slate-900'">{{ t.n }}</p>
          </button>
        </li>
      </ul>

      <!-- Employees -->
      <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <p v-if="!statements.length" class="px-5 py-8 text-center text-sm text-slate-400">No employees match this filter.</p>
        <div v-else class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="border-b border-slate-100 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th v-if="open && can_manage" class="w-10 px-4 py-2.5"><span class="sr-only">Select</span></th>
                <th class="px-3 py-2.5 text-left">Employee</th>
                <th class="px-3 py-2.5 text-left">Status</th>
                <th class="px-3 py-2.5 text-right">Days</th>
                <th class="px-3 py-2.5 text-left">Email</th>
                <th class="px-3 py-2.5"><span class="sr-only">Actions</span></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="s in statements" :key="s.id" class="hover:bg-slate-50" :class="selected?.id === s.id ? 'bg-indigo-50/40' : ''">
                <td v-if="open && can_manage" class="px-4 py-2.5">
                  <input type="checkbox" :checked="picked.includes(s.user_id)" :aria-label="`Select ${s.name}`" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="togglePick(s.user_id)" />
                </td>
                <td class="min-w-[10rem] px-3 py-2.5">
                  <p class="font-medium text-slate-900">{{ s.name }}</p>
                  <p class="text-xs text-slate-500">{{ s.position }}</p>
                </td>
                <td class="whitespace-nowrap px-3 py-2.5">
                  <AppBadge :color="STATUS[s.status].color">{{ STATUS[s.status].label }}</AppBadge>
                  <span v-if="s.revision > 1" class="ml-1.5 text-[11px] text-slate-400">rev {{ s.revision }}</span>
                </td>
                <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums text-slate-700">{{ fmt(s.exposure_days) }} · {{ Math.round(s.rate * 100) }}%</td>
                <td class="whitespace-nowrap px-3 py-2.5">
                  <span v-if="!s.has_email" class="text-xs text-slate-400">No email</span>
                  <AppBadge v-else-if="s.email_status" :color="EMAIL[s.email_status].color" :title="s.email_error">{{ EMAIL[s.email_status].label }}</AppBadge>
                  <span v-else class="text-xs text-slate-400">—</span>
                </td>
                <td class="px-3 py-2.5">
                  <div class="flex items-center justify-end gap-1.5">
                    <button v-if="can_manage && s.has_email" type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Resend email to ${s.name}`" title="Resend email" @click="resend(s.id)">
                      <EnvelopeIcon class="h-4 w-4" />
                    </button>
                    <AppButton variant="secondary" size="sm" @click="openThread(s.id)">Open</AppButton>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>

    <!-- Thread drawer -->
    <Teleport to="body">
      <div v-if="selected" class="fixed inset-0 z-40 flex justify-end">
        <div class="absolute inset-0 bg-slate-900/30" @click="closeThread" />
        <aside class="relative flex h-full w-full max-w-md flex-col bg-white shadow-xl" role="dialog" aria-modal="true" :aria-label="`Feedback from ${selected.name}`">
          <header class="flex items-start justify-between gap-3 border-b border-slate-100 px-5 py-4">
            <div class="min-w-0">
              <p class="truncate text-sm font-semibold text-slate-900">{{ selected.name }}</p>
              <p class="truncate text-xs text-slate-500">{{ selected.position }}</p>
              <div class="mt-2 flex items-center gap-2">
                <AppBadge :color="STATUS[selected.status].color">{{ STATUS[selected.status].label }}</AppBadge>
                <span class="text-xs text-slate-500">{{ fmt(selected.row.low_days ?? selected.row.high_days ?? 0) }} of {{ selected.row.working_days }} days · {{ Math.round((selected.row.rate ?? 0) * 100) }}%</span>
              </div>
            </div>
            <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" aria-label="Close" @click="closeThread"><XMarkIcon class="h-5 w-5" /></button>
          </header>

          <div class="flex-1 overflow-y-auto px-5 py-4"><FeedbackThread :messages="selected.messages" :evidence-href="evidenceHref" /></div>

          <footer v-if="can_manage" class="space-y-4 border-t border-slate-100 bg-slate-50/50 px-5 py-4">
            <form v-if="selected.status === 'concern'" class="space-y-2" @submit.prevent="sendDecision">
              <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Decide on the concern</p>
              <div class="flex gap-1.5">
                <button v-for="d in [['accepted', 'Accept'], ['adjusted', 'Adjust'], ['declined', 'Decline']]" :key="d[0]" type="button" :aria-pressed="decideForm.decision === d[0]"
                  class="flex-1 rounded-lg border px-2 py-1.5 text-xs font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                  :class="decideForm.decision === d[0] ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300'"
                  @click="decideForm.decision = d[0]">{{ d[1] }}</button>
              </div>
              <AppTextarea v-model="decideForm.body" :rows="2" placeholder="Explain your decision to the employee…" :error="decideForm.errors.body" />
              <div class="flex justify-end"><AppButton type="submit" size="sm" :loading="decideForm.processing" :disabled="decideForm.body.trim().length < 5">Send decision</AppButton></div>
            </form>
            <form class="space-y-2" @submit.prevent="sendReply">
              <AppTextarea v-model="replyForm.body" :rows="2" placeholder="Write a reply…" :error="replyForm.errors.body" />
              <div class="flex justify-end"><AppButton type="submit" variant="secondary" size="sm" :loading="replyForm.processing" :disabled="replyForm.body.trim().length < 2">Reply</AppButton></div>
            </form>
          </footer>
        </aside>
      </div>
    </Teleport>

    <!-- Publish -->
    <AppModal :show="dialog.kind === 'publish'" title="Publish to employees" size="md" @close="closeDialog">
      <p class="text-sm text-slate-600">Every plantilla employee on the roster will get their <span class="font-medium text-slate-900">{{ periodLabel }}</span> <template v-if="basis === 'advance'">advance </template>computation in-app and by email. The report is not frozen yet; you can still fix remarks and republish individual statements.</p>
      <div class="mt-4">
        <label class="text-sm font-medium text-slate-700" for="deadline">Respond by <span class="font-normal text-slate-400">(optional, default 3 working days)</span></label>
        <input id="deadline" v-model="publishForm.deadline" type="date" class="mt-1 block w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <p v-if="publishForm.errors.deadline" class="mt-1 text-xs text-red-600">{{ publishForm.errors.deadline }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="closeDialog">Cancel</AppButton>
        <AppButton :loading="publishForm.processing" @click="publish">Send statements</AppButton>
      </template>
    </AppModal>

    <!-- Extend / reopen -->
    <AppModal :show="dialog.kind === 'extend'" :title="open ? 'Extend the deadline' : 'Reopen the window'" size="md" @close="closeDialog">
      <label class="text-sm font-medium text-slate-700" for="newdeadline">New deadline</label>
      <input id="newdeadline" v-model="extendForm.deadline" type="date" class="mt-1 block w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <p v-if="extendForm.errors.deadline" class="mt-1 text-xs text-red-600">{{ extendForm.errors.deadline }}</p>
      <template #footer>
        <AppButton variant="secondary" @click="closeDialog">Cancel</AppButton>
        <AppButton :loading="extendForm.processing" :disabled="!extendForm.deadline" @click="extend">Save</AppButton>
      </template>
    </AppModal>

    <!-- Close -->
    <AppModal :show="dialog.kind === 'close'" title="Close the employee review" size="md" @close="closeDialog">
      <p class="text-sm text-slate-600">Anyone who has not responded will be marked <span class="font-medium text-slate-900">No response</span>. Then you can submit the period to the committee.</p>
      <label v-if="summary?.concern" class="mt-4 flex items-start gap-2 rounded-lg bg-orange-50 px-3 py-2.5 text-sm text-orange-900">
        <input v-model="closeForm.force" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-orange-300 text-orange-600 focus:ring-orange-500" />
        <span>{{ summary.concern }} concern{{ summary.concern === 1 ? ' is' : 's are' }} still unanswered. Close anyway.</span>
      </label>
      <template #footer>
        <AppButton variant="secondary" @click="closeDialog">Cancel</AppButton>
        <AppButton :loading="closeForm.processing" :disabled="summary?.concern > 0 && !closeForm.force" @click="closeWindow">Close window</AppButton>
      </template>
    </AppModal>

    <!-- Republish -->
    <AppModal :show="dialog.kind === 'republish'" title="Republish selected statements" size="md" @close="closeDialog">
      <p class="text-sm text-slate-600">{{ picked.length }} statement{{ picked.length === 1 ? '' : 's' }} will be regenerated from the current report (including your remarks) and sent again as a new revision. Their previous response is kept in the conversation.</p>
      <template #footer>
        <AppButton variant="secondary" @click="closeDialog">Cancel</AppButton>
        <AppButton @click="republish">Republish</AppButton>
      </template>
    </AppModal>
  </HazardShell>
</template>
