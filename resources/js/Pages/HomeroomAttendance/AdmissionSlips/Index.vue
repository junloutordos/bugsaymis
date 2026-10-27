<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import {
  ClipboardDocumentCheckIcon,
  PrinterIcon,
  PaperClipIcon,
} from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTable from '@/Components/AppTable.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppBadge from '@/Components/AppBadge.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String, null], default: null },
  pending: { type: Array, default: () => [] },
  issued: { type: Array, default: () => [] },
  requests: { type: Array, default: () => [] },
  registrarSigner: { type: Object, default: () => ({ name: null, isMe: false, hasPin: false, hasSignatureImage: false }) },
})

// ── Registrar signature (sign as the slip is issued) ────────────────────────
const canSignNow = computed(() => props.registrarSigner.isMe && props.registrarSigner.hasSignatureImage)
const signNow = ref(false)
const signPin = ref('')

function resetSign() {
  signNow.value = canSignNow.value
  signPin.value = ''
}

// The PIN is only needed when the Registrar has set one.
const signMissingPin = computed(() => signNow.value && props.registrarSigner.hasPin && !signPin.value.trim())

const sectionModel = ref(props.sectionId ? String(props.sectionId) : '')

function goto() {
  router.get(route('homeroom-attendance.admission-slips.index'), { section: sectionModel.value }, { preserveState: false })
}

// ── Search (client-side, over the current section's data) ──────────────────
const pendingSearch = ref('')
const issuedSearch = ref('')

const filteredPending = computed(() => {
  const q = pendingSearch.value.trim().toLowerCase()
  if (!q) return props.pending
  return props.pending.filter((r) => r.student_name.toLowerCase().includes(q) || r.infraction_type_label.toLowerCase().includes(q))
})

const filteredIssued = computed(() => {
  const q = issuedSearch.value.trim().toLowerCase()
  if (!q) return props.issued
  return props.issued.filter((s) => s.student_name.toLowerCase().includes(q) || s.infraction_type_label.toLowerCase().includes(q))
})

// ── Issued list pagination (local) ──────────────────────────────────────────
const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(filteredIssued.value.length / PER_PAGE)))
const displayedIssued = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return filteredIssued.value.slice(start, start + PER_PAGE)
})

// ── Stat tiles ───────────────────────────────────────────────────────────────
const stats = computed(() => [
  { label: 'Awaiting Slip', value: props.pending.length, color: 'text-amber-600' },
  { label: 'Issued (this section)', value: props.issued.length, color: 'text-indigo-600' },
])

// ── Issue modal ──────────────────────────────────────────────────────────────
const showModal = ref(false)
const submitting = ref(false)
const active = ref(null)
const excusedStatus = ref('unexcused')
const unexcusedReason = ref('')
const unexcusedReasonOther = ref('')
const reason = ref('')
const offenseCount = ref('')
const inclusiveStart = ref('')
const inclusiveEnd = ref('')
const attachmentType = ref('')
const documentBase64 = ref(null)
const documentName = ref('')

function openSlipModal(record) {
  active.value = record
  excusedStatus.value = 'unexcused'
  unexcusedReason.value = ''
  unexcusedReasonOther.value = ''
  reason.value = ''
  offenseCount.value = ''
  inclusiveStart.value = record.date
  inclusiveEnd.value = record.date
  attachmentType.value = ''
  documentBase64.value = null
  documentName.value = ''
  resetSign()
  showModal.value = true
}

function onFileChange(e) {
  const file = e.target.files?.[0]
  if (!file) return
  documentName.value = file.name
  const reader = new FileReader()
  reader.onload = () => { documentBase64.value = reader.result }
  reader.readAsDataURL(file)
}

async function issueSlip() {
  submitting.value = true
  try {
    await axios.post(route('homeroom-attendance.admission-slips.store'), {
      student_id: active.value.student_id,
      section_id: Number(sectionModel.value),
      infraction_date: active.value.date,
      infraction_type: active.value.infraction_type,
      excused_status: excusedStatus.value,
      unexcused_reason: excusedStatus.value === 'unexcused' ? unexcusedReason.value || null : null,
      unexcused_reason_other: excusedStatus.value === 'unexcused' && unexcusedReason.value === 'others' ? unexcusedReasonOther.value || null : null,
      reason: reason.value || null,
      offense_count: offenseCount.value ? Number(offenseCount.value) : null,
      inclusive_start_date: inclusiveStart.value || null,
      inclusive_end_date: inclusiveEnd.value || null,
      attachment_type: attachmentType.value || null,
      document_base64: documentBase64.value,
      sign_now: signNow.value,
      pin: signNow.value ? signPin.value || null : null,
    })
    showModal.value = false
    router.reload()
    await Swal.fire({ icon: 'success', title: signNow.value ? 'Slip issued and signed' : 'Admission slip issued', timer: 1000, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Failed to issue slip.' })
  } finally {
    submitting.value = false
  }
}

function printSlip(slip) {
  window.open(slip.print_url, '_blank')
}

const SIGNATURE_BADGE = {
  signed: { color: 'green', label: 'Registrar signed' },
  awaiting: { color: 'amber', label: 'Awaiting signature' },
  legacy: { color: 'slate', label: 'Not set up for signing' },
}

// Sign an already-issued slip as the Registrar (same endpoint as the For Signatures page).
async function signSlip(slip) {
  let pin = null
  if (props.registrarSigner.hasPin) {
    const { value, isConfirmed } = await Swal.fire({
      title: 'Sign this slip',
      input: 'password',
      inputLabel: 'Signature PIN',
      inputAttributes: { maxlength: 12, autocomplete: 'off' },
      showCancelButton: true,
      confirmButtonText: 'Sign',
      inputValidator: (v) => (!v ? 'Enter your PIN' : null),
    })
    if (!isConfirmed) return
    pin = value
  }
  try {
    await axios.post(route('homeroom-attendance.signatures.sign'), { slip_ids: [slip.id], pin })
    router.reload()
    await Swal.fire({ icon: 'success', title: 'Slip signed', timer: 1000, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Failed to sign the slip.' })
  }
}

function viewDocument(slip) {
  window.open(slip.document_url, '_blank')
}

// ── Student Requests (submitted from AtlasGo) ──────────────────────────────
const activeTab = ref('queue')
const showReviewModal = ref(false)
const reviewing = ref(null)
const reviewAttachment = ref('')
const reviewNote = ref('')
const reviewOffense = ref('')
const reviewSubmitting = ref(false)
const reviewError = ref('')
// One unit per run of consecutive school days (or per single date once split); each carries its own determination.
const reviewUnits = ref([])

function makeUnit(keys, label, states = {}) {
  const dates = keys.map((k) => k.slice(-10))
  // A date another slip already covers needs no decision; the label shows what the system sees for it now.
  const resolved = keys.every((k) => states[k]?.resolved)
  const current = keys.map((k) => states[k]?.label).find(Boolean)
  return { id: keys[0], keys, from: dates[0], to: dates[dates.length - 1], days: keys.length, label: current ?? label, resolved, states, status: 'excused', reason: '', other: '', note: '' }
}

function openReview(req) {
  reviewing.value = req
  reviewUnits.value = req.runs.map((r) => makeUnit(r.keys, r.label, r.states))
  reviewAttachment.value = req.attachment_type ?? ''
  reviewNote.value = ''
  reviewOffense.value = ''
  reviewError.value = ''
  resetSign()
  showReviewModal.value = true
}

function splitUnit(unit) {
  const i = reviewUnits.value.findIndex((u) => u.id === unit.id)
  reviewUnits.value.splice(i, 1, ...unit.keys.map((k) => ({ ...makeUnit([k], unit.label, unit.states), status: unit.status, reason: unit.reason, other: unit.other, note: unit.note })))
}

function setAllUnits(status) {
  reviewUnits.value.forEach((u) => { if (!u.resolved) u.status = status })
}

const openUnits = computed(() => reviewUnits.value.filter((u) => !u.resolved))
const reviewApprovedCount = computed(() => openUnits.value.filter((u) => u.status !== 'rejected').length)

// With every date already covered there is nothing to decide: approving just closes the request.
const reviewInvalid = computed(() => {
  if (!reviewUnits.value.length) return true
  if (openUnits.value.length && reviewApprovedCount.value === 0) return true
  return openUnits.value.some((u) =>
    (u.status === 'unexcused' && (!u.reason || (u.reason === 'others' && !u.other.trim()))) ||
    (u.status === 'rejected' && !u.note.trim()))
})

function approveRequest() {
  reviewSubmitting.value = true
  const decisions = openUnits.value.flatMap((u) => u.keys.map((key) => (
    u.status === 'rejected'
      ? { key, action: 'reject', note: u.note.trim() }
      : {
          key, action: 'approve', excused_status: u.status,
          unexcused_reason: u.status === 'unexcused' ? u.reason : null,
          unexcused_reason_other: u.status === 'unexcused' && u.reason === 'others' ? u.other : null,
        }
  )))
  router.post(route('homeroom-attendance.admission-slip-requests.approve', reviewing.value.id), {
    decisions,
    attachment_type: reviewAttachment.value || null,
    offense_count: openUnits.value.length === 1 && openUnits.value[0].days === 1 ? reviewOffense.value || null : null,
    note: reviewNote.value || null,
    sign_now: signNow.value && openUnits.value.length > 0,
    pin: signNow.value ? signPin.value || null : null,
  }, {
    preserveScroll: true,
    onSuccess: () => { showReviewModal.value = false },
    onError: (errors) => { reviewError.value = Object.values(errors)[0] ?? 'Could not approve the request.' },
    onFinish: () => { reviewSubmitting.value = false },
  })
}

function rejectRequest() {
  reviewSubmitting.value = true
  router.post(route('homeroom-attendance.admission-slip-requests.reject', reviewing.value.id), {
    note: reviewNote.value,
  }, {
    preserveScroll: true,
    onSuccess: () => { showReviewModal.value = false },
    onFinish: () => { reviewSubmitting.value = false },
  })
}

function viewRequestDocument(req) {
  window.open(req.document_url, '_blank')
}

function formatDate(d) {
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
}
</script>

<template>
  <Head title="Class Admission Slips" />
  <AdminLayout title="Class Admission Slips">
    <AppPageHeader title="Class Admission Slips" subtitle="Determine Excused/Unexcused for students returning from an absence, tardy, or cut class" />
    <div v-if="$page.props.flash?.error" class="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $page.props.flash.error }}</div>
    <div v-if="$page.props.flash?.success" class="mb-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ $page.props.flash.success }}</div>

    <AppCard class="mb-4">
      <AppSelect v-model="sectionModel" label="Section" @update:modelValue="goto">
        <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.levelid }} - {{ s.sectionname }}</option>
      </AppSelect>
    </AppCard>

    <template v-if="sectionId">
      <div class="grid grid-cols-2 gap-3 mb-4 sm:max-w-md">
        <AppCard v-for="item in stats" :key="item.label">
          <p class="text-2xl font-bold" :class="item.color">{{ item.value }}</p>
          <p class="text-xs text-slate-500">{{ item.label }}</p>
        </AppCard>
      </div>

      <div class="flex gap-2 mb-4">
        <button type="button" @click="activeTab = 'queue'"
          :class="activeTab === 'queue' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200'"
          class="px-4 py-2 rounded-lg text-sm font-medium">Queue</button>
        <button type="button" @click="activeTab = 'requests'"
          :class="activeTab === 'requests' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200'"
          class="px-4 py-2 rounded-lg text-sm font-medium">
          Student Requests
          <span v-if="requests.length" class="ml-1 rounded-full bg-amber-100 text-amber-700 px-2 text-xs">{{ requests.length }}</span>
        </button>
      </div>

      <div v-show="activeTab === 'requests'">
        <AppTable :is-empty="!requests.length" :skeleton-cols="5" card>
          <template #head>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Items</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Reason</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Attachment</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Action</th>
            </tr>
          </template>
          <tr v-for="req in requests" :key="req.id" class="hover:bg-slate-50">
            <td class="px-4 py-3 text-slate-700">{{ req.student_name }}</td>
            <td class="px-4 py-3 text-slate-500 text-xs">
              <div v-for="(it, i) in req.items" :key="i">{{ formatDate(it.date) }} — {{ it.label }}</div>
            </td>
            <td class="px-4 py-3 text-slate-500 text-xs">{{ req.reason }}</td>
            <td class="px-4 py-3 text-slate-500 text-xs">
              <button v-if="req.document_url" type="button" class="text-indigo-600 hover:underline" @click="viewRequestDocument(req)">
                {{ req.attachment_type_label ?? 'View file' }}
              </button>
              <span v-else>—</span>
            </td>
            <td class="px-4 py-3 text-right">
              <AppButton @click="openReview(req)">Review</AppButton>
            </td>
          </tr>
        </AppTable>
      </div>

      <div v-show="activeTab === 'queue'">
      <h2 class="text-sm font-semibold text-slate-600 uppercase tracking-wide mb-2">Awaiting Admission Slip</h2>
      <AppFilterBar class="mb-2">
        <input v-model="pendingSearch" type="text" placeholder="Search student or infraction..."
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </AppFilterBar>

      <AppTable :is-empty="!filteredPending.length" :skeleton-cols="5" card class="mb-6">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Infraction</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Subjects</th>
            <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Action</th>
          </tr>
        </template>
        <tr v-for="record in filteredPending" :key="`${record.type}_${record.reference_id}`" class="hover:bg-slate-50">
          <td class="px-4 py-3 text-slate-700">{{ record.student_name }}</td>
          <td class="px-4 py-3 text-slate-500">{{ formatDate(record.date) }}</td>
          <td class="px-4 py-3 text-slate-500">
            <span :class="record.infraction_type === 'cutting_suspected' ? 'text-slate-400' : ''">
              {{ record.infraction_type_label }}
            </span>
            <span v-if="record.infraction_type === 'cut_class'" class="ml-1 text-[11px] text-orange-500 normal-case">(marked by subject teacher)</span>
            <span v-else-if="record.infraction_type === 'cutting_suspected'" class="ml-1 text-[11px] text-slate-400 normal-case">(detected — subject absent, homeroom present)</span>
            <span v-else-if="record.type === 'subject_only'" class="ml-1 text-[11px] text-slate-400 normal-case">(marked by subject teacher, no homeroom record)</span>
            <span v-else-if="record.type === 'flag'" class="ml-1 text-[11px] text-slate-400 normal-case">(marked by adviser on Flag attendance)</span>
          </td>
          <td class="px-4 py-3 text-slate-500 text-xs">{{ record.subjects?.length ? record.subjects.join(', ') : '—' }}</td>
          <td class="px-4 py-3 text-right">
            <AppIconButton label="Issue Slip" variant="primary" @click="openSlipModal(record)">
              <ClipboardDocumentCheckIcon class="h-4 w-4" />
            </AppIconButton>
          </td>
        </tr>
      </AppTable>

      <h2 class="text-sm font-semibold text-slate-600 uppercase tracking-wide mb-2">Recently Issued</h2>
      <AppFilterBar class="mb-2">
        <input v-model="issuedSearch" type="text" placeholder="Search student or infraction..."
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </AppFilterBar>

      <AppTable :is-empty="!displayedIssued.length" :skeleton-cols="5">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Attachment</th>
            <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Actions</th>
          </tr>
        </template>
        <tr v-for="slip in displayedIssued" :key="slip.id" class="hover:bg-slate-50">
          <td class="px-4 py-3 text-slate-700">{{ slip.student_name }}</td>
          <td class="px-4 py-3 text-slate-500">{{ formatDate(slip.infraction_date) }}</td>
          <td class="px-4 py-3">
            <AppBadge :color="slip.excused_status === 'excused' ? 'green' : 'red'">{{ slip.excused_status }}</AppBadge>
            <div v-if="slip.unexcused_reason_label" class="text-xs text-slate-400 mt-0.5">{{ slip.unexcused_reason_label }}</div>
            <div class="mt-1">
              <AppBadge :color="SIGNATURE_BADGE[slip.registrar_signature].color">{{ SIGNATURE_BADGE[slip.registrar_signature].label }}</AppBadge>
            </div>
          </td>
          <td class="px-4 py-3 text-slate-500 text-xs">{{ slip.attachment_type_label ?? '—' }}</td>
          <td class="px-4 py-3 text-right">
            <div class="flex items-center justify-end gap-1.5">
              <AppButton v-if="slip.can_sign" @click="signSlip(slip)">Sign</AppButton>
              <AppIconButton label="Print" @click="printSlip(slip)">
                <PrinterIcon class="h-4 w-4" />
              </AppIconButton>
              <AppIconButton v-if="slip.document_url" label="View Document" @click="viewDocument(slip)">
                <PaperClipIcon class="h-4 w-4" />
              </AppIconButton>
            </div>
          </td>
        </tr>
        <template #footer>
          <PaginationControl :current-page="currentPage" :total-pages="totalPages" :total="filteredIssued.length"
            @prev="currentPage--" @next="currentPage++" @page="currentPage = $event" />
        </template>
      </AppTable>
      </div>
    </template>

    <AppModal :show="showModal" @close="showModal = false" title="Issue Class Admission Slip" size="lg">
      <div v-if="active" class="space-y-3">
        <p class="text-sm text-slate-600">
          <span class="font-medium">{{ active.student_name }}</span> — {{ formatDate(active.date) }} ({{ active.infraction_type_label }})
        </p>
        <div>
          <label class="app-label">Determination</label>
          <div class="flex gap-4 text-sm">
            <label class="flex items-center gap-1.5"><input type="radio" value="excused" v-model="excusedStatus" /> Excused</label>
            <label class="flex items-center gap-1.5"><input type="radio" value="unexcused" v-model="excusedStatus" /> Unexcused</label>
          </div>
        <div v-if="excusedStatus === 'unexcused'">
          <label class="app-label">Reason for Unexcused <span class="text-red-500">*</span></label>
          <select v-model="unexcusedReason" class="app-input">
            <option value="" disabled>Select a reason</option>
            <option value="late_filing">Late Filing</option>
            <option value="no_attachment">No Attachment</option>
            <option value="personal_reason">Personal Reason</option>
            <option value="others">Others</option>
          </select>
          <input v-if="unexcusedReason === 'others'" type="text" v-model="unexcusedReasonOther" maxlength="255" placeholder="Specify the reason"
            class="app-input mt-2" />
        </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Number of {{ active.offense_unit_label }}</label>
            <input type="number" min="1" v-model="offenseCount"
              class="app-input" />
          </div>
          <div>
            <label class="app-label">Attachment</label>
            <select v-model="attachmentType" class="app-input">
              <option value="">None</option>
              <option value="medical_certificate">Medical Certificate</option>
              <option value="parent_letter">Letter from parent/guardian</option>
            </select>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Inclusive Start Date</label>
            <input type="date" v-model="inclusiveStart"
              class="app-input" />
          </div>
          <div>
            <label class="app-label">Inclusive End Date</label>
            <input type="date" v-model="inclusiveEnd"
              class="app-input" />
          </div>
        </div>
        <div>
          <label class="app-label">Reason</label>
          <input type="text" v-model="reason" placeholder="e.g. EA - DSPC Training & Competition"
            class="app-input" />
        </div>
        <div>
          <label class="app-label">Supporting Document (optional)</label>
          <input type="file" accept="image/*,application/pdf" @change="onFileChange"
            class="text-sm text-slate-600" />
          <p v-if="documentName" class="text-xs text-slate-400 mt-1">{{ documentName }}</p>
        </div>
        <div class="rounded-lg border border-slate-200 p-3">
          <label class="app-label">Registrar signature</label>
          <div class="flex items-center gap-2 text-sm">
            <input id="issue-sign-now" type="checkbox" v-model="signNow" :disabled="!canSignNow" />
            <label for="issue-sign-now" class="text-slate-700">Sign now as Registrar</label>
          </div>
          <input v-if="signNow && registrarSigner.hasPin" type="password" inputmode="numeric" autocomplete="off" maxlength="12" v-model="signPin"
            placeholder="Signature PIN" class="app-input mt-2 sm:w-56" />
          <p v-if="!registrarSigner.isMe" class="mt-1 text-xs text-slate-500">
            Only the Registrar Unit head<template v-if="registrarSigner.name"> ({{ registrarSigner.name }})</template> can sign — the slip will wait in their "For Signatures" queue.
          </p>
          <p v-else-if="!registrarSigner.hasSignatureImage" class="mt-1 text-xs text-amber-600">Set your signature image first (Profile → Signature) to sign now.</p>
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showModal = false">Cancel</AppButton>
        <AppButton :loading="submitting" :disabled="signMissingPin" @click="issueSlip">{{ signNow ? 'Issue & Sign' : 'Issue Slip' }}</AppButton>
      </template>
    </AppModal>
    <AppModal :show="showReviewModal" @close="showReviewModal = false" title="Review Slip Request" size="lg">
      <div v-if="reviewing" class="space-y-3">
        <p class="text-sm text-slate-600">
          <span class="font-medium">{{ reviewing.student_name }}</span> — {{ reviewing.items.length }} item(s)
        </p>
        <p class="text-sm text-slate-500">Student's reason: {{ reviewing.reason }}</p>
        <div>
          <div class="flex items-center justify-between mb-1">
            <label class="block text-xs font-medium text-slate-600">Determination per date</label>
            <div class="flex items-center gap-2 text-xs text-slate-500">
              Set all:
              <button type="button" class="text-indigo-600 hover:underline" @click="setAllUnits('excused')">Excused</button>
              <button type="button" class="text-indigo-600 hover:underline" @click="setAllUnits('unexcused')">Unexcused</button>
            </div>
          </div>
          <div class="space-y-2">
            <div v-for="u in reviewUnits" :key="u.id" class="rounded-lg border p-3" :class="u.resolved ? 'border-slate-100 bg-slate-50' : 'border-slate-200'">
              <div class="flex items-start justify-between gap-3">
                <div class="text-sm text-slate-700">
                  <span class="font-medium">{{ u.days > 1 ? `${formatDate(u.from)} – ${formatDate(u.to)}` : formatDate(u.from) }}</span>
                  <span class="text-slate-500"> · {{ u.label }}<template v-if="u.days > 1"> · {{ u.days }} days</template></span>
                  <button v-if="u.days > 1 && !u.resolved" type="button" class="ml-2 text-xs text-indigo-600 hover:underline" @click="splitUnit(u)">Split</button>
                </div>
                <span v-if="u.resolved" class="shrink-0 rounded-full bg-slate-200 px-2.5 py-0.5 text-xs font-medium text-slate-600">Already issued</span>
                <div v-else class="flex gap-3 text-sm shrink-0">
                  <label class="flex items-center gap-1.5"><input type="radio" value="excused" v-model="u.status" /> Excused</label>
                  <label class="flex items-center gap-1.5"><input type="radio" value="unexcused" v-model="u.status" /> Unexcused</label>
                  <label class="flex items-center gap-1.5"><input type="radio" value="rejected" v-model="u.status" /> Not approved</label>
                </div>
              </div>
              <div v-if="!u.resolved && u.status === 'unexcused'" class="mt-2">
                <select v-model="u.reason" class="app-input">
                  <option value="" disabled>Reason for Unexcused (required)</option>
                  <option value="late_filing">Late Filing</option>
                  <option value="no_attachment">No Attachment</option>
                  <option value="personal_reason">Personal Reason</option>
                  <option value="others">Others</option>
                </select>
                <input v-if="u.reason === 'others'" type="text" v-model="u.other" maxlength="255" placeholder="Specify the reason"
                  class="app-input mt-2" />
              </div>
              <div v-else-if="!u.resolved && u.status === 'rejected'" class="mt-2">
                <input type="text" v-model="u.note" maxlength="255" placeholder="Why this date is not approved (shown to the student)"
                  class="app-input" />
              </div>
            </div>
          </div>
          <p v-if="openUnits.length && !reviewApprovedCount" class="mt-2 text-xs text-amber-600">Every date is marked Not approved — use Reject to decline the whole request.</p>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Attachment type</label>
            <select v-model="reviewAttachment" class="app-input">
              <option value="">None</option>
              <option value="medical_certificate">Medical Certificate</option>
              <option value="parent_letter">Letter from parent/guardian</option>
            </select>
          </div>
          <div v-if="openUnits.length === 1 && openUnits[0].days === 1">
            <label class="app-label">Count (optional, e.g. minutes late)</label>
            <input type="number" min="1" v-model="reviewOffense"
              class="app-input" />
          </div>
        </div>
        <div>
          <label class="app-label">Note to student (required to reject the whole request)</label>
          <input type="text" v-model="reviewNote" maxlength="255"
            class="app-input" />
        </div>
        <div v-if="reviewError" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ reviewError }}</div>
        <div v-if="openUnits.length" class="rounded-lg border border-slate-200 p-3">
          <label class="app-label">Registrar signature</label>
          <div class="flex items-center gap-2 text-sm">
            <input id="review-sign-now" type="checkbox" v-model="signNow" :disabled="!canSignNow" />
            <label for="review-sign-now" class="text-slate-700">Sign now as Registrar</label>
          </div>
          <input v-if="signNow && registrarSigner.hasPin" type="password" inputmode="numeric" autocomplete="off" maxlength="12" v-model="signPin"
            placeholder="Signature PIN" class="app-input mt-2 sm:w-56" />
          <p v-if="!registrarSigner.isMe" class="mt-1 text-xs text-slate-500">
            Only the Registrar Unit head<template v-if="registrarSigner.name"> ({{ registrarSigner.name }})</template> can sign — the slip will wait in their "For Signatures" queue.
          </p>
          <p v-else-if="!registrarSigner.hasSignatureImage" class="mt-1 text-xs text-amber-600">Set your signature image first (Profile → Signature) to sign now.</p>
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showReviewModal = false">Cancel</AppButton>
        <AppButton variant="secondary" :loading="reviewSubmitting" :disabled="!reviewNote.trim()" @click="rejectRequest">Reject</AppButton>
        <AppButton :loading="reviewSubmitting" :disabled="reviewInvalid || signMissingPin" @click="approveRequest">{{ signNow ? 'Approve, Issue & Sign' : 'Approve &amp; Issue' }}</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
