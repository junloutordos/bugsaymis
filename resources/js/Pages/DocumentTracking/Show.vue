<script setup>
import { ref, computed } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBreadcrumb from '@/Components/AppBreadcrumb.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import axios from 'axios'
import { fmtDates } from '@/Composables/planningFormat.js'
import { confirmAction, notifyError } from '@/Composables/useConfirm.js'
import { userDisplayName } from '@/Utils/userDisplay.js'
import { badgeBase, statusBadgeClass, priorityBadgeClass, originBadgeClass, routingStatusBadgeClass } from '@/Composables/useStatusBadge.js'
import {
  LockClosedIcon, ExclamationTriangleIcon,
  CheckCircleIcon, ClockIcon, ArrowRightIcon,
  PaperClipIcon, PencilSquareIcon, EnvelopeIcon, EyeIcon, DocumentCheckIcon,
  UserIcon, ArrowTopRightOnSquareIcon, MagnifyingGlassIcon,
  ClipboardDocumentListIcon, PrinterIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  document:              Object,
  users:                 Array,
  documentTypes:         Array,
  isAdmin:               Boolean,
  currentUserId:         Number,
  routingChain:          Array,
  originalSender:        Object,
  latestActionTaker:     Object,
  canCompleteAsReceiver: Boolean,
  canCompleteAndFile:    Boolean,
  slipActions:           { type: Array, default: () => [] },
  routingSlip:           { type: Object, default: null },
  canPrintSlip:          Boolean,
  officeDispatches:      { type: Array, default: () => [] },
  offices:               { type: Array, default: () => [] },
  canResendOffice:       Boolean,
  canResendEmail:        Boolean,
  canReplaceSlipScan:    Boolean,
  calendar:              { type: Object, default: null },
})

const page = usePage()
const uid  = computed(() => props.currentUserId ?? page.props.auth?.user?.id)

const breadcrumbItems = computed(() => [
  { label: 'Document Tracking', href: route('document-tracking.index') },
  { label: props.document.is_personal ? 'Personal item' : props.document.tracking_no },
])

// ── Active routing step for current user ──────────────────────────────────
const myActiveRouting = computed(() =>
  props.document.routings?.find(r =>
    r.receiver?.id === uid.value &&
    ['Pending', 'Received'].includes(r.status)
  )
)

// External-document staged flow: ocd_review → records_dispatch → recipient
const myStage   = computed(() => myActiveRouting.value?.stage ?? null)
const slipStage = computed(() => ['ocd_review', 'records_dispatch'].includes(myStage.value))

const isCompleted   = computed(() => props.document.overall_status === 'Completed')

// ── Calendar of Activities: withdraw an unfinished activity proposal ────────
const showWithdraw   = ref(false)
const withdrawReason = ref('')
const withdrawError  = ref('')
async function withdrawProposal() {
  withdrawError.value = ''
  try {
    await axios.post(route('document-tracking.withdraw', props.document.id), { reason: withdrawReason.value })
    showWithdraw.value = false
    router.reload({ preserveScroll: true })
  } catch (e) {
    withdrawError.value = e.response?.data?.errors?.reason?.[0] ?? e.response?.data?.message ?? 'Could not withdraw this proposal.'
  }
}
const isPending     = computed(() => myActiveRouting.value?.status === 'Pending')

// ── Approval steps (Approve / Reject / Return for revision) ────────────────
const isApprovalStep = computed(() => myActiveRouting.value?.step_kind === 'approval')
const decideMode   = ref(null)          // 'approve' | 'reject' | 'return'
const decideRemarks = ref('')
const decideBusy   = ref(false)
const decideError  = ref('')
const rejectSoon   = computed(() => decideRemarks.value.trim().length < 5)

function openDecide(mode) { decideMode.value = mode; decideRemarks.value = ''; decideError.value = '' }

async function submitDecide() {
  decideBusy.value = true
  decideError.value = ''
  const id = myActiveRouting.value.id
  try {
    if (decideMode.value === 'return') {
      await axios.post(route('document-tracking.return', id), { return_reason: decideRemarks.value }, { headers: { Accept: 'application/json' } })
    } else {
      await axios.post(route('document-tracking.decide', id), {
        decision: decideMode.value, remarks: decideRemarks.value || null, confirm: decideMode.value === 'reject',
      })
    }
    decideMode.value = null
    router.reload({ preserveScroll: true })
  } catch (e) {
    decideError.value = Object.values(e.response?.data?.errors ?? {})[0]?.[0] ?? e.response?.data?.message ?? 'That did not go through.'
  } finally { decideBusy.value = false }
}

const decisionBadge = { approved: ['green', 'Approved'], rejected: ['red', 'Rejected'], skipped: ['slate', 'Skipped'], closed: ['slate', 'Closed'] }

// ── Returned for revision: the filer resubmits to the approver who returned it ──
const returnedStep = computed(() => props.document.overall_status === 'Returned'
  ? [...(props.document.routings ?? [])].reverse().find(r => r.step_kind === 'approval' && r.status === 'Returned') ?? null
  : null)
const canResubmit = computed(() => !!returnedStep.value &&
  (props.isAdmin || props.document.creator?.id === uid.value || props.document.co_proponents?.some(c => c.id === uid.value)))
const resubmitBusy = ref(false)
const resubmitError = ref('')
async function resubmitForApproval() {
  resubmitBusy.value = true
  resubmitError.value = ''
  try {
    await axios.post(route('document-tracking.resubmit', props.document.id), {}, { headers: { Accept: 'application/json' } })
    router.reload({ preserveScroll: true })
  } catch (e) {
    resubmitError.value = Object.values(e.response?.data?.errors ?? {})[0]?.[0] ?? e.response?.data?.message ?? 'Could not resubmit this document.'
  } finally { resubmitBusy.value = false }
}

// ── Edit document details ─────────────────────────────────────────────────
const canEdit = computed(() =>
  !isCompleted.value && !['Rejected', 'Cancelled'].includes(props.document.overall_status) &&
  (props.isAdmin || props.document.creator?.id === uid.value || props.document.co_proponents?.some(c => c.id === uid.value))
)

const editOpen      = ref(false)
const editSubmitting = ref(false)
const editErrors    = ref({})
const editForm      = ref({})

function openEditModal() {
  const d = props.document
  editForm.value = {
    document_type_id: d.document_type?.id ?? '',
    subject:          d.subject ?? '',
    description:      d.description ?? '',
    priority:         d.priority ?? 'Normal',
    urgency:          d.urgency ?? 'Normal',
    is_confidential:  d.is_confidential ?? false,
    deadline_at:      d.deadline_at ? d.deadline_at.slice(0, 16) : '',
    source_office:    d.source_office ?? '',
    sender_name:      d.sender_name ?? '',
    date_of_document: d.date_of_document ?? '',
    date_received:    d.date_received ?? '',
    document_number:  d.document_number ?? '',
  }
  editErrors.value = {}
  editOpen.value   = true
}

const availableEditTypes = computed(() =>
  (props.documentTypes ?? []).filter(t =>
    t.applicable_to === props.document.origin_type || t.applicable_to === 'both'
  )
)

function submitEdit() {
  editSubmitting.value = true
  editErrors.value     = {}
  router.put(route('document-tracking.update', props.document.id), { ...editForm.value }, {
    onSuccess: () => { editOpen.value = false },
    onError:   e  => { editErrors.value = e },
    onFinish:  () => { editSubmitting.value = false },
    preserveScroll: true,
  })
}

// ── Review & Process modal ────────────────────────────────────────────────
const reviewOpen       = ref(false)
const reviewTab        = ref('forward')  // 'forward' | 'return' | 'complete'
const reviewSubmitting = ref(false)
const reviewErrors     = ref({})
const reviewForm       = ref({
  action_taken:              '',
  remarks:                   '',
  return_target:             'original',
  return_target_routing_id:  null,
  return_reason:             '',
  forward_to:                null,
  forward_to_ids:            [],
  forward_to_office_ids:     [],
  slip_actions:              [],
  slip_instructions:         '',
  slip_due_date:             '',
  instructions:              '',
  completion_notes:          '',
})

// Decision tabs shown in the Review & Process modal
const reviewTabs = computed(() => {
  if (myStage.value === 'ocd_review')       return [{ key: 'forward', label: 'Return to Records' }]
  if (myStage.value === 'records_dispatch') return [{ key: 'forward', label: 'Dispatch to Recipients' }]
  return [
    { key: 'forward', label: 'Forward' },
    { key: 'return',  label: 'Return to Sender' },
    ...(props.canCompleteAsReceiver ? [{ key: 'complete', label: 'Complete' }] : []),
  ]
})

// Office search for the dispatch form (offices are emailed; only those with an address can be picked)
const officeSearch = ref('')
const filteredOffices = computed(() => {
  const q = officeSearch.value.toLowerCase()
  return (props.offices ?? []).filter(o => !q || o.name.toLowerCase().includes(q))
})

// User search for forward-to field
const forwardSearch = ref('')
const filteredUsers = computed(() => {
  const q = forwardSearch.value.toLowerCase()
  return (props.users ?? []).filter(u => {
    const displayName = userDisplayName(u, props.users).toLowerCase()
    return u.id !== uid.value && (!q || displayName.includes(q) || u.name.toLowerCase().includes(q) || (u.email ?? '').toLowerCase().includes(q))
  })
})

function openReviewModal() {
  reviewOpen.value = true
  reviewTab.value  = 'forward'
  reviewForm.value = {
    action_taken:             '',
    remarks:                  '',
    return_target:            props.latestActionTaker ? 'latest_action_taker' : 'original',
    return_target_routing_id: null,
    return_reason:            '',
    forward_to:               null,
    forward_to_ids:           [],
    forward_to_office_ids:    [],
    slip_actions:             [...(props.routingSlip?.actions ?? [])],
    slip_instructions:        props.routingSlip?.instructions ?? '',
    slip_due_date:            props.routingSlip?.due_date ?? '',
    instructions:             '',
    completion_notes:         '',
  }
  forwardSearch.value = ''
  officeSearch.value  = ''
  reviewErrors.value  = {}
}

function closeReviewModal() { reviewOpen.value = false }

async function confirmCompleteAndFile() {
  return confirmAction({
    title: 'Mark complete and file?',
    text: 'This will close the document process and mark the document as filed.',
    confirmText: 'Yes, complete and file',
    icon: 'warning',
  })
}

async function doReview() {
  if (reviewTab.value === 'complete' && !await confirmCompleteAndFile()) return

  reviewSubmitting.value = true
  reviewErrors.value     = {}

  const payload = {
    decision:     reviewTab.value,
    action_taken: reviewForm.value.action_taken || null,
    remarks:      reviewForm.value.remarks || null,
  }

  if (reviewTab.value === 'return') {
    payload.return_target  = reviewForm.value.return_target
    if (reviewForm.value.return_target === 'step') {
      payload.return_target_routing_id = reviewForm.value.return_target_routing_id
    }
    payload.return_reason = reviewForm.value.return_reason
  } else if (reviewTab.value === 'forward') {
    if (myStage.value === 'records_dispatch') {
      payload.forward_to_ids        = reviewForm.value.forward_to_ids
      payload.forward_to_office_ids = reviewForm.value.forward_to_office_ids
      payload.slip_actions          = reviewForm.value.slip_actions
      payload.slip_instructions     = reviewForm.value.slip_instructions || null
      payload.slip_due_date         = reviewForm.value.slip_due_date || null
    }
    else if (myStage.value !== 'ocd_review')  payload.forward_to     = reviewForm.value.forward_to
    payload.instructions = reviewForm.value.instructions
  } else {
    payload.completion_notes = reviewForm.value.completion_notes
  }

  router.post(route('document-tracking.review', myActiveRouting.value.id), payload, {
    onSuccess: closeReviewModal,
    onError:   e  => { reviewErrors.value = e },
    onFinish:  () => { reviewSubmitting.value = false },
    preserveScroll: true,
  })
}

// ── Routing Slip (PSHS-00-F-RMU-01) ──────────────────────────────────────
const SLIP_MAX_FILES = 6
const SLIP_MAX_BYTES = 8 * 1024 * 1024
const slipOpen       = ref(false)
const slipSubmitting = ref(false)
const slipErrors     = ref({})
const slipForm       = ref({ actions: [], instructions: '', due_date: '', files: [] })
// 'scan' = add pages to the signed slip; 'replace' = swap the uploaded scan for a corrected one;
// 'annotations' = Records types what the slip says
const slipMode       = ref('scan')

function openSlipModal(mode = 'scan') {
  slipMode.value = mode
  slipForm.value = mode === 'annotations'
    ? { actions: [...(props.routingSlip?.actions ?? [])], instructions: props.routingSlip?.instructions ?? '', due_date: props.routingSlip?.due_date ?? '', files: [] }
    : { actions: [], instructions: '', due_date: '', files: [] }
  slipErrors.value = {}
  slipOpen.value  = true
}

function readAsDataUrl(file) {
  return new Promise((resolve, reject) => {
    const r = new FileReader()
    r.onload  = e => resolve(e.target.result)
    r.onerror = reject
    r.readAsDataURL(file)
  })
}

async function onSlipFiles(e) {
  const picked = Array.from(e.target.files ?? [])
  e.target.value = ''
  slipErrors.value = {}
  for (const f of picked) {
    if (slipForm.value.files.length >= SLIP_MAX_FILES) { slipErrors.value = { scans: `At most ${SLIP_MAX_FILES} scans.` }; break }
    if (f.size > SLIP_MAX_BYTES) { slipErrors.value = { scans: `${f.name} is over 8 MB.` }; continue }
    slipForm.value.files.push({ filename: f.name, size: f.size, base64: await readAsDataUrl(f) })
  }
}

function submitSlip() {
  slipSubmitting.value = true
  slipErrors.value     = {}
  const annotating = slipMode.value === 'annotations'
  router.post(route(annotating ? 'document-tracking.routing-slip.annotations' : 'document-tracking.routing-slip.store', props.document.id), annotating ? {
    actions:      slipForm.value.actions,
    instructions: slipForm.value.instructions || null,
    due_date:     slipForm.value.due_date || null,
  } : {
    replace:      slipMode.value === 'replace',
    scans:        slipForm.value.files.map(f => ({ base64: f.base64, filename: f.filename })),
  }, {
    preserveScroll: true,
    onSuccess: () => { slipOpen.value = false },
    onError:   e  => { slipErrors.value = e },
    onFinish:  () => { slipSubmitting.value = false },
  })
}

function resendOffice(o) {
  router.post(route('document-tracking.office-dispatch.resend', { document: props.document.id, dispatch: o.id }), {}, { preserveScroll: true })
}

// ── Email delivery (Records / document admins) ──────────────────────────────
const EMAIL_STATUS_LABEL = { sent: 'Emailed', failed: 'Email failed', pending: 'Sending…', skipped: 'No email on file' }
const EMAIL_STATUS_COLOR = { sent: 'green', failed: 'red', pending: 'amber', skipped: 'slate' }
// Steps that were actually emailed (or tried): never the Queued ones that haven't been reached.
const emailRows = computed(() => (props.document.routings ?? []).filter(r => r.status !== 'Queued' && r.email_status))
const unsentEmailCount = computed(() =>
  emailRows.value.filter(r => ['pending', 'failed'].includes(r.email_status)).length
  + props.officeDispatches.filter(o => ['pending', 'failed'].includes(o.email_status)).length)

function resendRoutingEmail(r) {
  router.post(route('document-tracking.resend-email', { routing: r.id }), {}, { preserveScroll: true })
}
function resendUnsentEmails() {
  router.post(route('document-tracking.resend-unsent-emails', { document: props.document.id }), {}, { preserveScroll: true })
}

const attachmentLabel = att => ({ routing_slip: 'Routing Slip scan', packet: 'Routing Packet (original + slip)' })[att.kind] ?? null

// ── Acknowledge (with auto-preview) ──────────────────────────────────────
const acknowledging = ref(false)

function doReceive() {
  acknowledging.value = true
  router.post(route('document-tracking.receive', myActiveRouting.value.id), {}, {
    onSuccess: () => {
      const first = props.document.attachments?.find(a => a.has_preview)
      if (first) openPreview(first)
    },
    onFinish:       () => { acknowledging.value = false },
    preserveScroll: true,
  })
}

// ── Scan preview ──────────────────────────────────────────────────────────
const previewAtt     = ref(null)
const previewLoading = ref(false)
const previewUrl     = ref(null)
const previewMime    = ref('')

async function openPreview(att) {
  if (!att.gdrive_file_id) return
  previewAtt.value     = att
  previewLoading.value = true
  previewUrl.value     = null
  try {
    const res = await axios.get(route('document-tracking.scan', { document: props.document.id, attachment: att.id }), {
      responseType: 'blob',
    })
    previewMime.value = res.headers['content-type'] ?? att.mime_type
    previewUrl.value  = URL.createObjectURL(res.data)
  } catch (e) {
    notifyError('Could not load scan from Google Drive. Try opening directly.')
  } finally {
    previewLoading.value = false
  }
}

function closePreview() {
  if (previewUrl.value) URL.revokeObjectURL(previewUrl.value)
  previewUrl.value = null
  previewAtt.value = null
}

// ── Action modals ─────────────────────────────────────────────────────────
const modal       = ref(null) // 'receive'|'annotate'|'act'|'forward'|'return'|'complete'
const modalForm   = ref({})
const submitting  = ref(false)
const modalErrors = ref({})

function openModal(type, defaults = {}) {
  modal.value      = type
  modalForm.value  = { ...defaults }
  modalErrors.value = {}
}
function closeModal() { modal.value = null }

function submit(routeKey, params, body) {
  submitting.value  = true
  modalErrors.value = {}
  router.post(route(routeKey, params), body, {
    onSuccess: closeModal,
    onError:   e  => { modalErrors.value = e },
    onFinish:  () => { submitting.value = false },
    preserveScroll: true,
  })
}

function doAnnotate() { submit('document-tracking.annotate', props.document.id, { remarks: modalForm.value.remarks }) }
async function doComplete() {
  if (!await confirmCompleteAndFile()) return

  submit('document-tracking.complete', props.document.id, { action_taken: modalForm.value.action_taken })
}

// ── Helpers ────────────────────────────────────────────────────────────────
function fmtDt(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
}
function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}
function fmtSize(b) {
  if (!b) return ''
  if (b < 1024)        return b + ' B'
  if (b < 1048576)     return (b / 1024).toFixed(1) + ' KB'
  return (b / 1048576).toFixed(1) + ' MB'
}
function duration(from, to) {
  if (!from || !to) return null
  const mins = Math.round((new Date(to) - new Date(from)) / 60000)
  if (mins < 60)   return `${mins}m`
  if (mins < 1440) return `${Math.round(mins / 60)}h`
  return `${Math.round(mins / 1440)}d`
}

function timelineNodeCls(r) {
  if (r.status === 'Queued')       return 'bg-slate-100 border-slate-200 text-slate-400'
  if (r.status === 'Returned')     return 'bg-red-100 border-red-300 text-red-700'
  if (r.status === 'Action Taken') return 'bg-emerald-100 border-emerald-300 text-emerald-700'
  if (r.status === 'Forwarded')    return 'bg-blue-100 border-blue-300 text-blue-700'
  if (r.status === 'Received')     return 'bg-indigo-100 border-indigo-300 text-indigo-700'
  if (r.is_overdue)                return 'bg-red-100 border-red-300 text-red-700'
  return 'bg-amber-100 border-amber-300 text-amber-700'
}
function timelineCardCls(r) {
  if (r.receiver?.id === uid.value && ['Pending','Received'].includes(r.status))
    return 'border-indigo-300 bg-indigo-50/40 ring-1 ring-indigo-200'
  if (r.is_overdue && ['Pending','Received'].includes(r.status))
    return 'border-red-200 bg-red-50/40'
  if (r.status === 'Queued')       return 'border-slate-100 bg-slate-50/50 opacity-60'
  return 'border-slate-100 bg-white'
}
function statusLabel(r) {
  if (r.is_overdue && ['Pending','Received'].includes(r.status)) return 'Overdue'
  return r.status
}
// statusBadgeCls → routingStatusBadgeClass (from useStatusBadge.js)
const overallBadgeCls = computed(() => {
  const s = props.document.overall_status
  if (s === 'Completed') return 'bg-emerald-100 text-emerald-700'
  if (s === 'Returned' || s === 'Rejected')  return 'bg-red-100 text-red-700'
  if (s === 'Cancelled') return 'bg-slate-100 text-slate-600'
  if (props.document.routings?.some(r => r.is_overdue)) return 'bg-red-100 text-red-700'
  return 'bg-blue-100 text-blue-700'
})
</script>

<template>
  <Head :title="`${document.is_personal ? 'Personal item' : document.tracking_no} — Document Tracking`" />
  <AdminLayout :title="document.is_personal ? 'Personal item' : document.tracking_no">
    <div class="mx-auto space-y-6 max-w-5xl">

      <AppBreadcrumb :items="breadcrumbItems" />

      <!-- ── Document Header Card ─────────────────────────────────────────── -->
      <AppCard>
        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
          <div class="flex-1">
            <div class="flex flex-wrap items-center gap-2 mb-2">
              <span v-if="document.is_personal" class="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">Personal item</span>
              <span v-else class="font-mono text-sm font-bold text-indigo-700">{{ document.tracking_no }}</span>
              <span v-if="!document.is_personal" :class="[badgeBase, originBadgeClass(document.origin_type)]">
                {{ document.origin_type === 'external' ? 'External Incoming' : 'Internal' }}
              </span>
              <span v-if="!document.is_personal" :class="[badgeBase, priorityBadgeClass(document.priority)]">
                {{ document.priority }}
              </span>
              <AppBadge v-if="document.is_confidential" color="purple" class="gap-1">
                <LockClosedIcon class="h-3 w-3" /> Confidential
              </AppBadge>
              <span :class="[badgeBase, overallBadgeCls]">
                {{ document.overall_status }}
              </span>
            </div>
            <h1 class="text-base font-bold text-slate-800">{{ document.subject }}</h1>
            <p v-if="document.description" class="text-sm text-slate-500 mt-1">{{ document.description }}</p>
          </div>
          <div class="text-xs text-slate-500 text-right shrink-0 space-y-0.5">
            <div>Filed: <strong>{{ fmtDate(document.created_at) }}</strong></div>
            <div>By: <strong class="text-slate-700">{{ document.creator?.name }}</strong></div>
            <div v-if="document.co_proponents?.length" data-help="co-proponents">With: <strong class="text-slate-700">{{ document.co_proponents.map(c => c.name).join(', ') }}</strong></div>
            <div v-if="document.completed_at">Completed: <strong>{{ fmtDate(document.completed_at) }}</strong></div>
            <AppButton v-if="canEdit" variant="secondary" size="sm" class="mt-2" @click="openEditModal()">
              <PencilSquareIcon class="h-3.5 w-3.5" /> Edit Details
            </AppButton>
          </div>
        </div>

        <!-- Personal item: a hand-over record, nothing else -->
        <div v-if="document.is_personal" class="mt-4 grid grid-cols-2 gap-3 text-sm rounded-lg border border-slate-200 bg-slate-50 p-3">
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Handed to</p>
            <p class="font-medium text-slate-700">{{ document.personal_recipient?.name ?? '—' }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Received by Records</p>
            <p class="font-medium text-slate-700">{{ fmtDate(document.date_received) }}</p>
          </div>
          <p class="col-span-2 text-xs text-slate-500">Not an official document. It did not go through OCD or the DTS routing.</p>
        </div>

        <!-- Metadata grid -->
        <div v-if="!document.is_personal" class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Type</p>
            <p class="font-medium text-slate-700">{{ document.document_type?.name ?? '—' }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Current Holder</p>
            <p class="font-medium text-slate-700">{{ document.current_holder?.name ?? '— Completed' }}</p>
          </div>
          <div v-if="document.deadline_at">
            <p class="text-xs text-slate-400 mb-0.5">Deadline</p>
            <p class="font-semibold text-red-600">{{ fmtDt(document.deadline_at) }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Routing Mode</p>
            <p class="font-medium text-slate-700 capitalize">{{ document.document_type?.routing_type ?? '—' }}</p>
          </div>
        </div>

        <!-- External doc details -->
        <div v-if="document.origin_type === 'external' && !document.is_personal" class="mt-4 bg-green-50 border border-green-100 rounded-lg p-3 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Source Office</p>
            <p class="font-medium text-slate-700">{{ document.source_office ?? '—' }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Sender</p>
            <p class="font-medium text-slate-700">{{ document.sender_name ?? '—' }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Document Date</p>
            <p class="font-medium text-slate-700">{{ fmtDate(document.date_of_document) }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Date Received</p>
            <p class="font-medium text-slate-700">{{ fmtDate(document.date_received) }}</p>
          </div>
          <div v-if="document.document_number">
            <p class="text-xs text-slate-400 mb-0.5">Ref. / Control No.</p>
            <p class="font-medium text-slate-700">{{ document.document_number }}</p>
          </div>
        </div>

        <!-- Action buttons for current receiver -->
        <div v-if="myActiveRouting && isApprovalStep && !isCompleted" class="mt-4 rounded-xl border border-emerald-100 bg-emerald-50/40 p-4" data-help="approval-panel">
          <p class="text-sm font-semibold text-slate-900">Your decision: {{ myActiveRouting.step_label ?? 'Approve' }}</p>
          <p class="mt-0.5 text-xs text-slate-500">{{ myActiveRouting.instructions }}</p>
          <div class="mt-3 flex flex-wrap gap-2">
            <AppButton variant="success" @click="openDecide('approve')"><CheckCircleIcon class="h-4 w-4" /> {{ myActiveRouting.step_label ?? 'Approve' }}</AppButton>
            <AppButton variant="secondary" @click="openDecide('return')">Return for revision</AppButton>
            <AppButton variant="danger" @click="openDecide('reject')">Reject</AppButton>
          </div>
        </div>

        <div v-else-if="myActiveRouting && !isCompleted" class="mt-4 pt-4 border-t border-slate-100 space-y-2">
          <div class="flex flex-wrap gap-2">
            <!-- Acknowledge Receipt — only when Pending -->
            <AppButton v-if="isPending" :loading="acknowledging" :disabled="acknowledging" @click="doReceive()">
              <CheckCircleIcon class="h-4 w-4" />
              {{ acknowledging ? 'Acknowledging…' : 'Acknowledge Receipt' }}
            </AppButton>

            <!-- Review & Process — primary action, disabled until acknowledged -->
            <AppButton
              :disabled="isPending"
              :title="isPending ? 'Acknowledge receipt first' : ''"
              @click="!isPending && openReviewModal()">
              <DocumentCheckIcon class="h-4 w-4" /> Review & Process
            </AppButton>

            <!-- Add Note — disabled until acknowledged -->
            <AppButton
              variant="secondary"
              :disabled="isPending"
              :title="isPending ? 'Acknowledge receipt first' : ''"
              @click="!isPending && openModal('annotate')">
              <PencilSquareIcon class="h-4 w-4" /> Add Note
            </AppButton>

            <!-- Routing Slip — OCD uploads the signed scan; Records also encodes what it says -->
            <AppButton
              v-if="slipStage"
              variant="secondary"
              :disabled="isPending"
              :title="isPending ? 'Acknowledge receipt first' : ''"
              @click="!isPending && openSlipModal(routingSlip?.scan_count ? 'replace' : 'scan')">
              <ClipboardDocumentListIcon class="h-4 w-4" /> {{ routingSlip?.scan_count ? 'Replace Slip Scan' : 'Upload Signed Routing Slip' }}
            </AppButton>
            <AppButton
              v-if="slipStage && routingSlip?.scan_count"
              variant="secondary"
              :disabled="isPending"
              @click="!isPending && openSlipModal('scan')">
              <ClipboardDocumentListIcon class="h-4 w-4" /> Add Page
            </AppButton>
            <AppButton
              v-if="myStage === 'records_dispatch'"
              variant="secondary"
              :disabled="isPending || !routingSlip?.scan_count"
              :title="isPending ? 'Acknowledge receipt first' : !routingSlip?.scan_count ? 'The signed slip scan must be uploaded first' : ''"
              @click="!isPending && routingSlip?.scan_count && openSlipModal('annotations')">
              <PencilSquareIcon class="h-4 w-4" /> {{ routingSlip?.has_annotations ? 'Edit Slip Annotations' : 'Encode Slip Annotations' }}
            </AppButton>
          </div>

          <!-- Hint shown while status is Pending -->
          <p v-if="isPending" class="text-xs text-amber-600 flex items-center gap-1">
            <ExclamationTriangleIcon class="h-3.5 w-3.5 shrink-0" />
            Acknowledge receipt first to enable further actions.
          </p>
        </div>

        <!-- Mark Complete & File — admin or terminal/manual receiver -->
        <div v-if="canCompleteAndFile" class="mt-3 flex justify-end">
          <AppButton variant="secondary" @click="openModal('complete')">
            <CheckCircleIcon class="h-4 w-4 text-emerald-500" /> Mark Complete & File
          </AppButton>
        </div>
      </AppCard>

      <!-- ── Returned for revision ────────────────────────────────────────── -->
      <AppCard v-if="canResubmit" title="Returned for revision" subtitle="Fix what the approver asked for, then send it back to the same approver." data-help="resubmit-panel">
        <p v-if="returnedStep.return_reason" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">“{{ returnedStep.return_reason }}”</p>
        <p v-if="resubmitError" class="mt-2 text-sm text-red-500">{{ resubmitError }}</p>
        <div class="mt-3 flex justify-end">
          <AppButton :loading="resubmitBusy" @click="resubmitForApproval">Resubmit for approval</AppButton>
        </div>
      </AppCard>

      <!-- ── Calendar of Activities ───────────────────────────────────────── -->
      <AppCard v-if="calendar" title="Calendar of Activities" subtitle="This proposal is on the programmed calendar.">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <p class="text-sm font-semibold text-slate-900">{{ calendar.title ?? 'Activity' }}</p>
            <p class="text-xs text-slate-500">{{ fmtDates(calendar.dates) }}</p>
          </div>
          <div class="flex items-center gap-2">
            <AppBadge :color="calendar.proposal_status === 'reverted' ? 'red' : 'indigo'">{{ calendar.proposal_status === 'reverted' ? (document.overall_status === 'Rejected' ? 'Rejected — dates released' : 'Withdrawn') : 'On the calendar' }}</AppBadge>
            <AppButton v-if="calendar.can_withdraw" variant="secondary" size="sm" @click="showWithdraw = true">Withdraw proposal</AppButton>
          </div>
        </div>
      </AppCard>
      <!-- ── Approval decision: approve / return / confirm rejection ──────── -->
      <AppModal :show="!!decideMode"
        :title="decideMode === 'reject' ? 'Reject this proposal?' : decideMode === 'return' ? 'Return for revision' : (myActiveRouting?.step_label ?? 'Approve')"
        :subtitle="document.subject" size="lg" @close="decideMode = null">
        <div class="space-y-3">
          <div v-if="decideMode === 'reject'" class="rounded-lg bg-red-50 px-3 py-2.5 text-sm text-red-800" data-help="reject-warning">
            <p class="font-medium">Rejecting is final.</p>
            <p class="mt-0.5 text-xs">The document is cancelled and its place on the calendar is released. The filer and co-proponents will see your reason. If the filer only needs to fix something, choose <strong>Return for revision</strong> instead.</p>
          </div>
          <AppTextarea v-model="decideRemarks" rows="3"
            :label="decideMode === 'reject' ? 'Reason for rejecting' : decideMode === 'return' ? 'What should be revised?' : 'Remarks (optional)'"
            :required="decideMode !== 'approve'" />
          <p v-if="decideError" class="text-sm text-red-500">{{ decideError }}</p>
          <div class="flex flex-wrap justify-end gap-2">
            <AppButton v-if="decideMode === 'reject'" variant="secondary" @click="openDecide('return')">Return for revision instead</AppButton>
            <AppButton variant="secondary" @click="decideMode = null">Cancel</AppButton>
            <AppButton :variant="decideMode === 'reject' ? 'danger' : 'primary'" :loading="decideBusy"
              :disabled="(decideMode === 'reject' && rejectSoon) || (decideMode === 'return' && !decideRemarks.trim())" @click="submitDecide">
              {{ decideMode === 'reject' ? 'Confirm rejection' : decideMode === 'return' ? 'Return to filer' : (myActiveRouting?.step_label ?? 'Approve') }}
            </AppButton>
          </div>
        </div>
      </AppModal>

      <AppModal :show="showWithdraw" title="Withdraw this proposal?" subtitle="The document is cancelled and the calendar goes back to how it was." size="md" @close="showWithdraw = false">
        <div class="space-y-3">
          <AppTextarea v-model="withdrawReason" label="Reason" rows="2" required />
          <p v-if="withdrawError" class="text-sm text-red-500">{{ withdrawError }}</p>
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" @click="showWithdraw = false">Keep it</AppButton>
            <AppButton variant="danger" :disabled="!withdrawReason.trim()" @click="withdrawProposal">Withdraw</AppButton>
          </div>
        </div>
      </AppModal>

      <!-- ── Routing Slip ─────────────────────────────────────────────────── -->
      <AppCard v-if="document.origin_type === 'external' && (routingSlip || canPrintSlip)">
        <div class="flex items-center justify-between gap-3 mb-3">
          <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-1.5">
            <ClipboardDocumentListIcon class="h-4 w-4 text-slate-400" /> Routing Slip
          </h2>
          <AppButton v-if="canPrintSlip" as="a" :href="route('document-tracking.routing-slip.pdf', document.id)" target="_blank" variant="secondary" size="sm">
            <PrinterIcon class="h-3.5 w-3.5" /> Print Routing Slip
          </AppButton>
          <AppButton v-if="canReplaceSlipScan && !slipStage" variant="secondary" size="sm" @click="openSlipModal('replace')">
            Replace Scan
          </AppButton>
        </div>
        <div v-if="routingSlip" class="text-sm space-y-2">
          <div v-if="routingSlip.actions?.length" class="flex flex-wrap gap-1.5">
            <AppBadge v-for="a in routingSlip.actions" :key="a" color="blue">{{ a }}</AppBadge>
          </div>
          <p v-if="routingSlip.instructions" class="text-slate-700 whitespace-pre-line">{{ routingSlip.instructions }}</p>
          <p class="text-xs text-slate-400">
            <template v-if="routingSlip.due_date">Due {{ new Date(routingSlip.due_date).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) }} · </template>
            Scan uploaded by {{ routingSlip.recorded_by }} · {{ routingSlip.scan_count }} scan{{ routingSlip.scan_count === 1 ? '' : 's' }}
            <template v-if="routingSlip.encoded_by"> · Annotations encoded by {{ routingSlip.encoded_by }}</template>
          </p>
          <p v-if="!routingSlip.has_annotations" class="text-xs text-amber-600">Annotations not encoded yet. Records types them from the signed slip before dispatching.</p>
        </div>
        <p v-else class="text-sm text-slate-500">No routing slip yet. Records prints the routing slip for the OCD to write on; the OCD scans and uploads it, then Records encodes the annotations.</p>
      </AppCard>

      <!-- ── Emailed to offices ───────────────────────────────────────────── -->
      <AppCard v-if="officeDispatches.length">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-3 flex items-center gap-1.5">
          <EnvelopeIcon class="h-4 w-4 text-slate-400" /> Emailed to offices
        </h2>
        <ul class="divide-y divide-slate-100">
          <li v-for="o in officeDispatches" :key="o.id" class="flex items-center justify-between gap-3 py-2.5 text-sm">
            <div class="min-w-0">
              <p class="font-medium text-slate-800">{{ o.office_name }}</p>
              <p class="text-xs text-slate-500 truncate">{{ o.email }} · {{ o.sent_by }} · {{ new Date(o.sent_at).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) }}</p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <AppBadge v-if="o.email_status" :color="EMAIL_STATUS_COLOR[o.email_status] ?? 'slate'" :title="o.email_error || ''">{{ EMAIL_STATUS_LABEL[o.email_status] ?? o.email_status }}</AppBadge>
              <AppButton v-if="canResendOffice" variant="secondary" size="sm" @click="resendOffice(o)">Send again</AppButton>
            </div>
          </li>
        </ul>
      </AppCard>

      <!-- ── Email delivery (who was emailed, and whether it went out) ─────── -->
      <AppCard v-if="canResendEmail && emailRows.length">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-1.5">
            <EnvelopeIcon class="h-4 w-4 text-slate-400" /> Email delivery
          </h2>
          <AppButton v-if="unsentEmailCount" variant="primary" size="sm" @click="resendUnsentEmails">Resend {{ unsentEmailCount }} unsent</AppButton>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <th class="py-2 pr-4">Recipient</th>
                <th class="py-2 pr-4">Step</th>
                <th class="py-2 pr-4">Email</th>
                <th class="hidden py-2 pr-4 sm:table-cell">When</th>
                <th class="py-2"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="r in emailRows" :key="r.id">
                <td class="py-2 pr-4 font-medium text-slate-800">{{ r.receiver?.name ?? '—' }}</td>
                <td class="py-2 pr-4 text-xs text-slate-500">{{ r.step_label || r.stage || ('Step ' + r.sequence) }}</td>
                <td class="py-2 pr-4">
                  <AppBadge :color="EMAIL_STATUS_COLOR[r.email_status] ?? 'slate'">{{ EMAIL_STATUS_LABEL[r.email_status] ?? r.email_status }}</AppBadge>
                  <p v-if="r.email_status === 'failed' && r.email_error" class="mt-0.5 max-w-xs truncate text-[11px] text-red-500" :title="r.email_error">{{ r.email_error }}</p>
                </td>
                <td class="hidden py-2 pr-4 text-xs text-slate-500 sm:table-cell">{{ r.emailed_at ? fmtDt(r.emailed_at) : '—' }}</td>
                <td class="py-2 text-right">
                  <AppButton v-if="r.email_status !== 'sent'" variant="secondary" size="sm" @click="resendRoutingEmail(r)">Resend</AppButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </AppCard>

      <!-- ── Attachments / Scans ──────────────────────────────────────────── -->
      <AppCard v-if="document.attachments?.length">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-3 flex items-center gap-1.5">
          <PaperClipIcon class="h-4 w-4 text-slate-400" /> Scans & Attachments
        </h2>
        <ul class="divide-y divide-slate-100">
          <li v-for="att in document.attachments" :key="att.id"
            class="flex items-center justify-between py-2.5 gap-3">
            <div class="flex items-center gap-2.5 min-w-0">
              <span class="text-lg shrink-0">{{ (att.mime_type ?? '').includes('pdf') ? '📋' : '🖼️' }}</span>
              <div class="min-w-0">
                <p class="text-sm font-medium text-slate-800 truncate">{{ att.file_name }}</p>
                <p class="text-xs text-slate-400">
                  <span v-if="attachmentLabel(att)" class="font-medium text-slate-500">{{ attachmentLabel(att) }} · </span>{{ fmtSize(att.file_size) }}
                </p>
              </div>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <AppButton v-if="att.has_preview" variant="secondary" size="sm" @click="openPreview(att)">
                <EyeIcon class="h-3.5 w-3.5" /> Preview
              </AppButton>
              <AppButton v-if="att.gdrive_link" as="a" :href="att.gdrive_link" target="_blank" variant="secondary" size="sm">
                <ArrowTopRightOnSquareIcon class="h-3.5 w-3.5" /> Google Drive
              </AppButton>
            </div>
          </li>
        </ul>
      </AppCard>

      <!-- ── Routing Timeline ────────────────────────────────────────────── -->
      <AppCard title="Routing Timeline">
        <div class="relative">
          <!-- Vertical line -->
          <div class="absolute left-5 top-4 bottom-4 w-px bg-slate-200" />

          <div class="space-y-3">
            <div v-for="r in document.routings" :key="r.id" class="relative flex gap-4">

              <!-- Node circle -->
              <div class="relative z-10 shrink-0">
                <div class="w-10 h-10 rounded-full border-2 flex items-center justify-center text-xs font-bold"
                  :class="timelineNodeCls(r)">
                  {{ r.status === 'Action Taken' || r.status === 'Forwarded' ? '✓' : r.status === 'Rejected' ? '✕' : r.sequence }}
                </div>
                <!-- Pulse for active step -->
                <span v-if="r.receiver?.id === uid && ['Pending','Received'].includes(r.status)"
                  class="absolute inset-0 rounded-full animate-ping bg-indigo-300 opacity-50" />
              </div>

              <!-- Card -->
              <div class="flex-1 rounded-xl border p-4 mb-1 transition-all" :class="timelineCardCls(r)">
                <!-- Top row -->
                <div class="flex items-center justify-between flex-wrap gap-2">
                  <div class="flex items-center gap-2 text-sm flex-wrap">
                    <span class="text-slate-500 flex items-center gap-1 text-xs">
                      <UserIcon class="h-3.5 w-3.5" /> {{ r.sender?.name ?? '—' }}
                    </span>
                    <ArrowRightIcon class="h-3.5 w-3.5 text-slate-300" />
                    <span class="font-semibold text-slate-800 flex items-center gap-1 text-xs">
                      <UserIcon class="h-3.5 w-3.5 text-indigo-400" /> {{ r.receiver?.name ?? '—' }}
                    </span>
                    <AppBadge v-if="r.receiver?.id === uid && ['Pending','Received'].includes(r.status)" color="indigo">YOU</AppBadge>
                  </div>
                  <div class="flex items-center gap-1.5">
                    <AppBadge v-if="r.step_kind === 'approval' && r.step_label" color="indigo">{{ r.step_label }}</AppBadge>
                    <AppBadge v-if="r.decision && decisionBadge[r.decision]" :color="decisionBadge[r.decision][0]">{{ decisionBadge[r.decision][1] }}</AppBadge>
                    <ExclamationTriangleIcon v-if="r.is_overdue && ['Pending','Received'].includes(r.status)"
                      class="h-3.5 w-3.5 text-red-500" />
                    <span :class="[badgeBase, routingStatusBadgeClass(r)]">
                      {{ statusLabel(r) }}
                    </span>
                  </div>
                </div>

                <!-- Timestamps -->
                <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-400">
                  <span v-if="r.due_at" :class="r.is_overdue ? 'text-red-500 font-semibold' : ''">
                    <ClockIcon class="inline h-3 w-3" /> Due: {{ fmtDt(r.due_at) }}
                  </span>
                  <span v-if="r.received_at">✓ Received: {{ fmtDt(r.received_at) }}</span>
                  <span v-if="r.action_taken_at">
                    ✓ Acted: {{ fmtDt(r.action_taken_at) }}
                    <span v-if="duration(r.received_at ?? r.created_at, r.action_taken_at)" class="text-slate-300">
                      ({{ duration(r.received_at ?? r.created_at, r.action_taken_at) }})
                    </span>
                  </span>
                  <span v-if="r.reviewed_at" class="text-violet-500">⊙ Reviewed: {{ fmtDt(r.reviewed_at) }}</span>
                  <span v-if="r.forwarded_at">↪ Forwarded: {{ fmtDt(r.forwarded_at) }}</span>
                  <span v-if="r.returned_at" class="text-red-400">↩ Returned: {{ fmtDt(r.returned_at) }}</span>
                </div>

                <!-- Instructions -->
                <div v-if="r.instructions" class="mt-2 text-xs bg-indigo-50 text-indigo-800 rounded-lg px-3 py-2">
                  <strong>Instructions:</strong> {{ r.instructions }}
                </div>

                <!-- Remarks -->
                <div v-if="r.remarks" class="mt-2 text-xs bg-slate-50 text-slate-600 rounded-lg px-3 py-2">
                  <strong>Remarks:</strong> {{ r.remarks }}
                </div>

                <!-- Action taken -->
                <div v-if="r.action_taken" class="mt-2 text-xs bg-emerald-50 text-emerald-800 rounded-lg px-3 py-2">
                  <strong>Action Taken:</strong> {{ r.action_taken }}
                </div>

                <!-- Return reason -->
                <div v-if="r.return_reason" class="mt-2 text-xs bg-red-50 text-red-700 rounded-lg px-3 py-2">
                  <strong>Return Reason:</strong> {{ r.return_reason }}
                </div>
              </div>
            </div>

            <!-- Completion node -->
            <div v-if="isCompleted" class="relative flex gap-4">
              <div class="relative z-10 shrink-0">
                <div class="w-10 h-10 rounded-full border-2 bg-emerald-100 border-emerald-300 flex items-center justify-center">
                  <CheckCircleIcon class="h-5 w-5 text-emerald-600" />
                </div>
              </div>
              <div class="flex-1 rounded-xl border border-emerald-200 bg-emerald-50 p-3 mb-1">
                <p class="text-sm font-semibold text-emerald-700">Document Completed & Filed</p>
                <p class="text-xs text-emerald-600 mt-0.5">{{ fmtDt(document.completed_at) }}</p>
              </div>
            </div>
          </div>
        </div>
      </AppCard>

    </div>

    <!-- ── Review Document Modal ─────────────────────────────────────────── -->
    <AppModal :show="reviewOpen" title="Review Document" size="lg" body-class="px-6 py-5 space-y-4" @close="closeReviewModal">
      <AppTabs :tabs="reviewTabs" v-model="reviewTab">

        <!-- Action notes (shared across all tabs) -->
        <div class="space-y-3 pb-3 border-b border-slate-100">
          <AppTextarea v-model="reviewForm.action_taken" :rows="2" label="Action Taken (optional)"
            placeholder="What did you do with this document? e.g. Reviewed, signed, and initialled." />
          <AppTextarea v-model="reviewForm.remarks" :rows="2" label="Remarks (optional)"
            placeholder="Additional notes…" />
          <p class="text-xs text-slate-400 font-medium uppercase tracking-wide">Route to next step ↓</p>
        </div>

        <!-- Return tab -->
        <template v-if="reviewTab === 'return'">
          <div>
            <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-2">Return to</p>
            <div class="space-y-2">
              <label class="flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition-colors"
                :class="reviewForm.return_target === 'original' ? 'border-indigo-300 bg-indigo-50' : 'border-slate-200 hover:bg-slate-50'">
                <input type="radio" value="original" v-model="reviewForm.return_target" class="mt-0.5 shrink-0" />
                <div>
                  <p class="text-sm font-medium text-slate-800">Original Sender</p>
                  <p class="text-xs text-slate-500">{{ originalSender?.name ?? '—' }}</p>
                </div>
              </label>
              <label v-if="latestActionTaker && latestActionTaker.id !== originalSender?.id"
                class="flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition-colors"
                :class="reviewForm.return_target === 'latest_action_taker' ? 'border-indigo-300 bg-indigo-50' : 'border-slate-200 hover:bg-slate-50'">
                <input type="radio" value="latest_action_taker" v-model="reviewForm.return_target" class="mt-0.5 shrink-0" />
                <div>
                  <p class="text-sm font-medium text-slate-800">Latest Action Taker <AppBadge color="amber" class="ml-1">Recommended</AppBadge></p>
                  <p class="text-xs text-slate-500">{{ latestActionTaker?.name }} — most recently processed this document</p>
                </div>
              </label>
              <label class="flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition-colors"
                :class="reviewForm.return_target === 'step' ? 'border-indigo-300 bg-indigo-50' : 'border-slate-200 hover:bg-slate-50'">
                <input type="radio" value="step" v-model="reviewForm.return_target" class="mt-0.5 shrink-0" />
                <div class="flex-1 min-w-0">
                  <p class="text-sm font-medium text-slate-800">Choose a previous step</p>
                  <select
                    v-if="reviewForm.return_target === 'step'"
                    v-model="reviewForm.return_target_routing_id"
                    class="app-input mt-2">
                    <option :value="null">Select step…</option>
                    <option v-for="r in routingChain" :key="r.id" :value="r.id">
                      Step {{ r.sequence }} — {{ r.receiver?.name }} ({{ r.status }})
                    </option>
                  </select>
                </div>
              </label>
            </div>
            <p v-if="reviewErrors.return_target" class="text-xs text-red-500 mt-1">{{ reviewErrors.return_target }}</p>
            <p v-if="reviewErrors.return_target_routing_id" class="text-xs text-red-500 mt-1">{{ reviewErrors.return_target_routing_id }}</p>
          </div>
          <AppTextarea v-model="reviewForm.return_reason" :rows="3" required label="Reason"
            :error="reviewErrors.return_reason"
            placeholder="Explain why this document is being returned…" />
        </template>

        <!-- Forward tab: OCD → Records -->
        <template v-if="reviewTab === 'forward' && myStage === 'ocd_review'">
          <div v-if="routingSlip" class="p-3 rounded-lg border border-emerald-200 bg-emerald-50 text-sm text-emerald-800">
            Signed routing slip uploaded by {{ routingSlip.recorded_by }} ({{ routingSlip.scan_count }} scan{{ routingSlip.scan_count === 1 ? '' : 's' }}). This returns the document to Records, who will encode the annotations and dispatch.
          </div>
          <div v-else class="p-3 rounded-lg border border-amber-200 bg-amber-50 text-sm text-amber-800">
            Upload the signed Routing Slip scan before returning this to Records.
          </div>
          <p v-if="reviewErrors.forward_to" class="text-xs text-red-500">{{ reviewErrors.forward_to }}</p>
        </template>

        <!-- Forward tab: Records → recipients and offices (one form: slip annotations + who gets it) -->
        <template v-else-if="reviewTab === 'forward' && myStage === 'records_dispatch'">
          <div v-if="!routingSlip?.scan_count" class="p-3 rounded-lg border border-amber-200 bg-amber-50 text-sm text-amber-800">
            No signed routing slip scan yet. Upload it before dispatching.
          </div>

          <div>
            <p class="text-sm font-medium text-slate-700 mb-2">Actions ticked on the routing slip</p>
            <div class="grid grid-cols-2 gap-x-4 gap-y-1.5">
              <label v-for="a in slipActions" :key="a" class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
                <input type="checkbox" :value="a" v-model="reviewForm.slip_actions" class="rounded border-slate-300" /> {{ a }}
              </label>
            </div>
            <p v-if="reviewErrors.actions" class="text-xs text-red-500 mt-1">{{ reviewErrors.actions }}</p>
          </div>
          <AppTextarea v-model="reviewForm.slip_instructions" :rows="3" label="Other instructions" placeholder="As written on the slip…" />
          <div>
            <label class="block text-sm font-medium text-slate-700 mb-1">Due date</label>
            <input type="date" v-model="reviewForm.slip_due_date" class="app-input sm:w-auto" />
          </div>
          <p class="text-xs text-slate-400">The email subject follows the ticked actions, e.g. <span class="font-mono">FOR ACTION - {{ document.subject }}</span>.</p>

          <div>
            <label class="block text-sm font-medium text-slate-700 mb-1">
              Employees
              <span class="text-xs font-normal text-slate-400 ml-1">{{ reviewForm.forward_to_ids.length }} selected</span>
            </label>
            <div class="relative mb-1">
              <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-slate-400 pointer-events-none z-10" />
              <AppInput v-model="forwardSearch" placeholder="Search name…" class="[&_input]:pl-9" />
            </div>
            <div class="max-h-48 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              <label v-for="u in filteredUsers" :key="u.id" class="flex items-center gap-2.5 px-3 py-2 text-sm cursor-pointer hover:bg-slate-50">
                <input type="checkbox" :value="u.id" v-model="reviewForm.forward_to_ids" class="rounded border-slate-300" />
                {{ userDisplayName(u, users) }}
              </label>
            </div>
            <p v-if="reviewErrors.forward_to_ids" class="text-xs text-red-500 mt-1">{{ reviewErrors.forward_to_ids }}</p>
          </div>

          <div>
            <label class="block text-sm font-medium text-slate-700 mb-1">
              Offices <span class="text-xs font-normal text-slate-400">(emailed with the document attached)</span>
              <span class="text-xs font-normal text-slate-400 ml-1">{{ reviewForm.forward_to_office_ids.length }} selected</span>
            </label>
            <AppInput v-model="officeSearch" placeholder="Search office…" class="mb-1" />
            <div class="max-h-48 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              <label v-for="o in filteredOffices" :key="o.id" class="flex items-center gap-2.5 px-3 py-2 text-sm"
                :class="o.email ? 'cursor-pointer hover:bg-slate-50' : 'cursor-not-allowed opacity-50'">
                <input type="checkbox" :value="o.id" v-model="reviewForm.forward_to_office_ids" :disabled="!o.email" class="rounded border-slate-300" />
                <span class="min-w-0">
                  {{ o.name }}
                  <span class="block text-xs text-slate-400 truncate">{{ o.email ?? 'No email set' }}</span>
                </span>
              </label>
            </div>
            <p v-if="reviewErrors.forward_to_office_ids" class="text-xs text-red-500 mt-1">{{ reviewErrors.forward_to_office_ids }}</p>
            <p v-if="reviewErrors.forward_to" class="text-xs text-red-500 mt-1">{{ reviewErrors.forward_to }}</p>
          </div>

          <AppTextarea v-model="reviewForm.instructions" :rows="2" label="Additional instructions to employees (optional)"
            placeholder="Leave blank to send the routing slip's actions and instructions." />
          <p class="text-xs text-slate-400">Employees receive one merged PDF in the system: the original scan followed by the routing slip. Offices get the same PDF by email (not for confidential documents). If you pick only offices, the document is closed once it is emailed.</p>
        </template>

        <!-- Forward tab -->
        <template v-else-if="reviewTab === 'forward'">
          <div>
            <label class="block text-sm font-medium text-slate-700 mb-1">Forward To <span class="text-red-500">*</span></label>
            <div class="relative mb-1">
              <MagnifyingGlassIcon class="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-slate-400 pointer-events-none z-10" />
              <AppInput v-model="forwardSearch" placeholder="Search name…" class="[&_input]:pl-9" />
            </div>
            <select v-model="reviewForm.forward_to" required size="5"
              class="w-full rounded-lg border border-slate-200 px-3 py-1 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              <option v-for="u in filteredUsers" :key="u.id" :value="u.id">{{ userDisplayName(u, users) }}</option>
            </select>
            <p v-if="reviewErrors.forward_to" class="text-xs text-red-500 mt-1">{{ reviewErrors.forward_to }}</p>
          </div>
          <AppTextarea v-model="reviewForm.instructions" :rows="2" label="Instructions for Receiver"
            placeholder="What should the next person do?" />
        </template>

        <!-- Complete tab -->
        <template v-if="reviewTab === 'complete'">
          <div class="flex items-start gap-3 p-3 bg-emerald-50 border border-emerald-200 rounded-lg text-sm text-emerald-800">
            <CheckCircleIcon class="h-5 w-5 text-emerald-500 shrink-0 mt-0.5" />
            <p>You are the final step in this routing chain. Completing will close the document process and notify the creator.</p>
          </div>
          <AppTextarea v-model="reviewForm.completion_notes" :rows="3" label="Completion Notes (optional)"
            placeholder="e.g. Filed in Records. No further action required." />
        </template>

      </AppTabs>

      <template #footer>
        <AppButton variant="secondary" @click="closeReviewModal">Cancel</AppButton>
        <AppButton
          :loading="reviewSubmitting"
          :disabled="reviewSubmitting"
          :variant="{ forward: 'primary', return: 'danger', complete: 'success' }[reviewTab]"
          @click="doReview()">
          {{ myStage === 'ocd_review' ? 'Return to Records' : myStage === 'records_dispatch' ? 'Dispatch Document' : { forward: 'Forward Document', return: 'Return Document', complete: 'Complete Document' }[reviewTab] }}
        </AppButton>
      </template>
    </AppModal>

    <!-- ── Modals (Add Note / Complete & File) ────────────────────────────── -->
    <AppModal :show="!!modal" :title="modal ? { annotate: 'Add Note', complete: 'Complete & File' }[modal] : ''" size="lg" @close="closeModal">

      <!-- Annotate -->
      <template v-if="modal === 'annotate'">
        <AppTextarea v-model="modalForm.remarks" :rows="3" required label="Note / Remarks"
          placeholder="Add a note without recording an action…" />
      </template>

      <!-- Complete -->
      <template v-if="modal === 'complete'">
        <p class="text-sm text-slate-600 mb-3">This will close the document and mark it as filed. All remaining routing steps will be resolved.</p>
        <AppTextarea v-model="modalForm.action_taken" :rows="2" label="Final Action / Notes (optional)"
          placeholder="e.g. Filed in Records. No further action required." />
      </template>

      <template #footer>
        <AppButton variant="secondary" @click="closeModal">Cancel</AppButton>
        <AppButton :loading="submitting" :disabled="submitting"
          @click="{ annotate: doAnnotate, complete: doComplete }[modal]()">
          {{ { annotate: 'Save Note', complete: 'Complete & File' }[modal] }}
        </AppButton>
      </template>
    </AppModal>

    <!-- ── Routing Slip Modal: signed scan upload, or Records encoding the annotations ───────── -->
    <AppModal :show="slipOpen" :title="slipMode === 'annotations' ? 'Encode Slip Annotations' : slipMode === 'replace' ? 'Replace Signed Routing Slip' : 'Upload Signed Routing Slip'" subtitle="PSHS-00-F-RMU-01" size="lg" body-class="px-6 py-5 space-y-4" @close="slipOpen = false">
      <template v-if="slipMode === 'annotations'">
        <div>
          <p class="text-sm font-medium text-slate-700 mb-2">Actions ticked on the slip</p>
          <div class="grid grid-cols-2 gap-x-4 gap-y-1.5">
            <label v-for="a in slipActions" :key="a" class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
              <input type="checkbox" :value="a" v-model="slipForm.actions" class="rounded border-slate-300" /> {{ a }}
            </label>
          </div>
          <p v-if="slipErrors.actions" class="text-xs text-red-500 mt-1">{{ slipErrors.actions }}</p>
        </div>
        <AppTextarea v-model="slipForm.instructions" :rows="3" label="Other instructions" placeholder="As written on the slip…" />
        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1">Due date</label>
          <input type="date" v-model="slipForm.due_date" class="app-input sm:w-auto" />
        </div>
        <p v-if="slipErrors.scans" class="text-xs text-red-500">{{ slipErrors.scans }}</p>
      </template>
      <div v-else>
        <p v-if="slipMode === 'replace'" class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
          The scan already uploaded ({{ routingSlip?.scan_count }} file{{ routingSlip?.scan_count === 1 ? '' : 's' }}) will be replaced by the files you choose below.
        </p>
        <label class="block text-sm font-medium text-slate-700 mb-1">Scanned slip <span class="text-red-500">*</span></label>
        <input type="file" multiple accept="application/pdf,image/jpeg,image/png" @change="onSlipFiles"
          class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-medium hover:file:bg-slate-200" />
        <ul v-if="slipForm.files.length" class="mt-2 space-y-1">
          <li v-for="(f, i) in slipForm.files" :key="i" class="flex items-center justify-between text-sm text-slate-600 bg-slate-50 rounded-lg px-3 py-1.5">
            <span class="truncate">{{ f.filename }} <span class="text-xs text-slate-400">({{ fmtSize(f.size) }})</span></span>
            <button type="button" class="text-xs text-red-500 hover:underline shrink-0 ml-3" @click="slipForm.files.splice(i, 1)">Remove</button>
          </li>
        </ul>
        <p class="text-xs text-slate-400 mt-1">PDF, JPG or PNG · up to 6 files · 8 MB each. The scan is added after the document in the Routing Packet.</p>
        <p v-if="slipErrors.scans" class="text-xs text-red-500 mt-1">{{ slipErrors.scans }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="slipOpen = false">Cancel</AppButton>
        <AppButton :loading="slipSubmitting" :disabled="slipSubmitting || (slipMode === 'scan' && !slipForm.files.length)" @click="submitSlip()">{{ slipMode === 'annotations' ? 'Save Annotations' : slipMode === 'replace' ? 'Replace Scan' : 'Upload Scan' }}</AppButton>
      </template>
    </AppModal>

    <!-- ── Scan Preview Modal ──────────────────────────────────────────────── -->
    <AppModal :show="!!previewAtt" :title="previewAtt?.file_name" size="4xl" body-class="p-2" @close="closePreview">
      <div v-if="previewLoading" class="flex items-center justify-center h-64 text-slate-400 text-sm">
        Loading from Google Drive…
      </div>
      <iframe v-else-if="previewMime.includes('pdf') && previewUrl"
        :src="previewUrl" class="w-full h-[75vh] rounded-lg border border-slate-100" />
      <img v-else-if="previewUrl"
        :src="previewUrl" class="max-w-full mx-auto rounded-lg" alt="Document scan" />
    </AppModal>

    <!-- ── Edit Document Details Modal ─────────────────────────────────────── -->
    <AppModal :show="editOpen" title="Edit Document Details" :subtitle="document.tracking_no" size="2xl" @close="editOpen = false">
      <form @submit.prevent="submitEdit" class="space-y-4">

        <!-- Document Type -->
        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1">Document Type <span class="text-red-500">*</span></label>
          <select v-model="editForm.document_type_id" required
            class="app-input">
            <option value="">Select type…</option>
            <option v-for="t in availableEditTypes" :key="t.id" :value="t.id">[{{ t.code }}] {{ t.name }}</option>
          </select>
          <p v-if="editErrors.document_type_id" class="text-xs text-red-500 mt-1">{{ editErrors.document_type_id }}</p>
        </div>

        <!-- Subject -->
        <AppInput v-model="editForm.subject" label="Subject" required :error="editErrors.subject" />

        <!-- Description -->
        <AppTextarea v-model="editForm.description" :rows="2" label="Description" :error="editErrors.description"
          placeholder="Additional details…" />

        <!-- Priority / Urgency -->
        <div class="grid grid-cols-2 gap-3">
          <AppSelect v-model="editForm.priority" label="Priority" :show-blank="false">
            <option>Normal</option><option>Urgent</option><option>Rush</option>
          </AppSelect>
          <AppSelect v-model="editForm.urgency" label="Urgency" :show-blank="false">
            <option>Normal</option><option>Urgent</option><option>Very Urgent</option>
          </AppSelect>
        </div>

        <!-- Deadline -->
        <AppInput v-model="editForm.deadline_at" type="datetime-local" label="Deadline" />

        <!-- Confidential -->
        <label class="flex items-center gap-2 cursor-pointer">
          <input type="checkbox" v-model="editForm.is_confidential" class="rounded border-slate-300 text-indigo-600" />
          <span class="text-sm text-slate-700 flex items-center gap-1">
            <LockClosedIcon class="h-3.5 w-3.5 text-purple-500" /> Mark as confidential
          </span>
        </label>

        <!-- External-only fields -->
        <template v-if="document.origin_type === 'external'">
          <div class="bg-green-50 border border-green-200 rounded-xl p-4 space-y-3">
            <p class="text-xs font-semibold text-green-700 uppercase tracking-wide">External Document Details</p>
            <div class="grid grid-cols-2 gap-3">
              <AppInput v-model="editForm.source_office" label="Source Office" required />
              <AppInput v-model="editForm.sender_name" label="Sender Name" />
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <AppInput v-model="editForm.date_of_document" type="date" label="Doc Date" />
              <AppInput v-model="editForm.date_received" type="date" label="Date Received" />
              <AppInput v-model="editForm.document_number" label="Ref. No." />
            </div>
          </div>
        </template>

      </form>

      <template #footer>
        <AppButton variant="secondary" @click="editOpen = false">Cancel</AppButton>
        <AppButton :loading="editSubmitting" :disabled="editSubmitting" @click="submitEdit">
          Save Changes
        </AppButton>
      </template>
    </AppModal>

  </AdminLayout>
</template>
