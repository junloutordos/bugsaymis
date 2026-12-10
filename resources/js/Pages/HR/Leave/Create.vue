<template>
  <Head title="File Leave Application" />
  <AdminLayout title="File Leave Application">
    <div class="max-w-2xl mx-auto space-y-6">

      <AppPageHeader title="File Leave Application" subtitle="Submit a new leave request for approval." />

      <!-- COS: not entitled to leave credits -->
      <div v-if="isCos && cosNotice" class="bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-xs text-slate-600">
        {{ cosNotice }}
      </div>

      <!-- Credits summary -->
      <div v-if="credits.length || (isTeaching && balances?.SC)" class="bg-blue-50 border border-blue-100 rounded-xl px-4 py-3">
        <p class="text-xs font-semibold text-blue-600 uppercase tracking-wide mb-2">Leave Credit Balance ({{ currentYear }})</p>
        <div class="flex flex-wrap gap-3">
          <div v-for="c in credits" :key="c.id" class="text-xs">
            <span class="font-medium text-slate-700">{{ c.leave_type?.name }}:</span>
            <span class="ml-1 font-bold" :class="Number(c.balance ?? c.earned) > 0 ? 'text-success-600' : 'text-danger-500'">
              {{ c.balance ?? (Number(c.earned) - Number(c.used ?? 0)) }} days
            </span>
          </div>
          <div v-if="isTeaching && balances?.SC" class="text-xs">
            <span class="font-medium text-slate-700">Service Credits:</span>
            <span class="ml-1 font-bold" :class="Number(balances.SC.balance) > 0 ? 'text-success-600' : 'text-danger-500'">
              {{ balances.SC.balance }} days
            </span>
          </div>
        </div>
        <p v-if="isTeaching" class="text-[11px] text-slate-500 mt-2">
          As Teaching personnel, you don't accrue Sick Leave directly — Sick Leave filings are covered by your Service Credits instead.
        </p>
      </div>

      <!-- Form -->
      <AppCard>
        <div class="space-y-5">

          <!-- 6.A Leave Type -->
          <div>
            <label class="block text-xs font-semibold text-slate-600 uppercase tracking-wide mb-2">
              6.A Type of Leave to be Availed of <span class="text-red-500">*</span>
            </label>
            <p v-if="form.errors.leave_type_id" class="text-red-500 text-xs mb-2">{{ form.errors.leave_type_id }}</p>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1.5">
              <label
                v-for="lt in officialLeaveTypes"
                :key="lt.code"
                class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer"
                :class="{ 'opacity-40 cursor-not-allowed': !typeByCode[lt.code] }"
                :title="!isEligibleByEmploymentType(lt.code) ? 'Not typically applicable to your employment type — you may still file if this applies to you.' : null"
              >
                <input
                  type="radio"
                  :value="lt.code"
                  v-model="selectedCode"
                  :disabled="!typeByCode[lt.code]"
                  @change="selectLeaveType(lt.code)"
                  class="accent-indigo-600"
                />
                {{ lt.label }}
                <span v-if="typeByCode[lt.code] && !isEligibleByEmploymentType(lt.code)"
                      class="text-[11px] text-amber-500 font-normal">(may not apply)</span>
              </label>

              <!-- Other purpose row -->
              <label class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
                <input
                  type="radio"
                  value="__other__"
                  v-model="selectedCode"
                  @change="onSelectOtherPurpose"
                  class="accent-indigo-600"
                />
                <span>Other purpose:</span>
              </label>
            </div>

            <!-- Other purpose sub-options -->
            <div v-if="selectedCode === '__other__'" class="mt-2 ml-6 space-y-1.5 border-l-2 border-slate-100 pl-4">
              <label
                v-for="opt in otherPurposeOptions"
                :key="opt.code"
                class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer"
                :class="{ 'opacity-40 cursor-not-allowed': !typeByCode[opt.code] }"
                :title="!isEligibleByEmploymentType(opt.code) ? 'Not typically applicable to your employment type — you may still file if this applies to you.' : null"
              >
                <input
                  type="radio"
                  :value="opt.code"
                  v-model="otherPurposeCode"
                  :disabled="!typeByCode[opt.code]"
                  @change="selectOtherPurpose(opt.code)"
                  class="accent-indigo-600"
                />
                {{ opt.label }}
                <span v-if="typeByCode[opt.code] && !isEligibleByEmploymentType(opt.code)"
                      class="text-[11px] text-amber-500 font-normal">(may not apply)</span>
              </label>
            </div>
          </div>

          <!-- Teaching + Sick Leave coverage note -->
          <div v-if="isTeaching && activeCode === 'SL'"
               class="bg-indigo-50 border border-indigo-100 rounded-lg px-3 py-2 text-xs text-indigo-700">
            <template v-if="slBalance > 0">
              Your Sick Leave balance covers {{ slBalance }} day(s); any additional day(s) will be covered by your Service Credits ({{ scBalance }} day(s) available).
            </template>
            <template v-else-if="scBalance > 0">
              You don't accrue Sick Leave credits directly as Teaching personnel — this filing will be covered by your Service Credits ({{ scBalance }} day(s) available).
            </template>
            <template v-else>
              You have no Sick Leave balance or Service Credits on file — this filing will be recorded as Leave Without Pay unless covered otherwise. You can still submit; HR will review.
            </template>
          </div>

          <!-- 6.B Leave Details (conditional) -->
          <div v-if="showLeaveDetails">
            <label class="block text-xs font-semibold text-slate-600 uppercase tracking-wide mb-2">
              6.B Details of Leave
            </label>

            <div v-if="leaveDetailOptions.length" class="space-y-1.5">
              <label
                v-for="opt in leaveDetailOptions"
                :key="opt.value"
                class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer"
              >
                <input
                  type="radio"
                  :value="opt.value"
                  v-model="form.leave_details"
                  class="accent-indigo-600"
                />
                {{ opt.label }}
              </label>
            </div>

            <AppInput
              v-if="showSpecify"
              v-model="form.leave_details_specify"
              placeholder="Please specify…"
              class="mt-2"
            />
          </div>

          <!-- Filing rule for the chosen leave: info / warning / alert -->
          <div v-if="activeType" class="space-y-2" aria-live="polite">
            <div class="flex items-start gap-2.5 rounded-xl border border-blue-100 bg-blue-50 px-3.5 py-2.5 text-xs text-blue-800">
              <InformationCircleIcon class="mt-0.5 h-4 w-4 shrink-0" />
              <p><span class="font-semibold">{{ activeType.name }}.</span> {{ activeType.filing_rule }}</p>
            </div>

            <div v-if="filing && filing.blocked" class="flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-800" role="alert">
              <ExclamationCircleIcon class="mt-0.5 h-4 w-4 shrink-0" />
              <p><span class="font-semibold">{{ filing.title }}.</span> {{ filing.message }}</p>
            </div>
            <div v-else-if="filing && filing.flag" class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900" role="status">
              <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
              <div class="space-y-2">
                <p><span class="font-semibold">{{ filing.title }}.</span> {{ filing.message }}</p>
                <label v-if="filing.needs_ack || form.late_filing_ack" class="flex items-start gap-2 text-sm text-amber-900 cursor-pointer">
                  <input type="checkbox" v-model="form.late_filing_ack" class="mt-0.5 accent-indigo-600" />
                  <span>This is an emergency or unavoidable. My reason below explains why this leave could not be filed earlier.</span>
                </label>
              </div>
            </div>
            <p v-if="form.errors.late_filing_ack" class="text-xs text-red-500">{{ form.errors.late_filing_ack }}</p>
          </div>

          <!-- Date Selection (multi-date, non-consecutive) -->
          <div>
            <label class="block text-xs font-semibold text-slate-600 uppercase tracking-wide mb-2">
              Leave Date(s) <span class="text-red-500">*</span>
            </label>
            <p class="text-xs text-slate-400 mb-2">You can add multiple non-consecutive dates.</p>
            <p v-if="form.errors.dates" class="text-red-500 text-xs mb-2">{{ form.errors.dates }}</p>

            <!-- Date adder -->
            <div class="flex gap-2 items-center">
              <div class="flex-1">
                <AppInput
                  v-model="dateInput"
                  type="date"
                  @keydown.enter.prevent="addDate"
                />
              </div>
              <AppButton type="button" @click="addDate">Add Date</AppButton>
            </div>

            <!-- Date range: adds every day in the range as chips you can still remove one by one -->
            <div v-if="activeType?.allow_date_range" class="mt-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
              <p class="text-xs font-medium text-slate-600 mb-2">
                Or add a date range
                <span class="font-normal text-slate-400">({{ activeType.counts_calendar_days ? 'every calendar day, weekends included' : 'Monday to Friday only' }})</span>
              </p>
              <div class="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <AppInput v-model="rangeFrom" label="From" type="date" />
                <AppInput v-model="rangeTo" label="To" type="date" :min="rangeFrom || undefined" />
                <AppButton type="button" variant="secondary" :disabled="!rangeFrom || !rangeTo" @click="addRange">Add range</AppButton>
              </div>
              <p v-if="rangeNote" class="mt-2 text-xs" :class="rangeNote.error ? 'text-red-500' : 'text-slate-500'">{{ rangeNote.text }}</p>
            </div>

            <!-- Selected dates chips -->
            <div v-if="selectedDates.length" class="mt-3 flex flex-wrap gap-2">
              <div
                v-for="d in sortedDates"
                :key="d"
                class="inline-flex items-center gap-1.5 bg-indigo-50 border border-indigo-200 text-indigo-700 text-xs font-medium px-2.5 py-1 rounded-full"
              >
                <span>{{ formatDate(d) }}</span>
                <button
                  type="button"
                  @click="removeDate(d)"
                  class="text-indigo-400 hover:text-indigo-700 leading-none"
                  title="Remove"
                ><XMarkIcon class="h-4 w-4 shrink-0" /></button>
              </div>
            </div>

            <!-- Working days preview -->
            <div v-if="selectedDates.length" class="mt-2 bg-slate-50 rounded-lg px-4 py-2 text-sm text-slate-600">
              Selected: <strong class="text-slate-800">{{ selectedDates.length }}</strong> date(s) &mdash;
              {{ activeType?.counts_calendar_days ? 'Calendar days' : 'Estimated working days' }}: <strong class="text-slate-800">{{ computedDays }}</strong>
            </div>
          </div>

          <!-- Reason -->
          <div>
            <AppTextarea v-model="form.reason" label="Reason" required placeholder="Say why you are filing this leave (at least 10 characters)…" :rows="3" :error="form.errors.reason" />
            <p class="mt-1 flex items-center justify-between text-xs" :class="reasonOk ? 'text-slate-400' : 'text-amber-600'">
              <span>Required. Approvers read this.</span>
              <span>{{ reasonLength }} / 10 minimum</span>
            </p>
          </div>

          <!-- Supporting Document: read in the browser and sent inside the JSON body (multipart uploads are blocked) -->
          <div>
            <label class="app-label">Supporting Document <span class="font-normal text-slate-400">(PDF/JPG/PNG, max 5MB)</span></label>
            <input ref="documentInput" @change="onPickDocument"
                   type="file" accept=".pdf,.jpg,.jpeg,.png"
                   class="w-full text-sm text-slate-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border file:border-slate-200 file:text-xs file:font-medium file:bg-slate-50 hover:file:bg-slate-100" />
            <p v-if="documentReading" class="text-slate-400 text-xs mt-1">Reading file…</p>
            <p v-if="documentError || form.errors.supporting_document || form.errors.supporting_document_base64" class="text-red-500 text-xs mt-1">
              {{ documentError || form.errors.supporting_document || form.errors.supporting_document_base64 }}
            </p>
          </div>

          <!-- What is still missing -->
          <div v-if="missing.length" class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900" role="status">
            <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
            <div>
              <p class="font-semibold">Before you can file:</p>
              <ul class="mt-0.5 list-disc pl-4 space-y-0.5"><li v-for="m in missing" :key="m">{{ m }}</li></ul>
            </div>
          </div>

          <!-- Actions -->
          <div class="flex gap-3 justify-end pt-2">
            <AppButton as="link" variant="secondary" :href="route('hr.leave.index')">Cancel</AppButton>
            <AppButton type="button" @click="openPinModal" :disabled="form.processing || documentReading || missing.length > 0" :loading="form.processing">
              {{ form.processing ? 'Filing…' : 'File Application' }}
            </AppButton>
          </div>

        </div>
      </AppCard>
    </div>
    <DigitalSignaturePin
      :show="showSubmitPin"
      :hasPin="hasPin"
      :signatureUri="signatureUri"
      :loading="pinLoading"
      confirmLabel="Sign & File"
      @confirm="handlePinConfirm"
      @cancel="handlePinCancel"
    />
  </AdminLayout>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import axios from 'axios'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppButton from '@/Components/AppButton.vue'
import { XMarkIcon, InformationCircleIcon, ExclamationTriangleIcon, ExclamationCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  leaveTypes:     Array,
  credits:        Array,
  balances:       { type: Object, default: () => ({}) },
  isTeaching:     { type: Boolean, default: false },
  isCos:          { type: Boolean, default: false },
  cosNotice:      { type: String, default: null },
  hasPin:         { type: Boolean, default: false },
  signatureUri:   { type: String, default: null },
  employmentType: { type: String, default: null },
})

const currentYear = new Date().getFullYear()

// Official CSC form 6.A leave types in order
const officialLeaveTypes = [
  { code: 'VL',      label: 'Vacation Leave' },
  { code: 'FL',      label: 'Mandatory/Forced Leave' },
  { code: 'SL',      label: 'Sick Leave' },
  { code: 'ML',      label: 'Maternity Leave' },
  { code: 'PL',      label: 'Paternity Leave' },
  { code: 'SPL',     label: 'Special Privilege Leave' },
  { code: 'SL-SOLO', label: 'Solo Parent Leave' },
  { code: 'STUDY',   label: 'Study Leave' },
  { code: 'SL-VAWC', label: '10-Day VAWC Leave' },
  { code: 'RP',      label: 'Rehabilitation Privilege' },
  { code: 'SLBW',    label: 'Special Leave Benefits for Women' },
  { code: 'SECL',    label: 'Special Emergency (Calamity) Leave' },
  { code: 'AL',      label: 'Adoption Leave' },
  { code: 'WL',      label: 'Wellness Leave (5 days/year)' },
]

const otherPurposeOptions = [
  { code: 'MONO', label: 'Monetization of Leave Credits' },
  { code: 'TL',   label: 'Terminal Leave' },
  { code: 'CTO',  label: 'Compensatory Time Off' },
]

// code → leaveType object map
const typeByCode = computed(() => {
  const map = {}
  for (const t of props.leaveTypes) map[t.code] = t
  return map
})

// Soft eligibility check — only greys out a leave type (never hides/blocks filing) when
// BOTH the employee's employment_type is on file AND the leave type restricts
// applicable_employment_types. If either is unset, the type stays enabled — this keeps
// filing unaffected while employee_profiles.employment_type coverage is still incomplete.
const isEligibleByEmploymentType = (code) => {
  const lt = typeByCode.value[code]
  if (!lt || !props.employmentType) return true
  const allowed = lt.applicable_employment_types
  if (!allowed || !allowed.length) return true
  return allowed.includes(props.employmentType)
}

const selectedCode     = ref('')
const otherPurposeCode = ref('')
const dateInput        = ref('')
const selectedDates    = ref([])   // plain ref — avoids reactive-proxy issues with FormData

const form = useForm({
  leave_type_id:         '',
  dates:                 [],
  leave_details:         '',
  leave_details_specify: '',
  reason:                '',
  late_filing_ack:       false,
  supporting_document_base64: null,   // data URI of the attachment, or null
  pin:                   null,
})

// ── Supporting document ──────────────────────────────────────────────────────
const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024
const DOCUMENT_TYPES     = ['application/pdf', 'image/jpeg', 'image/png']
const documentInput   = ref(null)
const documentError   = ref('')
const documentReading = ref(false)

const resetDocument = (message = '') => {
  form.supporting_document_base64 = null
  documentError.value = message
  if (documentInput.value) documentInput.value.value = ''
}

const onPickDocument = (e) => {
  const file = e.target.files?.[0] ?? null
  form.clearErrors('supporting_document', 'supporting_document_base64')
  resetDocument()
  if (!file) return
  if (!DOCUMENT_TYPES.includes(file.type)) return resetDocument('Only PDF, JPG or PNG files are allowed.')
  if (file.size > MAX_DOCUMENT_BYTES)      return resetDocument('The file is too large (max 5 MB).')

  documentReading.value = true
  const reader = new FileReader()
  reader.onload  = () => { form.supporting_document_base64 = reader.result; documentReading.value = false }
  reader.onerror = () => { documentReading.value = false; resetDocument('Could not read that file. Please choose it again.') }
  reader.readAsDataURL(file)
}

const showSubmitPin = ref(false)
const pinLoading = ref(false)

const openPinModal = () => { showSubmitPin.value = true }
const handlePinCancel = () => { showSubmitPin.value = false }
const handlePinConfirm = (pin) => {
  form.pin = pin || null
  showSubmitPin.value = false
  submit()
}

// ── Leave type selection ─────────────────────────────────────────────────────

const selectLeaveType = (code) => {
  otherPurposeCode.value     = ''
  form.leave_type_id         = typeByCode.value[code]?.id ?? ''
  form.leave_details         = ''
  form.leave_details_specify = ''
}

const onSelectOtherPurpose = () => {
  otherPurposeCode.value     = ''
  form.leave_type_id         = ''
  form.leave_details         = ''
  form.leave_details_specify = ''
}

const selectOtherPurpose = (code) => {
  form.leave_type_id         = typeByCode.value[code]?.id ?? ''
  form.leave_details         = ''
  form.leave_details_specify = ''
}

// Opened by Dyna as ?dyna_type=VL&dyna_dates=2026-12-01,2026-12-02&dyna_reason=...
// Prefill only: the person reviews the form, signs with their PIN and submits it themselves.
onMounted(() => {
  const q = new URLSearchParams(window.location.search)
  const code = q.get('dyna_type')
  if (code && typeByCode.value[code]) {
    if (otherPurposeOptions.some((o) => o.code === code)) {
      selectedCode.value = '__other__'
      otherPurposeCode.value = code
    } else {
      selectedCode.value = code
    }
    form.leave_type_id = typeByCode.value[code].id
  }
  for (const d of (q.get('dyna_dates') || '').split(',')) {
    if (/^\d{4}-\d{2}-\d{2}$/.test(d) && !selectedDates.value.includes(d)) selectedDates.value.push(d)
  }
  const reason = q.get('dyna_reason')
  if (reason) form.reason = reason.slice(0, 1000)
})

const activeCode = computed(() => {
  if (selectedCode.value === '__other__') return otherPurposeCode.value
  return selectedCode.value
})

// Teaching staff only accrue real SL via the SSD/CID special division chief
// exception — usually 0. Service Credits cover the shortfall on approval.
const slBalance = computed(() => Number(props.balances?.SL?.balance ?? 0))
const scBalance = computed(() => Number(props.balances?.SC?.balance ?? 0))

// ── 6.B details ──────────────────────────────────────────────────────────────

const showLeaveDetails = computed(() =>
  ['VL', 'SL', 'SPL', 'STUDY', 'SLBW'].includes(activeCode.value)
)

const leaveDetailOptions = computed(() => {
  const code = activeCode.value
  if (code === 'VL') return [
    { value: 'within_philippines', label: 'Within the Philippines' },
    { value: 'abroad',             label: 'Abroad' },
  ]
  if (code === 'SL') return [
    { value: 'in_hospital', label: 'In Hospital (Confinement)' },
    { value: 'out_patient', label: 'Out Patient' },
  ]
  if (code === 'SPL') return [
    { value: 'graduation', label: 'Graduation/Board Exam' },
    { value: 'enrollment', label: 'Enrollment' },
    { value: 'wedding',    label: 'Wedding/Anniversary' },
    { value: 'burial',     label: 'Burial/Death Anniversary' },
    { value: 'accident',   label: 'Accident' },
    { value: 'other',      label: 'Other' },
  ]
  if (code === 'STUDY') return [
    { value: 'master_degree',    label: "Completion of Master's Degree" },
    { value: 'bar_board_review', label: 'BAR/Board Examination Review' },
  ]
  return []
})

const showSpecify = computed(() => {
  const code    = activeCode.value
  const details = form.leave_details
  if (code === 'SLBW') return true
  if (code === 'SPL' && details === 'other') return true
  if ((code === 'VL' || code === 'SL') && details !== '') return true
  return false
})

// ── Multi-date picker ─────────────────────────────────────────────────────────

const sortedDates = computed(() =>
  [...selectedDates.value].sort((a, b) => a.localeCompare(b))
)

const addDate = () => {
  const d = dateInput.value
  if (!d) return
  if (selectedDates.value.includes(d)) return  // no duplicates
  selectedDates.value.push(d)
  dateInput.value = ''
}

const removeDate = (d) => {
  const idx = selectedDates.value.indexOf(d)
  if (idx !== -1) selectedDates.value.splice(idx, 1)
}

const formatDate = (iso) => {
  const [y, m, day] = iso.split('-')
  const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']
  return `${months[+m - 1]} ${+day}, ${y}`
}

// Days counted: every calendar day for Maternity/Paternity (weekends included), Monday to Friday otherwise
const computedDays = computed(() => {
  if (activeType.value?.counts_calendar_days) return selectedDates.value.length
  return selectedDates.value.filter(iso => {
    const dow = new Date(iso + 'T00:00:00').getDay()
    return dow !== 0 && dow !== 6
  }).length
})

// ── Date range ────────────────────────────────────────────────────────────────

const MAX_RANGE_DAYS = 366
const rangeFrom = ref('')
const rangeTo   = ref('')
const rangeNote = ref(null)

const addRange = () => {
  rangeNote.value = null
  if (!rangeFrom.value || !rangeTo.value) return
  const start = new Date(rangeFrom.value + 'T00:00:00')
  const end   = new Date(rangeTo.value + 'T00:00:00')
  if (end < start) { rangeNote.value = { error: true, text: 'The end date is before the start date.' }; return }
  if ((end - start) / 86400000 + 1 > MAX_RANGE_DAYS) { rangeNote.value = { error: true, text: `A range can cover at most ${MAX_RANGE_DAYS} days.` }; return }

  const calendar = !!activeType.value?.counts_calendar_days
  const pad = (n) => String(n).padStart(2, '0')
  let added = 0
  for (const d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
    if (!calendar && (d.getDay() === 0 || d.getDay() === 6)) continue
    const iso = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
    if (!selectedDates.value.includes(iso)) { selectedDates.value.push(iso); added++ }
  }
  rangeNote.value = added
    ? { error: false, text: `Added ${added} date(s). Remove any you do not need.` }
    : { error: true, text: 'No new dates were added. They are weekends or already selected.' }
  rangeFrom.value = ''
  rangeTo.value = ''
}

// ── Filing rules (the server is the single source of truth) ───────────────────

const activeType = computed(() => typeByCode.value[activeCode.value] ?? null)
const filing = ref(null)
let filingTimer = null

const checkFiling = async () => {
  if (!activeType.value || !selectedDates.value.length) { filing.value = null; return }
  try {
    const { data } = await axios.get(route('hr.leave.filing-check'), {
      params: { leave_type_id: activeType.value.id, dates: [...selectedDates.value], ack: form.late_filing_ack ? 1 : 0 },
    })
    filing.value = data
  } catch {
    filing.value = null   // the server still enforces the rules on submit
  }
}

watch([activeType, () => selectedDates.value.length, () => form.late_filing_ack], () => {
  clearTimeout(filingTimer)
  filingTimer = setTimeout(checkFiling, 250)
})
// A new leave type or a fresh date set starts without a leftover emergency tick.
watch([activeType, () => selectedDates.value.length], () => { if (!filing.value?.flag) form.late_filing_ack = false })

// ── What is still missing ─────────────────────────────────────────────────────

const reasonLength = computed(() => (form.reason || '').trim().length)
const reasonOk = computed(() => reasonLength.value >= 10)

const missing = computed(() => {
  const out = []
  if (!activeType.value) out.push('Choose the type of leave.')
  if (!selectedDates.value.length) out.push('Add at least one leave date.')
  if (filing.value?.blocked) out.push('Fix the leave dates: ' + filing.value.title.toLowerCase() + '.')
  if (!reasonOk.value) out.push('Write a reason of at least 10 characters.')
  if (filing.value?.needs_ack && !form.late_filing_ack) out.push('Tick the emergency box to file this leave late.')
  return out
})

// ── Submit ────────────────────────────────────────────────────────────────────

function submit() {
  // Copy into form as a plain array right before posting so Inertia's
  // objectToFormData receives a normal array, not a reactive proxy.
  form.dates = [...selectedDates.value]
  form.post(route('hr.leave.store'))
}
</script>
