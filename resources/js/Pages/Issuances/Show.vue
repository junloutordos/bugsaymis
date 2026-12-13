<script setup>
import { ref, computed } from 'vue'
import { Head, router, useForm, Link } from '@inertiajs/vue3'
import DOMPurify from 'dompurify'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import DigitalSignatureBlock from '@/Components/DigitalSignatureBlock.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import RecipientPicker from '@/Components/RecipientPicker.vue'
import {
  ChevronLeftIcon, DocumentArrowDownIcon,
  CheckCircleIcon, UserGroupIcon, ClockIcon, ShieldCheckIcon,
  PencilSquareIcon, EyeIcon, ArrowPathIcon,
  PlusIcon, ArchiveBoxIcon, ArrowUturnLeftIcon, TrashIcon, FingerPrintIcon, XCircleIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  issuance:         Object,
  recipients:       Array,
  divisions:        Array,
  isAdmin:          Boolean,
  hasPin:           Boolean,
  signatureUri:     String,
  myAcknowledgedAt: String,
  verifyUrl:        String,
  supplements:      Array,
  offices:          Array,
  users:            Array,
  sections:         Array,
  gradeLevels:      Array,
  students:         Array,
  committeeIssuance: { type: Object, default: null },
})

const ci = computed(() => props.committeeIssuance)
const controlYear = computed(() => {
  const parts = (props.issuance.control_number ?? '').split('-')
  return parts.find(p => /^\d{4}$/.test(p)) ?? parts[1]
})
const isCommittee = computed(() => !!ci.value)
const isPending = computed(() => props.issuance.status === 'pending_approval')
// Release controls for non-committee drafts only
const showAdminRelease = computed(() => props.isAdmin && !isCommittee.value)

// ── Committee workflow ─────────────────────────────────────────────────────
const committeePin = ref(null) // 'approve' | 'submit' | null
const committeeBusy = ref(false)
const showReturnModal = ref(false)
const returnReason = ref('')
const returnError = ref('')

const submitLabel = computed(() => ci.value?.approval_mode === 'direct' ? 'Sign & Release' : 'Sign & Submit to OCD')

function showErrors(title, e) {
  Swal.fire({ icon: 'error', title, text: e?.pin ?? Object.values(e ?? {}).flat().join(' ') })
}

function onCommitteePin(pin) {
  const action = committeePin.value
  committeePin.value = null
  committeeBusy.value = true
  const opts = {
    preserveScroll: true,
    onError: e => showErrors('Could not sign', e),
    onFinish: () => { committeeBusy.value = false },
  }
  if (action === 'approve') {
    router.post(route('issuances.approve', props.issuance.id), { pin }, opts)
  } else if (action === 'submit') {
    router.post(route('pm-committees.issuances.submit', [ci.value.committee.id, props.issuance.id]), { pin }, opts)
  }
}

function openReturn() {
  returnReason.value = ''
  returnError.value = ''
  showReturnModal.value = true
}

function submitReturn() {
  if (!returnReason.value.trim()) { returnError.value = 'A reason is required.'; return }
  committeeBusy.value = true
  router.post(route('issuances.return', props.issuance.id), { reason: returnReason.value.trim() }, {
    preserveScroll: true,
    onSuccess: () => { showReturnModal.value = false },
    onError: e => { returnError.value = e?.reason ?? Object.values(e ?? {}).flat().join(' ') },
    onFinish: () => { committeeBusy.value = false },
  })
}

const timeline = computed(() => {
  const c = ci.value
  if (!c) return []
  const st = props.issuance.status
  const steps = [
    { key: 'draft', label: 'Drafted', who: props.issuance.creator?.name, at: props.issuance.created_at, done: true },
    { key: 'submit', label: c.approval_mode === 'direct' ? 'Signed by chair' : 'Signed by chair & submitted',
      who: c.submitted_by?.name, at: c.submitted_at, done: !!c.submitted_at || st !== 'draft' },
  ]
  if (c.approval_mode !== 'direct') {
    steps.push({ key: 'approve', label: 'OCD approved', who: c.approved_by?.name, at: c.approved_at, done: !!c.approved_at })
  }
  steps.push({ key: 'release', label: 'Released', who: null, at: props.issuance.released_at, done: st === 'released' })
  return steps
})

// ── Release flow (for drafts) ──────────────────────────────────────────────
const showReleasePanel = ref(false)
const showPinModal     = ref(false)
const submitting       = ref(false)
const releaseErrors    = ref({})
const releaseTargeting = ref({
  all_staff: false, office_ids: [], division_ids: [], user_ids: [],
  all_students: false, section_ids: [], grade_levels: [], student_ids: [],
})

function openRelease() {
  showReleasePanel.value = true
}

const hasAnyReleaseRecipientSelected = computed(() => {
  const t = releaseTargeting.value
  return t.all_staff || t.all_students
    || t.office_ids.length || t.division_ids.length || t.user_ids.length
    || t.section_ids.length || t.grade_levels.length || t.student_ids.length
})

const releaseErrorMessages = computed(() => Object.values(releaseErrors.value ?? {}).flat().filter(Boolean))

function onPinVerified(pin) {
  showPinModal.value = false
  submitting.value   = true
  releaseErrors.value = {}
  router.post(route('issuances.release', props.issuance.id), {
    ...releaseTargeting.value,
    pin,
  }, {
    onSuccess: () => { submitting.value = false; showReleasePanel.value = false },
    onError:   e  => { releaseErrors.value = e; submitting.value = false },
    preserveScroll: true,
  })
}

// ── Acknowledge ────────────────────────────────────────────────────────────
const ackForm     = useForm({})
const ackDone     = ref(!!props.myAcknowledgedAt)

function acknowledge() {
  ackForm.post(route('issuances.acknowledge', props.issuance.id), {
    onSuccess: () => { ackDone.value = true },
    preserveScroll: true,
  })
}

// ── Add Recipient (post-release) ───────────────────────────────────────────
const showAddRecipientModal = ref(false)
const addTargeting = ref({
  all_staff: false, office_ids: [], division_ids: [], user_ids: [],
  all_students: false, section_ids: [], grade_levels: [], student_ids: [],
})
const addingRecipients   = ref(false)
const addRecipientErrors = ref({})

const hasAnyAddRecipientSelected = computed(() => {
  const t = addTargeting.value
  return t.all_staff || t.all_students
    || t.office_ids.length || t.division_ids.length || t.user_ids.length
    || t.section_ids.length || t.grade_levels.length || t.student_ids.length
})

const addRecipientErrorMessages = computed(() => Object.values(addRecipientErrors.value ?? {}).flat().filter(Boolean))

function openAddRecipientModal() {
  addTargeting.value = {
    all_staff: false, office_ids: [], division_ids: [], user_ids: [],
    all_students: false, section_ids: [], grade_levels: [], student_ids: [],
  }
  addRecipientErrors.value = {}
  showAddRecipientModal.value = true
}

function submitAddRecipients() {
  if (!hasAnyAddRecipientSelected.value) return
  addingRecipients.value = true
  addRecipientErrors.value = {}
  router.post(route('issuances.recipients.add', props.issuance.id), addTargeting.value, {
    preserveScroll: true,
    onSuccess: () => { addingRecipients.value = false; showAddRecipientModal.value = false },
    onError: e => { addRecipientErrors.value = e; addingRecipients.value = false },
  })
}

// ── Scan preview ───────────────────────────────────────────────────────────
const showScanModal  = ref(false)

// ── QR copy ───────────────────────────────────────────────────────────────
const qrCopied = ref(false)
function copyVerifyUrl() {
  navigator.clipboard.writeText(props.verifyUrl ?? '')
  qrCopied.value = true
  setTimeout(() => { qrCopied.value = false }, 2000)
}

// ── Helpers — local badge colour mapping (mirrors Issuances/Index.vue) ─────
function typeColor(type) {
  const map = {
    SO:     'indigo',
    TO:     'blue',
    MEMO:   'purple',
    OO:     'blue',
    AO:     'amber',
    CIRC:   'green',
    NOTICE: 'red',
  }
  return map[type] ?? 'slate'
}

function statusColor(status) {
  if (status === 'pending_approval') return 'amber'
  return status === 'released' ? 'green' : 'slate'
}
const statusText = (status) => status === 'pending_approval' ? 'Pending approval' : status

const EMAIL_STATUS_COLOR = { sent: 'green', failed: 'red', pending: 'amber', skipped: 'slate' }
const EMAIL_STATUS_LABEL = { sent: 'Emailed', failed: 'Email failed', pending: 'Email pending', skipped: 'No email on file' }

function resendEmail(recipient) {
  Swal.fire({
    icon: 'question',
    title: 'Resend issuance email?',
    text: `${props.issuance.display_number} will be re-sent to ${recipient.user?.name ?? recipient.student?.full_name ?? 'this recipient'}.`,
    showCancelButton: true,
    confirmButtonText: 'Resend',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.post(route('issuances.recipients.resend', [props.issuance.id, recipient.id]), {}, { preserveScroll: true })
  })
}

// ── Bulk resend (all / selected) ────────────────────────────────────────────
const selectedRecipientIds = ref([])

function toggleSelect(id) {
  const idx = selectedRecipientIds.value.indexOf(id)
  if (idx === -1) selectedRecipientIds.value.push(id)
  else selectedRecipientIds.value.splice(idx, 1)
}

function toggleSelectAll() {
  if (selectedRecipientIds.value.length === (props.recipients ?? []).length) {
    selectedRecipientIds.value = []
  } else {
    selectedRecipientIds.value = (props.recipients ?? []).map(r => r.id)
  }
}

function resendBulk(ids, label, onlyUnsent = false) {
  if (!ids.length) return
  Swal.fire({
    icon: 'question',
    title: onlyUnsent ? 'Send to those not yet emailed?' : 'Resend issuance email?',
    text: onlyUnsent
      ? `${props.issuance.display_number} will be sent to ${ids.length} recipient(s) who have not received the email yet.`
      : `${props.issuance.display_number} will be re-sent to ${ids.length} recipient(s)${label ? ` (${label})` : ''}.`,
    showCancelButton: true,
    confirmButtonText: onlyUnsent ? 'Send' : 'Resend',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.post(route('issuances.recipients.resendBulk', props.issuance.id), { recipient_ids: ids, only_unsent: onlyUnsent }, {
      preserveScroll: true,
      onSuccess: () => { selectedRecipientIds.value = [] },
    })
  })
}

function resendAll() {
  resendBulk((props.recipients ?? []).map(r => r.id), 'all recipients')
}

const unsentIds = computed(() => (props.recipients ?? [])
  .filter(r => r.email_status === 'pending' || r.email_status === 'failed')
  .map(r => r.id))

function resendUnsent() {
  resendBulk(unsentIds.value, null, true)
}

function resendSelected() {
  resendBulk(selectedRecipientIds.value)
}

function fmtDt(d) {
  if (!d) return '—'
  return new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' })
}

const staffRecipients = computed(() => (props.recipients ?? []).filter(r => !r.student))
const ackCount    = computed(() => staffRecipients.value.filter(r => r.acknowledged_at).length)
const totalCount  = computed(() => staffRecipients.value.length)
const ackPercent  = computed(() => totalCount.value ? Math.round((ackCount.value / totalCount.value) * 100) : 0)

function archiveRecord() {
  Swal.fire({
    icon: 'question', title: 'Archive this record?',
    input: 'textarea', inputLabel: 'Archive note (optional)', inputPlaceholder: 'Reason or filing note…',
    showCancelButton: true, confirmButtonText: 'Archive', confirmButtonColor: '#d97706',
  }).then(result => {
    if (result.isConfirmed) router.post(route('issuances.archive', props.issuance.id), { reason: result.value || null }, { preserveScroll: true })
  })
}

function unarchiveRecord() {
  Swal.fire({ icon: 'question', title: 'Restore from archive?', showCancelButton: true, confirmButtonText: 'Restore' })
    .then(result => {
      if (result.isConfirmed) router.post(route('issuances.unarchive', props.issuance.id), {}, { preserveScroll: true })
    })
}

function deleteDraft() {
  Swal.fire({
    icon: 'warning', title: 'Delete this draft permanently?',
    text: 'Its uploaded file and draft record will be removed. This cannot be undone.',
    showCancelButton: true, confirmButtonText: 'Delete Draft', confirmButtonColor: '#dc2626',
  }).then(result => {
    if (result.isConfirmed) router.delete(route('issuances.destroy', props.issuance.id))
  })
}
</script>

<template>
  <Head :title="`${issuance.display_number} — Issuance`" />
  <AdminLayout :title="issuance.display_number">
    <div class="max-w-7xl mx-auto space-y-6">

      <!-- Back -->
      <Link :href="route('issuances.index')"
        class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800">
        <ChevronLeftIcon class="h-4 w-4" /> Back to Issuances
      </Link>

      <!-- ── Document Header ─────────────────────────────────────────────── -->
      <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
        <!-- Colour band -->
        <div class="h-1.5 bg-indigo-600"></div>

        <div class="p-6">
          <div>
            <div class="flex flex-wrap items-center gap-2 mb-2">
              <span class="font-mono font-bold text-slate-800 text-base">{{ issuance.display_number }}</span>
              <AppBadge :color="typeColor(issuance.type)">{{ issuance.is_supplement ? issuance.document_kind_label : issuance.type_label }}</AppBadge>
              <AppBadge :key="issuance.status" :color="statusColor(issuance.status)" class="capitalize">{{ statusText(issuance.status) }}</AppBadge>
              <AppBadge v-if="issuance.archived_at" color="slate">Archived</AppBadge>
              <Link v-if="ci" :href="route('pm-committees.show', { committee: ci.committee.id, tab: 'issuances' })"
                class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100">
                <UserGroupIcon class="h-3.5 w-3.5" /> Issued by {{ ci.committee.name }}
              </Link>
            </div>
            <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ issuance.title }}</h1>
            <p class="text-xs text-slate-500 mt-1">
              Issued by <strong>{{ issuance.creator?.name }}</strong>
              <span v-if="issuance.released_at"> · Released {{ fmtDt(issuance.released_at) }}</span>
            </p>
            <Link v-if="issuance.parent_issuance" :href="route('issuances.show', issuance.parent_issuance.id)"
              class="mt-2 inline-block text-xs font-medium text-indigo-600 hover:text-indigo-800">
              Related to {{ issuance.parent_issuance.control_number }} — {{ issuance.parent_issuance.title }}
            </Link>

            <!-- Actions -->
            <div class="mt-5 pt-5 border-t border-slate-100 flex flex-wrap items-center gap-2">
              <!-- Acknowledge (staff) -->
              <AppButton v-if="!isAdmin && issuance.status === 'released' && !ackDone"
                @click="acknowledge" :disabled="ackForm.processing">
                <CheckCircleIcon class="h-4 w-4" /> Acknowledge Receipt
              </AppButton>
              <div v-else-if="!isAdmin && ackDone"
                class="flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-success-600 bg-success-50 border border-success-100 rounded-lg">
                <CheckCircleIcon class="h-4 w-4" /> Acknowledged
              </div>

              <!-- Release (admin, draft) -->
              <!-- Committee workflow actions -->
              <template v-if="ci">
                <AppButton v-if="ci.can_edit && issuance.status === 'draft'" as="link" variant="secondary"
                  :href="route('pm-committees.issuances.edit', [ci.committee.id, issuance.id])">
                  <PencilSquareIcon class="h-4 w-4" /> Edit
                </AppButton>
                <AppButton v-if="ci.can_edit && ci.can_sign && issuance.status === 'draft'" :disabled="committeeBusy"
                  @click="committeePin = 'submit'">
                  <FingerPrintIcon class="h-4 w-4" /> {{ submitLabel }}
                </AppButton>
              </template>

              <AppButton v-if="showAdminRelease && issuance.status === 'draft'" @click="openRelease">
                Sign & Release
              </AppButton>

              <AppButton v-if="isAdmin && !issuance.is_supplement && issuance.status === 'released' && !issuance.archived_at"
                as="link" :href="route('issuances.supplements.create', issuance.id)" variant="secondary">
                <PlusIcon class="h-4 w-4" /> Add Related Document
              </AppButton>

              <!-- Download PDF -->
              <AppButton v-if="issuance.status === 'released'"
                as="a" :href="route('issuances.pdf', issuance.id)" target="_blank" variant="secondary">
                <DocumentArrowDownIcon class="h-4 w-4" /> PDF
              </AppButton>

              <!-- View scan -->
              <AppButton v-if="issuance.has_attachment" variant="secondary" @click="showScanModal = true">
                <EyeIcon class="h-4 w-4" /> View Scan
              </AppButton>
              <AppButton v-if="isAdmin && !issuance.archived_at && (!isCommittee || issuance.status === 'released')" variant="secondary" @click="archiveRecord">
                <ArchiveBoxIcon class="h-4 w-4" /> Archive
              </AppButton>
              <AppButton v-if="isAdmin && issuance.archived_at" variant="secondary" @click="unarchiveRecord">
                <ArrowUturnLeftIcon class="h-4 w-4" /> Restore
              </AppButton>
              <AppButton v-if="showAdminRelease && issuance.status === 'draft'" variant="danger" @click="deleteDraft">
                <TrashIcon class="h-4 w-4" /> Delete
              </AppButton>
            </div>
          </div>
        </div>
      </div>

      <!-- Returned notice -->
      <div v-if="ci && ci.return_reason && issuance.status === 'draft'"
        class="rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-700">
        <p class="font-semibold">Returned by OCD<span v-if="ci.returned_at" class="font-normal text-xs"> · {{ fmtDt(ci.returned_at) }}</span></p>
        <p class="mt-0.5">{{ ci.return_reason }}</p>
      </div>

      <!-- Approval timeline -->
      <AppCard v-if="ci" title="Approval workflow">
        <ol class="grid gap-4 sm:grid-flow-col sm:auto-cols-fr">
          <li v-for="(st, idx) in timeline" :key="st.key" class="flex items-start gap-3">
            <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold"
              :class="st.done ? 'bg-success-500 text-white' : 'bg-slate-100 text-slate-400'">
              <span v-if="st.done">✓</span><span v-else>{{ idx + 1 }}</span>
            </span>
            <div class="min-w-0">
              <p class="text-sm font-medium" :class="st.done ? 'text-slate-800' : 'text-slate-400'">{{ st.label }}</p>
              <p v-if="st.who" class="text-xs text-slate-500 truncate">{{ st.who }}</p>
              <p v-if="st.at" class="text-[11px] text-slate-400">{{ fmtDt(st.at) }}</p>
            </div>
          </li>
        </ol>
      </AppCard>

      <!-- OCD approval panel -->
      <AppCard v-if="ci && ci.can_approve && isPending" title="Awaiting your approval">
        <div class="space-y-3">
          <p class="text-sm text-slate-600">
            Submitted by <strong>{{ ci.submitted_by?.name ?? '—' }}</strong>
            <span v-if="ci.submitted_by?.position"> ({{ ci.submitted_by.position }})</span>
            <span v-if="ci.submitted_at"> on {{ fmtDt(ci.submitted_at) }}</span>.
            Review the content below, then approve to countersign and release it, or return it to the committee.
          </p>
          <p v-if="ci.pending_summary" class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
            <span class="text-slate-500">Recipients:</span> {{ ci.pending_summary }}
          </p>
          <div class="flex flex-wrap gap-2">
            <AppButton :disabled="committeeBusy" @click="committeePin = 'approve'">
              <CheckCircleIcon class="h-4 w-4" /> Approve & Release
            </AppButton>
            <AppButton variant="danger" :disabled="committeeBusy" @click="openReturn">
              <XCircleIcon class="h-4 w-4" /> Return to committee
            </AppButton>
          </div>
        </div>
      </AppCard>

      <div class="grid grid-cols-1 lg:grid-cols-5 gap-6">

        <!-- ── Document Body ──────────────────────────────────────────────── -->
        <div class="lg:col-span-3 space-y-6">

          <!-- Content -->
          <AppCard v-if="issuance.content" title="Content">
            <!-- Official letterhead preview -->
            <div class="border border-slate-200 rounded-lg bg-slate-50/50 p-6">
              <div class="text-center border-b border-slate-200 pb-3 mb-4">
                <p class="text-xs font-bold text-slate-700 tracking-wide">PHILIPPINE SCIENCE HIGH SCHOOL</p>
                <p class="text-xs text-slate-500">Caraga Region Campus</p>
              </div>
              <div class="text-center mb-4">
                <p class="text-sm font-bold uppercase tracking-widest text-slate-800">{{ issuance.is_supplement ? issuance.document_kind_label : issuance.type_label }}</p>
                <p class="text-xs text-slate-500 mt-0.5">
                  {{ issuance.is_supplement ? issuance.display_number : `No. ${issuance.control_number.split('-').slice(-1)[0]}, S. ${controlYear}` }}
                </p>
              </div>
              <div class="text-sm text-slate-700 leading-relaxed prose prose-sm max-w-none" v-html="DOMPurify.sanitize(issuance.content ?? '')"></div>
            </div>
          </AppCard>

          <AppCard v-else-if="issuance.has_attachment">
            <EmptyState :icon="PencilSquareIcon" title="This issuance has an attached scanned document." :subtitle="issuance.attachment_filename">
              <AppButton class="mt-3" variant="secondary" size="sm" @click="showScanModal = true">
                View Scan
              </AppButton>
            </EmptyState>
          </AppCard>

          <!-- Signature block -->
          <AppCard v-if="issuance.signature">
            <template #header>
              <h3 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2">
                <ShieldCheckIcon class="h-4 w-4 text-success-500" /> Digital Signature
              </h3>
            </template>
            <DigitalSignatureBlock
              :image="issuance.signature.sig_uri"
              :name="issuance.signature.signer?.name"
              :position="issuance.signature.signer?.position"
              :signed-at="issuance.signature.signed_at" />
          </AppCard>

          <AppCard v-if="!issuance.is_supplement" title="Related Documents">
            <div v-if="supplements?.length" class="divide-y divide-slate-100">
              <Link v-for="item in supplements" :key="item.id" :href="route('issuances.show', item.id)"
                class="flex items-start justify-between gap-3 py-3 first:pt-0 last:pb-0 hover:text-indigo-700">
                <div class="min-w-0">
                  <div class="flex flex-wrap items-center gap-2">
                    <AppBadge :color="item.kind === 'corrigendum' || item.kind === 'erratum' ? 'red' : 'blue'">{{ item.kind_label }}</AppBadge>
                    <span class="text-xs font-semibold text-slate-700">{{ item.reference_number }}</span>
                    <AppBadge v-if="item.archived_at" color="slate">Archived</AppBadge>
                    <AppBadge v-else :color="statusColor(item.status)" class="capitalize">{{ item.status }}</AppBadge>
                  </div>
                  <p class="mt-1 truncate text-sm text-slate-700">{{ item.title }}</p>
                  <p v-if="isAdmin && item.status === 'released'" class="mt-1 text-xs text-slate-400">
                    {{ item.acknowledged_count }}/{{ item.recipients_count }} acknowledged
                  </p>
                </div>
                <span class="shrink-0 text-xs font-medium text-indigo-600">View →</span>
              </Link>
            </div>
            <EmptyState v-else title="No related documents" subtitle="No addendum, erratum, corrigendum, or appendix has been added." />
          </AppCard>
        </div>

        <!-- ── Right panel ────────────────────────────────────────────────── -->
        <div class="lg:col-span-2 space-y-5 lg:sticky lg:top-6 lg:self-start">

          <div class="space-y-3">
            <!-- QR + Verification -->
            <AppCard v-if="issuance.status === 'released'" title="Verification QR">
              <div class="theme-light mx-auto mb-3 flex w-fit justify-center rounded-lg bg-white p-2" v-html="issuance.qr_svg"></div>
              <AppButton variant="secondary" size="sm" block @click="copyVerifyUrl">
                {{ qrCopied ? '✓ Copied!' : 'Copy verification link' }}
              </AppButton>
              <p class="text-[11px] text-slate-400 text-center mt-2">Scan to verify authenticity</p>
            </AppCard>

            <AppCard v-if="issuance.archived_at" title="Archive Record">
              <p class="text-xs text-slate-500">Archived {{ fmtDt(issuance.archived_at) }}</p>
              <p v-if="issuance.archive_reason" class="mt-2 text-sm text-slate-700">{{ issuance.archive_reason }}</p>
            </AppCard>

            <!-- Hash -->
            <AppCard v-if="issuance.content_hash" title="Content Hash">
              <p class="font-mono text-[11px] text-slate-500 break-all bg-slate-50 rounded p-2">{{ issuance.content_hash }}</p>
              <p class="text-[11px] text-slate-400 mt-1">SHA-256 tamper detection</p>
            </AppCard>
          </div>

          <!-- Acknowledgment progress (admin) -->
          <AppCard v-if="isAdmin && issuance.status === 'released'">
            <template #header>
              <div class="w-full space-y-2.5">
                <h3 class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider flex items-center gap-1.5">
                  <UserGroupIcon class="h-3.5 w-3.5" /> Acknowledgments
                </h3>
                <div class="flex flex-wrap items-center gap-1.5">
                  <AppButton v-if="!issuance.archived_at" size="sm" variant="secondary" @click="openAddRecipientModal">
                    <PlusIcon class="h-3.5 w-3.5" /> Add Recipient
                  </AppButton>
                  <AppButton v-if="selectedRecipientIds.length" size="sm" variant="secondary" @click="resendSelected">
                    <ArrowPathIcon class="h-3.5 w-3.5" /> Resend Selected ({{ selectedRecipientIds.length }})
                  </AppButton>
                  <AppButton v-if="unsentIds.length" size="sm" variant="primary" @click="resendUnsent">
                    <ArrowPathIcon class="h-3.5 w-3.5" /> Send to Unsent ({{ unsentIds.length }})
                  </AppButton>
                  <AppButton v-if="totalCount" size="sm" variant="secondary" @click="resendAll">
                    <ArrowPathIcon class="h-3.5 w-3.5" /> Resend All
                  </AppButton>
                </div>
              </div>
            </template>
            <div class="flex items-center gap-3 mb-2">
              <div class="flex-1 bg-slate-100 rounded-full h-2 overflow-hidden">
                <div class="bg-success-500 h-full rounded-full transition-all" :style="`width:${ackPercent}%`"></div>
              </div>
              <span class="text-xs font-bold text-slate-700 shrink-0">{{ ackCount }}/{{ totalCount }}</span>
            </div>
            <p class="text-xs text-slate-500">{{ ackPercent }}% acknowledged</p>

            <label v-if="totalCount" class="mt-3 flex items-center gap-1.5 text-[11px] text-slate-400 cursor-pointer select-none">
              <input type="checkbox"
                :checked="selectedRecipientIds.length === totalCount"
                @change="toggleSelectAll"
                class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-3.5 w-3.5" />
              Select all
            </label>

            <div class="mt-1.5 max-h-64 overflow-y-auto space-y-1">
              <div v-for="r in recipients" :key="r.id"
                class="flex items-center justify-between py-1.5 border-b border-slate-50 last:border-0 gap-2">
                <div class="flex items-center gap-2 min-w-0 flex-1">
                  <input type="checkbox" :checked="selectedRecipientIds.includes(r.id)" @change="toggleSelect(r.id)"
                    class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 h-3.5 w-3.5 shrink-0" />
                  <div class="min-w-0 flex-1">
                    <p class="text-xs font-medium text-slate-700 truncate">{{ r.user?.name ?? r.student?.full_name ?? r.office?.name ?? '—' }}</p>
                    <p v-if="r.user?.position" class="text-[11px] text-slate-400 truncate">{{ r.user.position }}</p>
                    <p v-else-if="r.student" class="text-[11px] text-slate-400 truncate">Student</p>
                    <p v-if="r.email_status === 'failed' && r.email_error" class="text-[11px] text-red-500 truncate" :title="r.email_error">{{ r.email_error }}</p>
                  </div>
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                  <AppBadge :color="EMAIL_STATUS_COLOR[r.email_status] ?? 'slate'">
                    {{ EMAIL_STATUS_LABEL[r.email_status] ?? r.email_status }}
                  </AppBadge>
                  <button v-if="r.email_status !== 'sent'" type="button"
                    @click="resendEmail(r)"
                    class="p-1 rounded-lg text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors" title="Resend email">
                    <ArrowPathIcon class="h-3.5 w-3.5" />
                  </button>
                  <span v-if="!r.student && r.acknowledged_at" class="text-success-500 text-xs" title="Acknowledged">✓</span>
                  <ClockIcon v-else-if="!r.student" class="h-3.5 w-3.5 text-slate-300" />
                </div>
              </div>
            </div>
          </AppCard>

          <!-- Release panel (draft) -->
          <AppCard v-if="showAdminRelease && issuance.status === 'draft' && showReleasePanel" title="Release Settings">
            <div class="space-y-3">
              <div v-if="releaseErrorMessages.length" class="bg-red-50 border border-red-200 rounded-lg p-3 text-sm text-red-700 space-y-1">
                <p v-for="(msg, i) in releaseErrorMessages" :key="i">{{ msg }}</p>
              </div>

              <div v-if="issuance.is_supplement" class="rounded-lg border border-indigo-100 bg-indigo-50 px-3 py-2 text-xs text-indigo-700">
                Recipients will be inherited from {{ issuance.parent_issuance?.control_number }}. Each recipient will receive and acknowledge this document separately.
              </div>
              <RecipientPicker v-else
                v-model="releaseTargeting"
                :offices="offices" :divisions="divisions" :users="users"
                :sections="sections" :grade-levels="gradeLevels" :students="students"
              />

              <p v-if="!issuance.is_supplement && !hasAnyReleaseRecipientSelected" class="text-xs text-red-600">
                ⚠ Select at least one recipient before releasing.
              </p>
              <p class="text-xs text-warning-700 bg-warning-50 rounded-lg px-3 py-2">
                ⚠ This will sign and release the issuance permanently.
              </p>

              <AppButton block @click="showPinModal = true" :disabled="!issuance.is_supplement && !hasAnyReleaseRecipientSelected">
                Sign & Release Now
              </AppButton>
            </div>
          </AppCard>
        </div>
      </div>
    </div>

    <!-- PIN Modal -->
    <DigitalSignaturePin
      v-if="showPinModal"
      :show="showPinModal"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      @close="showPinModal = false"
      @cancel="showPinModal = false"
      @confirm="onPinVerified"
    />

    <!-- Committee PIN -->
    <DigitalSignaturePin
      v-if="committeePin"
      :show="!!committeePin"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      :confirm-label="committeePin === 'approve' ? 'Sign & Approve' : submitLabel"
      @cancel="committeePin = null"
      @confirm="onCommitteePin"
    />

    <!-- Return to committee -->
    <AppModal :show="showReturnModal" title="Return to committee" size="md" @close="showReturnModal = false">
      <AppTextarea v-model="returnReason" label="Reason" :required="true" :rows="4" :error="returnError"
        placeholder="Tell the committee what needs to change" />
      <template #footer>
        <AppButton variant="secondary" @click="showReturnModal = false">Cancel</AppButton>
        <AppButton variant="danger" :disabled="committeeBusy || !returnReason.trim()" :loading="committeeBusy" @click="submitReturn">
          Return
        </AppButton>
      </template>
    </AppModal>

    <!-- Add Recipient Modal -->
    <AppModal :show="showAddRecipientModal" title="Add Recipient" size="lg" @close="showAddRecipientModal = false">
      <div class="space-y-5">
        <div v-if="addRecipientErrorMessages.length" class="bg-red-50 border border-red-200 rounded-lg p-3 text-sm text-red-700 space-y-1">
          <p v-for="(msg, i) in addRecipientErrorMessages" :key="i">{{ msg }}</p>
        </div>

        <RecipientPicker
          v-model="addTargeting"
          :offices="offices" :divisions="divisions" :users="users"
          :sections="sections" :grade-levels="gradeLevels" :students="students"
        />

        <p v-if="!hasAnyAddRecipientSelected" class="text-xs text-red-600">
          ⚠ Select at least one recipient to add.
        </p>
      </div>

      <template #footer>
        <AppButton variant="secondary" @click="showAddRecipientModal = false">Cancel</AppButton>
        <AppButton :disabled="addingRecipients || !hasAnyAddRecipientSelected" :loading="addingRecipients" @click="submitAddRecipients">
          {{ addingRecipients ? 'Adding…' : 'Add & Notify' }}
        </AppButton>
      </template>
    </AppModal>

    <!-- Scan preview modal -->
    <AppModal :show="showScanModal" :title="issuance.attachment_filename" size="4xl" body-class="p-2" @close="showScanModal = false">
      <iframe :src="route('issuances.scan', issuance.id)"
        class="w-full h-[78vh] rounded-lg border border-slate-100" />
    </AppModal>

  </AdminLayout>
</template>
