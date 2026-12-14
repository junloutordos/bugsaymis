<template>
  <Head :title="pageTitle" />
  <AdminLayout :title="pageTitle">
    <div class="max-w-3xl mx-auto space-y-6">

      <AppPageHeader :title="pageTitle"
        :subtitle="application ? `${application.control_no}: you can change it until HR certifies it.` : 'Submit a new leave request for approval.'" />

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
              :placeholder="illnessRequired ? 'Specify the illness (required)' : 'Please specify…'"
              :error="form.errors.leave_details_specify"
              class="mt-2"
            />
            <p v-if="form.errors.leave_details" class="mt-1 text-xs text-red-600">{{ form.errors.leave_details }}</p>
          </div>

          <!-- Leave dates, then what the filing rules say about them, directly underneath -->
          <section aria-labelledby="leave-dates-heading">
            <h3 id="leave-dates-heading" class="text-xs font-semibold text-slate-600 uppercase tracking-wide">
              Leave Date(s) <span class="text-red-500">*</span>
            </h3>
            <p class="mt-1 flex items-start gap-1.5 text-xs text-slate-500">
              <InformationCircleIcon class="mt-px h-4 w-4 shrink-0 text-indigo-500" />
              <span v-if="activeType"><span class="font-semibold text-slate-700">{{ activeType.name }}.</span> {{ activeType.filing_rule }}</span>
              <span v-else>Choose the type of leave above to see when it can be filed.</span>
            </p>
            <p v-if="form.errors.dates" class="mt-2 text-xs text-red-500">{{ form.errors.dates }}</p>

            <div class="mt-3 grid gap-3 md:grid-cols-[19rem_1fr] md:items-start">
              <LeaveDateCalendar
                v-model="selectedDates"
                :today="today"
                :min-date="minDate"
                :allow-range="activeType ? !!activeType.allow_date_range : true"
                :calendar-days="!!activeType?.counts_calendar_days"
                :holidays="holidays"
              />

              <div class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                  {{ activeType?.counts_calendar_days ? 'Calendar days' : 'Working days' }}
                </p>
                <p class="font-heading text-3xl font-semibold tabular-nums text-slate-900">{{ computedDays }}</p>

                <p v-if="!selectedDates.length" class="mt-1 text-xs text-slate-400">No dates chosen yet.</p>
                <template v-else>
                  <ul class="mt-3 flex max-h-44 flex-wrap gap-1.5 overflow-y-auto">
                    <li v-for="d in sortedDates" :key="d"
                      class="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-white py-1 pl-2.5 pr-1.5 text-xs font-medium text-indigo-700">
                      {{ formatDate(d) }}
                      <button type="button" @click="removeDate(d)" :aria-label="`Remove ${formatDate(d)}`"
                        class="rounded-full p-0.5 text-indigo-400 hover:bg-indigo-50 hover:text-indigo-700"><XMarkIcon class="h-3.5 w-3.5" /></button>
                    </li>
                  </ul>
                  <button type="button" @click="selectedDates = []" class="mt-3 text-xs font-medium text-slate-500 underline-offset-2 hover:text-slate-800 hover:underline">Clear all</button>
                </template>

                <p v-for="n in dateNotes" :key="n" class="mt-2 text-xs leading-relaxed text-slate-500">{{ n }}</p>
              </div>
            </div>

            <div class="mt-3" aria-live="polite">
              <div v-if="filing?.blocked" class="flex items-start gap-3 rounded-2xl border border-red-200 bg-red-50 p-4 text-red-800" role="alert">
                <ExclamationCircleIcon class="mt-0.5 h-5 w-5 shrink-0" />
                <div>
                  <p class="text-sm font-semibold">{{ filing.title }}</p>
                  <p class="mt-0.5 text-xs leading-relaxed">{{ filing.message }}</p>
                </div>
              </div>

              <div v-else-if="filing && (filing.flag || filing.show_emergency)" class="rounded-2xl border border-amber-200 bg-amber-50/70 p-4">
                <div class="flex items-start gap-3">
                  <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
                  <div class="min-w-0">
                    <p class="text-sm font-semibold text-amber-900">{{ filing.title }}</p>
                    <p class="mt-0.5 text-xs leading-relaxed text-amber-800">{{ filing.message }}</p>
                  </div>
                </div>

                <label v-if="filing.show_emergency"
                  class="mt-3 flex cursor-pointer items-start gap-3 rounded-xl border bg-white p-3.5 transition focus-within:ring-2 focus-within:ring-indigo-500"
                  :class="form.late_filing_ack ? 'border-indigo-500 shadow-sm ring-1 ring-indigo-500' : 'border-slate-200 hover:border-indigo-300'">
                  <input type="checkbox" v-model="form.late_filing_ack" class="mt-0.5 h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-0 focus:ring-offset-0" />
                  <span class="min-w-0 flex-1">
                    <span class="flex flex-wrap items-center gap-2">
                      <span class="text-sm font-semibold text-slate-900">This is an emergency</span>
                      <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide"
                        :class="filing.emergency_required ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-500'">
                        {{ filing.emergency_required ? 'Required' : 'Optional' }}
                      </span>
                    </span>
                    <span class="mt-0.5 block text-xs leading-relaxed text-slate-500">
                      I could not file this leave earlier. I will tick my reason below. Approvers will see it marked as an emergency.
                    </span>
                  </span>
                </label>
                <p v-if="form.errors.late_filing_ack" class="mt-2 text-xs text-red-600">{{ form.errors.late_filing_ack }}</p>
              </div>

              <p v-else-if="filing" class="inline-flex items-center gap-1.5 text-xs font-medium text-success-700">
                <CheckCircleIcon class="h-4 w-4" />Filed on time
              </p>
            </div>
          </section>

          <!-- Reason: ticked for Wellness Leave and emergencies, so no sensitive details are typed; otherwise typed -->
          <fieldset v-if="reasonChoices">
            <legend class="app-label">Reason <span class="text-red-500">*</span></legend>
            <p v-if="needsDatesForReason" class="text-xs text-slate-500">Add your leave dates first.</p>
            <div v-else class="space-y-2">
              <label v-for="(label, code) in reasonChoices" :key="code"
                class="flex cursor-pointer items-start gap-3 rounded-xl border bg-white p-3 text-sm text-slate-700 transition focus-within:ring-2 focus-within:ring-indigo-500"
                :class="form.reason_codes.includes(code) ? 'border-indigo-500 ring-1 ring-indigo-500' : 'border-slate-200 hover:border-indigo-300'">
                <input type="checkbox" :value="code" v-model="form.reason_codes" class="mt-0.5 h-5 w-5 shrink-0 rounded border-slate-300 text-indigo-600 focus:ring-0 focus:ring-offset-0" />
                <span class="min-w-0">{{ label }}</span>
              </label>
              <p class="text-xs text-slate-400">{{ Object.keys(reasonChoices).length > 1 ? 'Tick all that apply. ' : '' }}Approvers see what you tick; do not add other details.</p>
            </div>
            <p v-if="form.errors.reason_codes" class="mt-1 text-xs text-red-600">{{ form.errors.reason_codes }}</p>
          </fieldset>
          <div v-else>
            <AppTextarea v-model="form.reason" :label="form.late_filing_ack ? 'Reason for the emergency' : 'Reason'" required :placeholder="form.late_filing_ack ? 'What happened, and why could it not be filed earlier? (at least 10 characters)' : 'Say why you are filing this leave (at least 10 characters)…'" :rows="3" :error="form.errors.reason" />
            <p class="mt-1 flex items-center justify-between text-xs" :class="reasonOk ? 'text-slate-400' : 'text-amber-600'">
              <span>Required. Approvers read this.</span>
              <span>{{ reasonLength }} / 10 minimum</span>
            </p>
          </div>

          <!-- Supporting Document: read in the browser and sent inside the JSON body (multipart uploads are blocked) -->
          <div>
            <label class="app-label">Supporting Document <span class="font-normal text-slate-400">(PDF/JPG/PNG, max 5MB)</span></label>
            <div v-if="application?.has_document" class="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600">
              <a :href="route('hr.leave.document', application.id)" target="_blank" rel="noopener" class="font-medium text-indigo-600 hover:text-indigo-800">A file is attached</a>
              <label v-if="!form.supporting_document_base64" class="flex cursor-pointer items-center gap-1.5">
                <input type="checkbox" v-model="form.remove_document" class="rounded border-slate-300 text-indigo-600" />
                Remove it
              </label>
              <span class="text-slate-400">Choosing a new file replaces it.</span>
            </div>
            <input ref="documentInput" @change="onPickDocument"
                   type="file" accept=".pdf,.jpg,.jpeg,.png"
                   class="w-full text-sm text-slate-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border file:border-slate-200 file:text-xs file:font-medium file:bg-slate-50 hover:file:bg-slate-100" />
            <p v-if="documentReading" class="text-slate-400 text-xs mt-1">Reading file…</p>
            <p v-if="documentError || form.errors.supporting_document || form.errors.supporting_document_base64" class="text-red-500 text-xs mt-1">
              {{ documentError || form.errors.supporting_document || form.errors.supporting_document_base64 }}
            </p>
          </div>

          <p v-if="form.errors.revision || form.errors.pin" class="rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-700" role="alert">
            {{ form.errors.revision || form.errors.pin }}
          </p>

          <!-- What is still missing -->
          <div v-if="missing.length" class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900" role="status">
            <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
            <div>
              <p class="font-semibold">{{ application ? 'Before you can save:' : 'Before you can file:' }}</p>
              <ul class="mt-0.5 list-disc pl-4 space-y-0.5"><li v-for="m in missing" :key="m">{{ m }}</li></ul>
            </div>
          </div>

          <!-- Actions -->
          <div class="flex gap-3 justify-end pt-2">
            <AppButton as="link" variant="secondary" :href="application ? route('hr.leave.show', application.id) : route('hr.leave.index')">Cancel</AppButton>
            <AppButton type="button" @click="openPinModal" :disabled="form.processing || documentReading || missing.length > 0" :loading="form.processing">
              {{ application ? (form.processing ? 'Saving…' : 'Save Changes') : (form.processing ? 'Filing…' : 'File Application') }}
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
      :confirmLabel="application ? 'Sign & Save' : 'Sign & File'"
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
import LeaveDateCalendar from '@/Components/HR/LeaveDateCalendar.vue'
import { CheckCircleIcon, XMarkIcon, InformationCircleIcon, ExclamationTriangleIcon, ExclamationCircleIcon } from '@heroicons/vue/24/outline'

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
  today:          { type: String, required: true },
  holidays:       { type: Array, default: () => [] },
  reasonOptions:  { type: Object, required: true },
  /** The pending application being edited; null when filing a new one. */
  application:    { type: Object, default: null },
})

const editing = props.application
const pageTitle = editing ? 'Edit Leave Application' : 'File Leave Application'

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

// Initial values, not later assignments, so the watchers below do not treat the prefill as a change.
const initialCode = editing?.leave_type_code ?? ''
const initialIsOther = otherPurposeOptions.some((o) => o.code === initialCode)

const selectedCode     = ref(initialIsOther ? '__other__' : initialCode)
const otherPurposeCode = ref(initialIsOther ? initialCode : '')
const selectedDates    = ref([...(editing?.dates ?? [])])

const form = useForm({
  leave_type_id:         editing?.leave_type_id ?? '',
  dates:                 [],
  leave_details:         editing?.leave_details ?? '',
  leave_details_specify: editing?.leave_details_specify ?? '',
  // A ticked reason is stored as wording too; do not put that wording back into the text box.
  reason:                editing?.reason_codes?.length ? '' : (editing?.reason ?? ''),
  reason_codes:          [...(editing?.reason_codes ?? [])],
  late_filing_ack:       editing?.emergency_declared ?? false,
  supporting_document_base64: null,   // data URI of the attachment, or null
  remove_document:       false,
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
  if (editing) return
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

const removeDate = (d) => { selectedDates.value = selectedDates.value.filter((x) => x !== d) }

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

// ── Filing rules (the server is the single source of truth) ───────────────────

const activeType = computed(() => typeByCode.value[activeCode.value] ?? null)

// The earliest date the calendar offers; the server still decides (see LeaveFilingRules).
const shiftDays = (iso, days) => {
  const d = new Date(iso + 'T00:00:00Z')
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}
const minDate = computed(() => {
  const t = activeType.value
  if (!t) return ''
  return t.allows_late_filing ? shiftDays(props.today, -Number(t.max_days_after)) : shiftDays(props.today, Number(t.min_days_notice))
})

// Things worth knowing about the chosen dates: holidays among them, and weekends that do not count.
const dateNotes = computed(() => {
  const notes = []
  const names = Object.fromEntries(props.holidays.map((h) => [h.date, h.name]))
  const onHoliday = sortedDates.value.filter((d) => names[d])
  if (onHoliday.length && !activeType.value?.counts_calendar_days) {
    notes.push(`${onHoliday.map((d) => `${formatDate(d)} is ${names[d]}`).join('; ')}. Remove it if you do not need leave that day.`)
  }
  const weekends = selectedDates.value.length - computedDays.value
  if (weekends > 0) notes.push(`${weekends} weekend date(s) are not counted.`)
  return notes
})

// Editing without touching the type or dates: the rules already judged them when the leave was filed.
const unchanged = computed(() => !!editing
  && activeType.value?.id === editing.leave_type_id
  && sortedDates.value.join() === editing.dates.join())

const filing = ref(null)
let filingTimer = null

let filingRequest = 0

const checkFiling = async () => {
  const request = ++filingRequest
  if (unchanged.value || !activeType.value || !selectedDates.value.length) { filing.value = null; return }
  try {
    const { data } = await axios.get(route('hr.leave.filing-check'), {
      params: { leave_type_id: activeType.value.id, dates: [...selectedDates.value], ack: form.late_filing_ack ? 1 : 0 },
    })
    if (request === filingRequest) filing.value = data   // a slower, older answer is dropped
  } catch {
    if (request === filingRequest) filing.value = null   // the server still enforces the rules on submit
  }
}

const scheduleCheck = () => {
  clearTimeout(filingTimer)
  filingTimer = setTimeout(checkFiling, 250)
}

// The tick is a statement about these dates and this leave, so changing either clears it.
watch([() => activeType.value?.id, () => sortedDates.value.join()], () => {
  form.late_filing_ack = unchanged.value && editing.emergency_declared
  form.clearErrors('late_filing_ack', 'dates')
  scheduleCheck()
})
watch(() => form.late_filing_ack, scheduleCheck)

// ── What is still missing ─────────────────────────────────────────────────────

const reasonLength = computed(() => (form.reason || '').trim().length)
const reasonOk = computed(() => reasonLength.value >= 10)

// Which boxes apply, mirroring LeaveReasonOptions on the server. Null means the reason is typed.
const urgentReason = computed(() => unchanged.value
  ? editing.urgent_reason
  : !!(form.late_filing_ack || (activeCode.value === 'WL' && filing.value?.emergency_required)))
const reasonChoices = computed(() => {
  if (urgentReason.value) return props.reasonOptions.urgent
  return activeCode.value === 'WL' ? props.reasonOptions.planned : null
})
const needsDatesForReason = computed(() => activeCode.value === 'WL' && !selectedDates.value.length)
const tickedReasons = computed(() => form.reason_codes.filter((c) => c in (reasonChoices.value ?? {})))
const illnessRequired = computed(() => urgentReason.value && activeCode.value === 'SL')

const missing = computed(() => {
  const out = []
  if (!activeType.value) out.push('Choose the type of leave.')
  if (!selectedDates.value.length) out.push('Add at least one leave date.')
  if (filing.value?.blocked) out.push('Fix the leave dates: ' + filing.value.title.toLowerCase() + '.')
  if (reasonChoices.value) {
    if (!tickedReasons.value.length) out.push('Tick the reason that applies to you.')
  } else if (!reasonOk.value) {
    out.push('Write a reason of at least 10 characters.')
  }
  if (illnessRequired.value && !(['in_hospital', 'out_patient'].includes(form.leave_details) && form.leave_details_specify.trim())) {
    out.push('Choose in hospital or out patient, and specify the illness.')
  }
  if (filing.value?.needs_ack && !form.late_filing_ack) out.push('Tick "This is an emergency" under the leave dates.')
  return out
})

// ── Submit ────────────────────────────────────────────────────────────────────

function submit() {
  // Copy into form as a plain array right before posting so Inertia's
  // objectToFormData receives a normal array, not a reactive proxy.
  form.dates = [...selectedDates.value]
  if (editing) {
    form.transform((data) => ({ ...data, seen_revision: editing.revision }))
      .put(route('hr.leave.update', editing.id), { preserveScroll: true })
    return
  }
  form.post(route('hr.leave.store'))
}
</script>
