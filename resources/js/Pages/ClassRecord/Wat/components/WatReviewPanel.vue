<script setup>
// Weekly Assessment Tracker review workflow: status, signature stepper, comment thread, and the
// Homeroom Coordinator's actions (request revisions / review & sign). Read-only for everyone else.
import { ref, computed } from 'vue'
import { router, Link } from '@inertiajs/vue3'
import WatStepper from './WatStepper.vue'
import WatSignModal from './WatSignModal.vue'
import {
  LockClosedIcon, PencilSquareIcon, ChatBubbleLeftEllipsisIcon, PaperAirplaneIcon, ClockIcon,
  CheckBadgeIcon, ArrowUturnLeftIcon, ExclamationTriangleIcon, InboxArrowDownIcon, Square3Stack3DIcon,
  SparklesIcon, ShieldCheckIcon, ArrowPathIcon,
} from '@heroicons/vue/24/outline'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({
  workflow:     { type: Object, required: true },
  sectionId:    { type: Number, required: true },
  sectionLabel: { type: String, default: '' },
  weekStart:    { type: String, required: true },
  weekLabel:    { type: String, default: '' },
  totals:       { type: Object, default: null },   // wat.totals — shown in the sign sheet
})

const wf = computed(() => props.workflow)

// ── Time helpers ─────────────────────────────────────────────────────────────
const fmtDate = iso => new Date(iso).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })
const fmtDateTime = iso => new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
function ago(iso) {
  const s = Math.max(1, Math.round((Date.now() - new Date(iso).getTime()) / 1000))
  if (s < 60) return 'just now'
  if (s < 3600) return `${Math.floor(s / 60)}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}

// ── Deadline chip ────────────────────────────────────────────────────────────
const fmtDeadline = iso => new Date(iso).toLocaleString('en-PH', { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
const deadline = computed(() => {
  // Once the coordinator has signed, the clock that matters is the ACIDAA's.
  const awaitingAcidaa = wf.value.status === 'coordinator_reviewed'
  const d = awaitingAcidaa ? wf.value.acidaa_deadline : wf.value.deadline
  const who = awaitingAcidaa ? 'ACIDAA review' : 'Coordinator review'
  const at = new Date(d.at)
  const label = fmtDeadline(d.at)
  if (wf.value.locked && !awaitingAcidaa) return { tone: 'emerald', text: wf.value.status === 'approved' ? 'Approved' : 'Signed by the coordinator', icon: CheckBadgeIcon }
  if (d.overdue) return { tone: 'rose', text: `Past due — ${who} was due ${label}; you can still submit`, icon: ExclamationTriangleIcon }
  const hours = (at.getTime() - Date.now()) / 3600000
  if (hours <= 24) return { tone: 'amber', text: `Due in ${Math.max(1, Math.round(hours))}h — ${label}`, icon: ClockIcon }
  return { tone: 'indigo', text: `${who} due ${label}`, icon: ClockIcon }
})
const chipTone = {
  emerald: 'bg-emerald-400/20 text-emerald-50 ring-emerald-300/40',
  rose:    'bg-rose-400/25 text-rose-50 ring-rose-200/40',
  amber:   'bg-amber-300/25 text-amber-50 ring-amber-200/40',
  indigo:  'bg-white/15 text-white ring-white/30',
}

// ── Comments ─────────────────────────────────────────────────────────────────
const kindMeta = {
  comment: { label: 'Revision request', bubble: 'border-amber-200 bg-amber-50/70', chip: 'bg-amber-100 text-amber-700', icon: PencilSquareIcon },
  return:  { label: 'Returned',         bubble: 'border-rose-200 bg-rose-50/70',   chip: 'bg-rose-100 text-rose-700',   icon: ArrowUturnLeftIcon },
  note:    { label: 'Sign-off remark',  bubble: 'border-slate-200 bg-slate-50',    chip: 'bg-slate-200 text-slate-600', icon: ChatBubbleLeftEllipsisIcon },
  reschedule: { label: 'Reschedule',    bubble: 'border-sky-200 bg-sky-50/70',     chip: 'bg-sky-100 text-sky-700',     icon: ArrowPathIcon },
}
const avatarGradients = ['from-indigo-500 to-violet-500', 'from-sky-500 to-indigo-500', 'from-emerald-500 to-teal-500', 'from-amber-500 to-orange-500', 'from-rose-500 to-pink-500']
const avatarClass = name => avatarGradients[[...(name || '?')].reduce((a, c) => a + c.charCodeAt(0), 0) % avatarGradients.length]
const initials = n => (n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()

const body = ref('')
const sending = ref(false)
function sendComment() {
  const text = body.value.trim()
  if (!text || sending.value) return
  sending.value = true
  router.post(route('class-records.wat.comment'),
    { section_id: props.sectionId, week_start: props.weekStart, body: text },
    {
      preserveScroll: true,
      onSuccess: () => { body.value = '' },
      onFinish: () => { sending.value = false },
    })
}

// ── Signing ──────────────────────────────────────────────────────────────────
const signMode = ref(null)         // 'one' | 'all' | null
const signing = ref(false)
const signError = ref('')

const signSummary = computed(() => {
  const rows = [
    { label: 'Section', value: signMode.value === 'all' ? `${wf.value.batch.count} sections` : props.sectionLabel },
    { label: 'Week', value: props.weekLabel },
  ]
  if (signMode.value === 'one' && props.totals) {
    rows.push({ label: 'Plotted', value: `${props.totals.graded} graded · ${props.totals.major} major` })
  }
  if (signMode.value === 'all') rows.push({ label: 'Covers', value: wf.value.batch.sections.join(', ') })
  return rows
})

function confirmSign({ pin, remarks }) {
  signing.value = true
  signError.value = ''
  const all = signMode.value === 'all'
  router.post(
    route(all ? 'class-records.wat.coordinator-review-all' : 'class-records.wat.coordinator-review'),
    all ? { week_start: props.weekStart, pin } : { section_id: props.sectionId, week_start: props.weekStart, pin, remarks },
    {
      preserveScroll: true,
      onSuccess: () => { signMode.value = null },
      onError: errs => { signError.value = errs?.pin || Object.values(errs ?? {})[0] || 'Could not sign this WAT.' },
      onFinish: () => { signing.value = false },
    },
  )
}

// ── Reschedule requests ──────────────────────────────────────────────────────
const fmtDay = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })
const pendingRequests = computed(() => (wf.value.reschedules ?? []).filter(r => r.status === 'pending'))
const recentRequests = computed(() => (wf.value.reschedules ?? []).filter(r => r.status !== 'pending').slice(0, 5))
const deciding = ref(null)
const rejecting = ref(null)
const rejectReason = ref('')

async function accept(r) {
  if (deciding.value) return
  if (!(await confirmAction({ title: 'Accept this reschedule?', text: 'The assessment will move to the new date and the teacher will be notified.', confirmText: 'Accept' }))) return
  deciding.value = r.id
  router.post(route('class-records.wat.reschedules.accept', r.id), {}, { preserveScroll: true, onFinish: () => { deciding.value = null } })
}
function reject(r) {
  const reason = rejectReason.value.trim()
  if (!reason || deciding.value) return
  deciding.value = r.id
  router.post(route('class-records.wat.reschedules.reject', r.id), { reason }, {
    preserveScroll: true,
    onSuccess: () => { rejecting.value = null; rejectReason.value = '' },
    onFinish: () => { deciding.value = null },
  })
}
const generating = ref(false)
function generateRevision() {
  if (generating.value) return
  generating.value = true
  router.post(route('class-records.wat.generate-revision'), { section_id: props.sectionId, week_start: props.weekStart }, {
    preserveScroll: true,
    onFinish: () => { generating.value = false },
  })
}

const verifyUrl = token => route('document.verify', token)
const showReturned = computed(() => wf.value.returned && wf.value.status === 'in_review')
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200/70 bg-white shadow-sm ring-1 ring-slate-900/[0.02]">

    <!-- Header band -->
    <header class="relative overflow-hidden bg-indigo-600 px-5 py-4 text-white">
      <div class="relative flex flex-wrap items-center gap-x-4 gap-y-2">
        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-white/15 ring-1 ring-white/25 backdrop-blur">
          <ShieldCheckIcon class="h-5 w-5" />
        </span>
        <div class="min-w-0">
          <h3 class="text-sm font-semibold leading-tight">Review workflow</h3>
          <p class="text-xs text-white/75">Homeroom Coordinator → ACIDAA → CID Chief · e-signed at every step</p>
        </div>
        <div class="flex-1" />
        <span :class="['inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[11px] font-semibold ring-1 backdrop-blur', chipTone[deadline.tone]]">
          <component :is="deadline.icon" class="h-3.5 w-3.5" /> {{ deadline.text }}
        </span>
        <span class="inline-flex items-center gap-1.5 rounded-full bg-white px-3 py-1 text-[11px] font-bold text-indigo-700 shadow-sm">
          <span :class="['h-1.5 w-1.5 rounded-full', wf.locked ? 'bg-emerald-500' : (wf.revision_window ? 'bg-amber-500' : 'bg-slate-400')]" />
          {{ wf.status_label }}
          <span v-if="wf.revision_no > 0" class="font-medium text-indigo-400">· Revision {{ wf.revision_no }}</span>
          <span v-else-if="wf.cycle > 1" class="font-medium text-indigo-400">· Round {{ wf.cycle }}</span>
        </span>
      </div>
    </header>

    <!-- Context banners -->
    <div class="space-y-2 px-5 pt-4 empty:hidden">
      <div v-if="wf.locked" class="flex items-start gap-2.5 rounded-xl border border-indigo-100 bg-indigo-50/70 px-3.5 py-2.5 text-xs text-indigo-800">
        <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span><strong>Locked for teachers.</strong> This week was reviewed and signed by the Homeroom Coordinator, so dates and the list of assessments can no longer be changed. Teachers may still correct an assessment's title or max score — those edits are noted on this review and do not need a re-review. The ACIDAA or CID Chief can return it for revision.</span>
      </div>
      <div v-else-if="wf.revision_window" class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-800">
        <SparklesIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span><strong>Revisions requested.</strong> Teachers can change dates and update entries for this week — even past the Wednesday cutoff — until the coordinator marks it reviewed.</span>
      </div>
      <div v-if="wf.status === 'amended'" class="flex items-start gap-2.5 rounded-xl border border-sky-200 bg-sky-50 px-3.5 py-2.5 text-xs text-sky-800">
        <ArrowPathIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span><strong>Revision {{ wf.revision_no }} generated.</strong> Reschedules were accepted in this week. Review the updated WAT and sign it to send it back through the ACIDAA and the CID Chief. Teachers stay locked.</span>
      </div>
      <div v-if="wf.revision_pending && wf.status !== 'amended'" class="flex flex-wrap items-center gap-3 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-800">
        <ArrowPathIcon class="h-4 w-4 shrink-0" />
        <span class="min-w-0 flex-1"><strong>Assessments were rescheduled after this week was signed.</strong> The ACIDAA and CID Chief cannot approve it until the coordinator generates and signs the updated WAT.</span>
        <button v-if="wf.can_generate" type="button" :disabled="generating"
          class="rounded-lg bg-amber-600 px-3 py-1.5 font-semibold text-white shadow-sm transition hover:bg-amber-700 disabled:opacity-50"
          @click="generateRevision">{{ generating ? 'Generating…' : 'Generate updated WAT' }}</button>
      </div>
      <div v-if="showReturned" class="flex items-start gap-2.5 rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-800">
        <ArrowUturnLeftIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span><strong>Returned by {{ wf.returned.by }}</strong> · {{ fmtDateTime(wf.returned.at) }}<span v-if="wf.returned.reason"> — “{{ wf.returned.reason }}”</span></span>
      </div>
      <div v-if="wf.can_act_in_inbox" class="flex flex-wrap items-center gap-3 rounded-xl border border-indigo-100 bg-gradient-to-r from-indigo-50 to-violet-50 px-3.5 py-2.5 text-xs text-indigo-800">
        <InboxArrowDownIcon class="h-4 w-4 shrink-0" />
        <span class="flex-1"><strong>Your signature is needed on this week.</strong> Review and sign it from the Approvals Inbox.</span>
        <Link :href="route('approvals.inbox')" class="rounded-lg bg-indigo-600 px-3 py-1.5 font-semibold text-white shadow-sm transition hover:bg-indigo-700">Open Approvals Inbox</Link>
      </div>
    </div>

    <!-- Reschedule requests -->
    <div v-if="pendingRequests.length || recentRequests.length" class="mx-5 mt-4 rounded-xl border border-slate-200">
      <div class="flex items-center gap-2 border-b border-slate-100 px-4 py-2.5">
        <ArrowPathIcon class="h-4 w-4 text-slate-400" />
        <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Reschedule requests</h4>
        <span v-if="pendingRequests.length" class="rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-bold text-amber-700">{{ pendingRequests.length }} waiting</span>
      </div>
      <ul class="divide-y divide-slate-100">
        <li v-for="r in [...pendingRequests, ...recentRequests]" :key="r.id" class="px-4 py-3">
          <div class="flex flex-wrap items-start gap-x-4 gap-y-2">
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-slate-800">{{ r.subject }} — {{ r.title }}</p>
              <p class="text-xs text-slate-600">{{ r.teacher }} · {{ fmtDay(r.from_date) }} → <strong>{{ fmtDay(r.to_date) }}</strong></p>
              <p class="text-xs text-slate-500">{{ r.reason }}<template v-if="r.note"> — {{ r.note }}</template></p>
              <p v-if="r.status === 'rejected'" class="text-xs text-rose-600">Declined by {{ r.decided_by }}<template v-if="r.decision_note">: {{ r.decision_note }}</template></p>
              <p v-else-if="r.status === 'accepted'" class="text-xs text-emerald-600">Accepted by {{ r.decided_by }}</p>
            </div>
            <div v-if="r.can_decide" class="flex shrink-0 gap-2">
              <button type="button" :disabled="deciding === r.id"
                class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50"
                @click="accept(r)">Accept</button>
              <button type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600 transition hover:bg-slate-50"
                @click="rejecting = rejecting === r.id ? null : r.id; rejectReason = ''">Decline</button>
            </div>
            <span v-else-if="r.status === 'pending'" class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-700">Waiting for the coordinator</span>
          </div>
          <div v-if="rejecting === r.id" class="mt-2 flex gap-2">
            <input v-model="rejectReason" type="text" maxlength="500" placeholder="Why is this declined? The teacher sees this."
              class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" @keydown.enter="reject(r)" />
            <button type="button" :disabled="!rejectReason.trim() || deciding === r.id"
              class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-rose-700 disabled:opacity-40"
              @click="reject(r)">Decline request</button>
          </div>
        </li>
      </ul>
    </div>

    <!-- Stepper -->
    <div class="px-5 pb-2 pt-5">
      <WatStepper :steps="wf.timeline" :verify-url="verifyUrl" />
    </div>

    <!-- Thread + actions -->
    <div class="grid gap-0 border-t border-slate-100 lg:grid-cols-5">

      <!-- Thread -->
      <div class="border-b border-slate-100 p-5 lg:col-span-3 lg:border-b-0 lg:border-r">
        <div class="mb-3 flex items-center gap-2">
          <ChatBubbleLeftEllipsisIcon class="h-4 w-4 text-slate-400" />
          <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500">Coordinator comments</h4>
          <span v-if="wf.comments.length" class="rounded-full bg-slate-100 px-1.5 py-0.5 text-[11px] font-bold text-slate-500">{{ wf.comments.length }}</span>
        </div>

        <ul v-if="wf.comments.length" class="max-h-80 space-y-3 overflow-y-auto pr-1">
          <li v-for="c in wf.comments" :key="c.id" class="flex gap-3">
            <span :class="['flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-gradient-to-br text-[11px] font-bold text-white shadow-sm', avatarClass(c.author)]">{{ initials(c.author) }}</span>
            <div :class="['min-w-0 flex-1 rounded-xl rounded-tl-md border px-3.5 py-2.5', (kindMeta[c.kind] ?? kindMeta.comment).bubble]">
              <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <span class="text-xs font-semibold text-slate-800">{{ c.author }}</span>
                <span :class="['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold', (kindMeta[c.kind] ?? kindMeta.comment).chip]">
                  <component :is="(kindMeta[c.kind] ?? kindMeta.comment).icon" class="h-3 w-3" /> {{ (kindMeta[c.kind] ?? kindMeta.comment).label }}
                </span>
                <span v-if="c.cycle > 1" class="text-[10px] text-slate-400">Round {{ c.cycle }}</span>
                <span class="ml-auto text-[11px] text-slate-400" :title="fmtDateTime(c.at)">{{ ago(c.at) }}</span>
              </div>
              <p class="mt-1 whitespace-pre-line text-sm leading-relaxed text-slate-700">{{ c.body }}</p>
            </div>
          </li>
        </ul>
        <div v-else class="flex flex-col items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50/50 px-4 py-8 text-center">
          <span class="mb-2 flex h-10 w-10 items-center justify-center rounded-full bg-white text-slate-300 shadow-sm ring-1 ring-slate-100"><ChatBubbleLeftEllipsisIcon class="h-5 w-5" /></span>
          <p class="text-sm font-medium text-slate-500">No comments yet</p>
          <p class="mt-0.5 max-w-xs text-xs text-slate-400">When the coordinator asks for changes, the request and the teachers' revisions are tracked here.</p>
        </div>

        <!-- Composer -->
        <div v-if="wf.can_comment" class="mt-4 rounded-xl border border-slate-200 bg-white p-2 shadow-sm focus-within:border-indigo-300 focus-within:ring-2 focus-within:ring-indigo-500/15">
          <textarea v-model="body" rows="2" maxlength="2000" placeholder="Ask the teachers to revise — what should change, and for which subject?"
            class="w-full resize-none border-0 bg-transparent px-2 py-1.5 text-sm text-slate-800 placeholder-slate-300 focus:outline-none focus:ring-0" @keydown.meta.enter="sendComment" @keydown.ctrl.enter="sendComment" />
          <div class="flex items-center justify-between gap-2 px-1 pt-1">
            <p class="text-[11px] text-slate-400">Teachers are notified by bell and email, and can edit this week until you sign.</p>
            <button type="button" :disabled="!body.trim() || sending"
              class="inline-flex items-center gap-1.5 rounded-lg bg-amber-500 px-3 py-1.5 text-xs font-semibold text-white shadow-sm shadow-amber-500/30 transition hover:bg-amber-600 active:scale-[0.98] disabled:cursor-not-allowed disabled:opacity-40"
              @click="sendComment">
              <PaperAirplaneIcon class="h-3.5 w-3.5" /> {{ sending ? 'Sending…' : 'Request revisions' }}
            </button>
          </div>
        </div>
      </div>

      <!-- Actions -->
      <div class="flex flex-col gap-3 bg-gradient-to-b from-slate-50/80 to-white p-5 lg:col-span-2">
        <h4 class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">
          <CheckBadgeIcon class="h-4 w-4 text-slate-400" /> Your action
        </h4>

        <template v-if="wf.can_sign">
          <p class="text-sm leading-relaxed text-slate-600">
            Happy with this week's plot? Sign it as <strong class="text-slate-800">reviewed</strong>. Your e-signature goes on the printed WAT, teachers are locked out, and it moves to the ACIDAA.
          </p>
          <div v-if="wf.parity_gaps?.length" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
            <p class="font-semibold">Cannot sign yet: the same assessment must fall on the same day in every section the teacher handles.</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-4">
              <li v-for="gap in wf.parity_gaps" :key="gap">{{ gap }}</li>
            </ul>
          </div>
          <button type="button" :disabled="wf.parity_gaps?.length > 0"
            class="inline-flex items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 active:scale-[0.99] disabled:cursor-not-allowed disabled:opacity-50"
            @click="signMode = 'one'">
            <CheckBadgeIcon class="h-5 w-5" /> Mark reviewed &amp; sign
          </button>
          <button v-if="wf.batch.count > 1" type="button" :disabled="wf.parity_gaps?.length > 0"
            class="disabled:cursor-not-allowed disabled:opacity-50 inline-flex items-center justify-center gap-2 rounded-xl border border-indigo-200 bg-white px-4 py-2.5 text-sm font-semibold text-indigo-700 shadow-sm transition hover:border-indigo-300 hover:bg-indigo-50 active:scale-[0.99]"
            @click="signMode = 'all'">
            <Square3Stack3DIcon class="h-4 w-4" /> Review &amp; sign all {{ wf.batch.count }} of my sections
          </button>
        </template>

        <div v-else class="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed border-slate-200 bg-white/70 px-4 py-6 text-center">
          <span class="mb-2 flex h-10 w-10 items-center justify-center rounded-full bg-slate-100 text-slate-400">
            <LockClosedIcon v-if="wf.locked" class="h-5 w-5" />
            <ClockIcon v-else class="h-5 w-5" />
          </span>
          <p class="text-sm font-medium text-slate-600">{{ wf.locked ? 'Nothing needed from you here' : 'Waiting for the Homeroom Coordinator' }}</p>
          <p class="mt-0.5 text-xs text-slate-400">
            <template v-if="wf.coordinator">Coordinator: {{ wf.coordinator.name }}</template>
            <template v-else>No Homeroom Coordinator is assigned to this section.</template>
          </p>
        </div>
      </div>
    </div>

    <WatSignModal
      :show="signMode !== null"
      :title="signMode === 'all' ? 'Sign all my sections' : 'Mark WAT as reviewed'"
      :subtitle="signMode === 'all' ? 'One PIN, one signature per section' : 'Your e-signature will be affixed'"
      :summary="signSummary"
      consequence="Once signed, teachers can no longer change this week's dates or entries. Only the ACIDAA or CID Chief can send it back."
      :has-pin="wf.has_pin"
      :signature-uri="wf.signature_uri"
      :loading="signing"
      :server-error="signError"
      :with-remarks="signMode === 'one'"
      confirm-label="Sign & lock"
      @confirm="confirmSign"
      @cancel="signMode = null; signError = ''" />
  </section>
</template>
