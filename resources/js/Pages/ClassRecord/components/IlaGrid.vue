<script setup>
import { escapeHtml } from '@/Utils/escapeHtml'
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, reactive, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'
import WatSignModal from '@/Pages/ClassRecord/Wat/components/WatSignModal.vue'
import { PlusIcon, XMarkIcon, BoltIcon, AcademicCapIcon, ArrowUturnLeftIcon, PencilIcon, PrinterIcon, PaperAirplaneIcon, CheckIcon, LockClosedIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

const props = defineProps({
  classRecordId: { type: Number, required: true },
  quarterNumber: { type: Number, required: true },
  quarterData:   { type: Object, default: null },
  isLocked:      { type: Boolean, default: false },
  leafCategories: { type: Array, default: () => [] },
})

const emit = defineEmits(['reload'])

// ── Status vocabulary ────────────────────────────────────────────────────────

const STATUSES = {
  compliant:     { code: 'C',  label: 'Compliant',     cls: 'bg-emerald-100 text-emerald-700' },
  non_compliant: { code: 'NC', label: 'Non-Compliant', cls: 'bg-red-100 text-red-700' },
}
// A scheduled ILA date is assumed complied-with unless marked otherwise
// (mirrors Attendance assuming Present unless marked Absent) — newly created
// dates arrive from the backend already seeded 'compliant' for every active
// student (see ClassRecordIlaDate::seedDefaultCompliance()), so there's no
// third "cleared/blank" state to cycle back to once a cell has an explicit
// mark: Compliant ⇄ Non-Compliant. A still-null cell only occurs on a date
// created before this default shipped — the first click on one of those
// starts at Compliant, same as any other cell.
const STATUS_CYCLE = ['compliant', 'non_compliant']

// ── State ────────────────────────────────────────────────────────────────────

const dates          = ref([])
const records        = ref({})   // key `${studentId}_${dateId}` → status | null
const pendingChanges = reactive(new Set())
const loading        = ref(false)
const saving         = ref(false)
const showAddDate    = ref(false)
const newDateInput   = ref('')
const addingDate     = ref(false)

// ── ILA Monitoring Report (SWR-2026-0073): the teacher signs and submits it; the signers act from the Approvals Inbox ──
const workflow    = ref(null)
const showSign    = ref(false)
const signing     = ref(false)
const signError   = ref('')

// Read-only when the quarter is locked, or while the submitted report is with the signers.
const readOnly = computed(() => props.isLocked || !!workflow.value?.locked)

const STATUS_TONE = {
  draft: 'bg-slate-100 text-slate-600',
  awaiting_coordinator: 'bg-amber-100 text-amber-700',
  awaiting_acidaa: 'bg-amber-100 text-amber-700',
  awaiting_cid: 'bg-amber-100 text-amber-700',
  approved: 'bg-emerald-100 text-emerald-700',
}

const showWorkflow = computed(() => !!workflow.value && (workflow.value.can_submit || workflow.value.locked || !!workflow.value.returned))

const formatSigned = (iso) => iso
  ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  : ''

async function submitReport({ pin }) {
  signing.value = true
  signError.value = ''
  try {
    const { data } = await axios.post(
      route('class-records.ila.report.submit', { classRecord: props.classRecordId, q: props.quarterNumber }),
      { pin }
    )
    workflow.value = data.workflow
    showSign.value = false
    emit('reload')
    Swal.fire({ icon: 'success', title: 'Report submitted', text: data.message, timer: 2600, showConfirmButton: false })
  } catch (err) {
    signError.value = err.response?.data?.errors?.pin?.[0] ?? err.response?.data?.message ?? 'Could not submit the report.'
  } finally {
    signing.value = false
  }
}

const students = computed(() =>
  (props.quarterData?.students ?? []).filter(s => s.is_active !== false)
)

const hasPendingChanges = computed(() => pendingChanges.size > 0)

function cellStatus(studentId, dateId) {
  return records.value[`${studentId}_${dateId}`] ?? null
}

function openPrintPdf() {
  window.open(
    route('class-records.ila.pdf', { classRecord: props.classRecordId, q: props.quarterNumber }),
    '_blank'
  )
}

async function load() {
  loading.value = true
  try {
    const { data } = await axios.get(
      route('class-records.ila.index', { classRecord: props.classRecordId, q: props.quarterNumber })
    )
    dates.value   = data.dates ?? []
    workflow.value = data.workflow ?? null
    records.value = data.records ?? {}
    pendingChanges.clear()
  } catch {
    // silent — empty state shown
  } finally {
    loading.value = false
  }
}

onMounted(load)
watch(() => props.quarterNumber, load)

// ── Status toggle ────────────────────────────────────────────────────────────

function cycleStatus(studentId, dateId) {
  if (readOnly.value) return
  const key     = `${studentId}_${dateId}`
  const current = cellStatus(studentId, dateId)
  const idx     = STATUS_CYCLE.indexOf(current)
  // idx === -1 covers a still-null cell (pre-default date) — its first
  // click lands on Compliant, same as clicking any other cell.
  const next    = idx === -1 ? STATUS_CYCLE[0] : STATUS_CYCLE[(idx + 1) % STATUS_CYCLE.length]

  records.value[key] = next
  pendingChanges.add(key)
}

// ── Persistence ──────────────────────────────────────────────────────────────

async function saveIla() {
  if (!pendingChanges.size) return
  saving.value = true

  const payload = [...pendingChanges].map(key => {
    const parts = key.split('_')
    return {
      student_id: Number(parts[0]),
      date_id:    Number(parts[1]),
      status:     records.value[key] ?? null,
    }
  })

  try {
    await axios.post(
      route('class-records.ila.upsert', { classRecord: props.classRecordId, q: props.quarterNumber }),
      { records: payload }
    )
    pendingChanges.clear()
    await Swal.fire({ icon: 'success', title: 'ILA saved!', timer: 1000, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Failed to save ILA.' })
  } finally {
    saving.value = false
  }
}

async function addDate() {
  if (!newDateInput.value) return
  addingDate.value = true
  try {
    const { data } = await axios.post(
      route('class-records.ila.store-date', { classRecord: props.classRecordId, q: props.quarterNumber }),
      { date: newDateInput.value }
    )
    // firstOrCreate: the date may already exist (returned as-is) — never
    // duplicate its column, and take its marks from the server, not from
    // whatever this grid last had in memory.
    if (!dates.value.some(d => d.id === data.id)) dates.value.push(data)
    dates.value.sort((a, b) => a.date.localeCompare(b.date))
    for (const key of Object.keys(records.value)) {
      if (key.endsWith(`_${data.id}`)) delete records.value[key]
    }
    const fresh = await axios.get(
      route('class-records.ila.index', { classRecord: props.classRecordId, q: props.quarterNumber })
    )
    for (const [key, status] of Object.entries(fresh.data.records ?? {})) {
      if (key.endsWith(`_${data.id}`)) records.value[key] = status
    }
    newDateInput.value = ''
    showAddDate.value  = false
  } catch (err) {
    showError(err, { fallback: 'Failed to add date.' })
  } finally {
    addingDate.value = false
  }
}

async function removeDate(dateObj) {
  const label = formatDate(dateObj.date)
  const confirmed = await confirmDelete(`Remove ${label}? All ILA records for this date will be permanently deleted.`)
  if (!confirmed) return

  try {
    await axios.delete(
      route('class-records.ila.destroy-date', {
        classRecord: props.classRecordId,
        q:           props.quarterNumber,
        ilaDate:     dateObj.id,
      })
    )
    dates.value = dates.value.filter(d => d.id !== dateObj.id)
    for (const key of Object.keys(records.value)) {
      if (key.endsWith(`_${dateObj.id}`)) delete records.value[key]
    }
    for (const key of [...pendingChanges]) {
      if (key.endsWith(`_${dateObj.id}`)) pendingChanges.delete(key)
    }
  } catch (err) {
    showError(err, { fallback: 'Failed to remove date.' })
  }
}

async function editTitle(dateObj) {
  const { value: title } = await Swal.fire({
    title: `Activity name — ${formatDate(dateObj.date)}`,
    input: 'text',
    inputValue: dateObj.title ?? '',
    inputPlaceholder: 'e.g. Reading Comprehension Worksheet',
    showCancelButton: true,
    confirmButtonText: 'Save',
  })
  if (title === undefined) return

  try {
    const { data } = await axios.patch(
      route('class-records.ila.update-title', { classRecord: props.classRecordId, q: props.quarterNumber, ilaDate: dateObj.id }),
      { title: title.trim() || null }
    )
    dateObj.title = data.title
  } catch (err) {
    showError(err, { fallback: 'Failed to save the activity name.' })
  }
}

function formatDate(d) {
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
}

// ── Grading ──────────────────────────────────────────────────────────────────
// Deciding to grade an ILA date is the same decision as plotting any other
// WAT assessment — it must be locked in no later than 12:00 NN of the Wednesday
// before its week. The server enforces the deadline and the daily/weekly
// caps; this just surfaces whatever message it returns.

async function gradeDate(dateObj) {
  if (!props.leafCategories.length) {
    Swal.fire('No grading category available', "This quarter's grading option has no category configured yet — ask an admin to add one before grading ILA sessions.", 'warning')
    return
  }

  const categoryOptions = props.leafCategories
    .map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('')

  const { value: formValues } = await Swal.fire({
    title: `Grade ILA — ${formatDate(dateObj.date)}`,
    html: `
      <div class="text-left text-sm space-y-1">
        <label class="block text-xs font-semibold text-slate-500 mt-1">Grading Category</label>
        <select id="ila-grade-category" class="swal2-select" style="width:100%;margin:0">${categoryOptions}</select>
        <label class="block text-xs font-semibold text-slate-500 mt-2">Title</label>
        <input id="ila-grade-title" class="swal2-input" style="width:100%;margin:0" value="${escapeHtml(dateObj.title || `Independent Learning Activity — ${formatDate(dateObj.date)}`)}" />
        <label class="block text-xs font-semibold text-slate-500 mt-2">Max Score</label>
        <input id="ila-grade-max" type="number" min="1" step="0.01" class="swal2-input" style="width:100%;margin:0" value="100" />
      </div>
    `,
    focusConfirm: false,
    showCancelButton: true,
    confirmButtonText: 'Grade this ILA',
    preConfirm: () => {
      const grading_category_id = document.getElementById('ila-grade-category').value
      const title     = document.getElementById('ila-grade-title').value.trim()
      const max_score  = document.getElementById('ila-grade-max').value
      if (!grading_category_id || !title || !max_score || Number(max_score) <= 0) {
        Swal.showValidationMessage('All fields are required.')
        return false
      }
      return { grading_category_id: Number(grading_category_id), title, max_score: Number(max_score) }
    },
  })
  if (!formValues) return

  try {
    await axios.post(
      route('class-records.ila.grade-date', { classRecord: props.classRecordId, q: props.quarterNumber, ilaDate: dateObj.id }),
      formValues
    )
    dateObj.is_graded = true
    emit('reload')
    await Swal.fire({
      icon: 'success', title: 'ILA graded!',
      text: 'Scores were seeded from the compliance marks already recorded — adjust individual scores in the Weekly Assessment Tracker if needed.',
      timer: 2600, showConfirmButton: false,
    })
  } catch (err) {
    Swal.fire('Cannot grade this ILA date', err.response?.data?.message ?? 'Failed to grade this ILA date.', 'error')
  }
}

async function ungradeDate(dateObj) {
  const confirmed = await confirmDelete(`Revert ${formatDate(dateObj.date)} to non-graded? Any scores entered for it will be removed.`)
  if (!confirmed) return

  try {
    await axios.delete(
      route('class-records.ila.ungrade-date', { classRecord: props.classRecordId, q: props.quarterNumber, ilaDate: dateObj.id })
    )
    dateObj.is_graded = false
    emit('reload')
  } catch (err) {
    Swal.fire('Cannot un-grade this ILA date', err.response?.data?.message ?? 'Failed to un-grade this ILA date.', 'error')
  }
}

// ── Totals ───────────────────────────────────────────────────────────────────

function studentTotals(studentId) {
  let compliant = 0, nonCompliant = 0
  for (const d of dates.value) {
    const status = cellStatus(studentId, d.id)
    if (status === 'compliant') compliant++
    if (status === 'non_compliant') nonCompliant++
  }
  return { compliant, nonCompliant, total: dates.value.length }
}
</script>

<template>
  <!-- Loading -->
  <SkeletonRows v-if="loading" :rows="8" height="h-9" label="Loading ILA records" />

  <template v-else>
    <!-- ILA Monitoring Report: status, signing chain, and the teacher's submit -->
    <div v-if="showWorkflow" class="mb-4 rounded-xl border border-slate-100 bg-white p-4">
      <div class="flex flex-wrap items-center gap-3">
        <span :class="['rounded-full px-3 py-1 text-xs font-semibold', STATUS_TONE[workflow.status] ?? STATUS_TONE.draft]">{{ workflow.status_label }}</span>
        <p v-if="workflow.locked" class="inline-flex items-center gap-1.5 text-xs text-slate-500">
          <LockClosedIcon class="h-3.5 w-3.5" />
          {{ workflow.status === 'approved' ? 'The signed report is final.' : 'The ILA is locked while the signers review it. A signer can return it to you.' }}
        </p>
        <div v-if="workflow.can_submit" class="flex flex-wrap items-center gap-2 sm:ml-auto">
          <span v-if="hasPendingChanges" class="text-xs text-amber-700">Save your ILA changes before submitting.</span>
          <AppButton size="sm" :disabled="hasPendingChanges || !dates.length" @click="showSign = true">
            <PaperAirplaneIcon class="h-3.5 w-3.5" /> Sign &amp; submit report
          </AppButton>
        </div>
      </div>

      <div v-if="workflow.returned" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
        <span class="font-semibold">Returned<span v-if="workflow.returned.by"> by {{ workflow.returned.by }}</span>:</span>
        {{ workflow.returned.reason }}
      </div>

      <ol v-if="workflow.steps.length" class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
        <li v-for="step in workflow.steps" :key="step.key"
          class="rounded-lg border px-3 py-2 text-xs"
          :class="step.state === 'done' ? 'border-emerald-200 bg-emerald-50/50' : step.state === 'current' ? 'border-amber-200 bg-amber-50/50' : 'border-slate-100 bg-slate-50/50'">
          <p class="flex items-center gap-1 text-[11px] font-semibold uppercase tracking-wide text-slate-500">
            <CheckIcon v-if="step.state === 'done'" class="h-3 w-3 text-emerald-600" />
            {{ step.caption }}
          </p>
          <p class="mt-0.5 truncate font-medium text-slate-700">{{ step.name || '—' }}</p>
          <p class="text-slate-500">{{ step.role }}<span v-if="step.signed_at"> · {{ formatSigned(step.signed_at) }}</span></p>
        </li>
      </ol>
    </div>

    <WatSignModal
      v-if="workflow"
      :show="showSign"
      title="Sign the ILA Monitoring Report"
      subtitle="Your e-signature will be affixed"
      :summary="[{ label: 'Quarter', value: `Q${quarterNumber}` }, { label: 'ILA dates', value: String(dates.length) }, { label: 'Students', value: String(students.length) }]"
      consequence="The report is frozen as shown and sent to the Homeroom Coordinator, then the ACIDAA, then the CID Chief. The ILA is locked until a signer returns it."
      :has-pin="workflow.has_pin"
      :signature-uri="workflow.signature_uri"
      :loading="signing"
      :server-error="signError"
      confirm-label="Sign & submit"
      @confirm="submitReport"
      @cancel="showSign = false"
    />

    <!-- Toolbar -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
      <p class="text-xs text-slate-500">
        Dates marked <BoltIcon class="h-3 w-3 inline text-indigo-400" /> are auto-created from the class schedule's ILP period and default to <span class="font-semibold">C</span>ompliant for every student ·
        click a cell to toggle <span class="font-semibold">C</span>ompliant ⇄ <span class="font-semibold">N</span>on-<span class="font-semibold">C</span>ompliant ·
        hover a date and click <AcademicCapIcon class="h-3 w-3 inline text-indigo-400" /> to grade it (must be decided by 12:00 NN the Wednesday before its week)
      </p>
      <div class="flex items-center gap-2 shrink-0">
        <AppButton v-if="dates.length" variant="secondary" size="sm" @click="openPrintPdf">
          <PrinterIcon class="h-3.5 w-3.5" /> Print PDF
        </AppButton>

        <template v-if="!readOnly">
          <div v-if="showAddDate" class="flex items-center gap-2">
            <input v-model="newDateInput" type="date"
              class="rounded-lg border border-slate-200 px-2 py-1 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <AppButton size="sm" :disabled="!newDateInput || addingDate" @click="addDate">
              {{ addingDate ? 'Adding…' : 'Add' }}
            </AppButton>
            <AppIconButton label="Cancel add date" variant="secondary" size="sm"
              @click="showAddDate = false; newDateInput = ''">
              <XMarkIcon class="h-3.5 w-3.5" />
            </AppIconButton>
          </div>
          <AppButton v-else variant="secondary" size="sm" @click="showAddDate = true">
            <PlusIcon class="h-3.5 w-3.5" /> Add Date
          </AppButton>

          <AppButton size="sm" :disabled="!hasPendingChanges || saving" @click="saveIla">
            {{ saving ? 'Saving…' : (hasPendingChanges ? `Save (${pendingChanges.size} change${pendingChanges.size > 1 ? 's' : ''})` : 'Save ILA') }}
          </AppButton>
        </template>
      </div>
    </div>

    <!-- Empty state -->
    <div v-if="!dates.length" class="flex flex-col items-center justify-center py-14 text-slate-400 text-sm gap-2">
      <p>No ILA dates yet.</p>
      <p class="text-xs">Dates auto-appear here once this subject's ILP period is scheduled — or click "Add Date" to log one manually.</p>
    </div>

    <!-- Grid -->
    <div v-else class="overflow-x-auto rounded-xl border border-slate-100">
      <table class="min-w-full text-xs border-collapse">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="sticky left-0 z-10 bg-slate-50 px-3 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide w-8 border-r border-slate-100">#</th>
            <th class="sticky left-8 z-10 bg-slate-50 px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide min-w-[160px] border-r border-slate-200">Student</th>
            <th v-for="d in dates" :key="d.id"
              class="px-2 py-2.5 text-center text-xs font-semibold text-slate-500 border-r border-slate-200 group w-16">
              <div class="flex items-center justify-center gap-1">
                <BoltIcon v-if="d.is_auto_generated" class="h-3 w-3 text-indigo-400 shrink-0" />
                <span :title="d.title || ''">{{ formatDate(d.date) }}</span>
                <span v-if="d.is_graded" class="text-[11px] font-bold text-indigo-600 bg-indigo-50 rounded px-1 shrink-0" title="Scored in the Weekly Assessment Tracker">Graded</span>
                <button v-if="!readOnly && !d.is_graded" @click="editTitle(d)"
                  class="p-0.5 rounded hover:bg-indigo-50 shrink-0 transition-all"
                  :class="d.title ? 'text-indigo-500' : 'text-slate-300 hover:text-indigo-500'"
                  :title="d.title ? `Activity: ${d.title} (click to edit)` : 'Set an activity name (shows on the WAT print)'">
                  <PencilIcon class="h-3 w-3" />
                </button>
                <button v-if="!readOnly && !d.is_graded" @click="gradeDate(d)"
                  class="p-0.5 rounded hover:bg-indigo-50 text-slate-300 hover:text-indigo-500 transition-all"
                  title="Grade this ILA (locks in like any WAT assessment — no later than 12:00 NN the Wednesday before its week)">
                  <AcademicCapIcon class="h-3 w-3" />
                </button>
                <button v-if="!readOnly && d.is_graded" @click="ungradeDate(d)"
                  class="opacity-0 group-hover:opacity-100 p-0.5 rounded hover:bg-amber-50 text-slate-300 hover:text-amber-500 transition-all"
                  title="Revert to non-graded (only before the plotting deadline)">
                  <ArrowUturnLeftIcon class="h-3 w-3" />
                </button>
                <button v-if="!readOnly && !d.is_graded" @click="removeDate(d)"
                  class="p-0.5 rounded hover:bg-red-50 text-slate-300 hover:text-red-400 transition-all"
                  title="Remove this date">
                  <XMarkIcon class="h-3 w-3" />
                </button>
              </div>
            </th>
            <th class="px-3 py-2.5 text-center text-xs font-semibold text-emerald-500 uppercase tracking-wide w-14 border-r border-slate-100">Compliant</th>
            <th class="px-3 py-2.5 text-center text-xs font-semibold text-red-400 uppercase tracking-wide w-14">Non-Compliant</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="(student, idx) in students" :key="student.id"
            :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50/40'">
            <td class="sticky left-0 z-10 px-3 py-2 text-slate-400 text-center border-r border-slate-100"
              :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50'">
              {{ idx + 1 }}
            </td>
            <td class="sticky left-8 z-10 px-4 py-2 font-medium text-slate-700 border-r border-slate-200 whitespace-nowrap"
              :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50'">
              {{ student.family_name }}, {{ student.given_name }}
              <span v-if="student.middle_initial"> {{ student.middle_initial }}.</span>
            </td>
            <td v-for="d in dates" :key="d.id" class="px-1 py-1.5 text-center border-r border-slate-100">
              <button
                @click="cycleStatus(student.id, d.id)"
                :class="[
                  'min-w-[30px] h-6 px-1 rounded-md text-[11px] font-bold transition-colors',
                  cellStatus(student.id, d.id) ? STATUSES[cellStatus(student.id, d.id)].cls : 'bg-slate-100 text-slate-300',
                  pendingChanges.has(`${student.id}_${d.id}`) ? 'ring-1 ring-offset-1 ring-indigo-400' : '',
                  readOnly ? 'cursor-default' : 'cursor-pointer',
                ]"
                :disabled="readOnly"
                :title="readOnly ? '' : (cellStatus(student.id, d.id) ? STATUSES[cellStatus(student.id, d.id)].label : 'Not yet marked — click to mark')">
                {{ cellStatus(student.id, d.id) ? STATUSES[cellStatus(student.id, d.id)].code : '—' }}
              </button>
            </td>
            <td class="px-3 py-2 text-center border-r border-slate-100 font-mono"
              :class="studentTotals(student.id).compliant > 0 ? 'text-emerald-600 font-semibold' : 'text-slate-300'">
              {{ studentTotals(student.id).compliant || '—' }}
            </td>
            <td class="px-3 py-2 text-center font-mono"
              :class="studentTotals(student.id).nonCompliant > 0 ? 'text-red-600 font-semibold' : 'text-slate-300'">
              {{ studentTotals(student.id).nonCompliant || '—' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Legend -->
    <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1.5 text-xs text-slate-500">
      <span v-for="(s, k) in STATUSES" :key="k" class="inline-flex items-center gap-1.5">
        <span :class="['inline-flex items-center justify-center min-w-[26px] h-5 px-1 rounded-md text-[11px] font-bold', s.cls]">
          {{ s.code }}
        </span>
        {{ s.label }}
      </span>
      <span class="inline-flex items-center gap-1.5">
        <span class="inline-flex items-center justify-center min-w-[26px] h-5 px-1 rounded-md text-[11px] font-bold bg-slate-100 text-slate-300">—</span>
        Not yet marked
      </span>
    </div>
  </template>
</template>
