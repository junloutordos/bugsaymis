<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTabs from '@/Components/AppTabs.vue'
import { confirmDelete, confirmAction } from '@/Composables/useConfirm.js'
import { ChatBubbleLeftEllipsisIcon, PlusIcon, PrinterIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

// One grid for both entry screens: Daily Attendance (dates can also be derived
// from subject teachers, cells carry IU / excused / cut-class markers, totals
// follow the RAP formula) and Flag Ceremony / Retreat (dates are added by hand,
// plain P/A/T).
const props = defineProps({
  mode:      { type: String, required: true }, // 'daily' | 'flag'
  sectionId: { type: [Number, String], required: true },
  eventType: { type: String, default: null },
})

const emit = defineEmits(['loaded'])

const isDaily = computed(() => props.mode === 'daily')

const ROUTES = {
  daily: {
    grid: 'homeroom-attendance.daily.grid',
    addDate: 'homeroom-attendance.daily.dates.store',
    removeDate: 'homeroom-attendance.daily.dates.destroy',
    records: 'homeroom-attendance.daily.records.store',
    print: 'homeroom-attendance.daily.print',
  },
  flag: {
    grid: 'homeroom-attendance.flag.grid',
    addDate: 'homeroom-attendance.flag.dates.store',
    removeDate: 'homeroom-attendance.flag.dates.destroy',
    records: 'homeroom-attendance.flag.records.store',
    print: 'homeroom-attendance.flag.print-quarter',
  },
}
const R = computed(() => ROUTES[props.mode])

// Cutting is never selectable here — it is derived from the subject teachers'
// own Class Record attendance (CC badge below is read-only).
const STATUSES = [
  { value: 'present', code: 'P', label: 'Present', cls: 'bg-emerald-100 text-emerald-700' },
  { value: 'absent',  code: 'A', label: 'Absent',  cls: 'bg-red-100 text-red-700' },
  { value: 'tardy',   code: 'T', label: 'Tardy',   cls: 'bg-amber-100 text-amber-700' },
]
const STATUS_BY_VALUE = Object.fromEntries(STATUSES.map(s => [s.value, s]))
const EXCUSED_LABELS = { excused: 'Excused', unexcused: 'Unexcused' }

// ── State ────────────────────────────────────────────────────────────────────

const loading = ref(true)
const saving = ref(false)
const data = ref(null)
const quarter = ref(null)             // string key used by AppTabs
const cells = ref({})                 // studentId → date → cell
const pending = reactive(new Set())   // `${studentId}|${date}`
const confirmedDates = reactive(new Set()) // unconfirmed (subject-derived) columns the adviser is confirming
const showAddDate = ref(false)
const newDate = ref('')
const addingDate = ref(false)
const remarkCell = ref(null)
const remarkDraft = ref('')

const columns = computed(() => data.value?.columns ?? [])
const students = computed(() => data.value?.students ?? [])
const tabs = computed(() => (data.value?.tabs ?? []).map(t => ({ key: String(t.quarter), label: t.label })))
const activeTab = computed(() => (data.value?.tabs ?? []).find(t => String(t.quarter) === quarter.value) ?? null)
const hasPending = computed(() => pending.size > 0 || confirmedDates.size > 0)
const pendingCount = computed(() => pending.size + [...confirmedDates].filter(d => ![...pending].some(k => k.endsWith(`|${d}`))).length)

function buildCells(payload) {
  const out = {}
  for (const s of payload.students) {
    out[s.student_id] = {}
    for (const [date, c] of Object.entries(s.cells)) out[s.student_id][date] = { ...c }
  }
  return out
}

async function load(requestedQuarter = null) {
  loading.value = true
  try {
    const params = { section: props.sectionId }
    if (props.eventType) params.event_type = props.eventType
    if (requestedQuarter !== null && requestedQuarter !== undefined) params.quarter = requestedQuarter
    const { data: payload } = await axios.get(route(R.value.grid), { params })
    data.value = payload
    quarter.value = String(payload.quarter)
    cells.value = buildCells(payload)
    emit('loaded', payload)
    pending.clear()
    confirmedDates.clear()
  } catch (err) {
    showError(err, { fallback: 'Failed to load attendance.' })
  } finally {
    loading.value = false
  }
}

onMounted(() => load())
watch(() => [props.sectionId, props.eventType], () => load())

async function switchQuarter(next) {
  if (next === quarter.value) return
  if (hasPending.value) {
    const ok = await confirmAction({
      title: 'Discard unsaved changes?',
      text: 'You have unsaved attendance changes on this quarter.',
      confirmText: 'Discard',
      icon: 'warning',
    })
    if (!ok) return
  }
  await load(next)
}

// ── Cell helpers ─────────────────────────────────────────────────────────────

const cell = (studentId, date) => cells.value[studentId]?.[date] ?? { status: 'present', iu: false, excused: 'n_a', remarks: null, cc: null }
const isResolved = (studentId, date) => cell(studentId, date).excused && cell(studentId, date).excused !== 'n_a'
const isException = (studentId, date) => cell(studentId, date).status !== 'present'
const colFor = date => columns.value.find(c => c.date === date)
// Time-bounded suspensions keep the day open; this says which hours were suspended.
const windowText = ws => (ws ?? []).map(w => `Suspended ${w.start.slice(0, 5)}–${w.end.slice(0, 5)} (${w.title})`).join('; ')
const isUnconfirmed = col => !col.saved && !confirmedDates.has(col.date)
const counted = col => col.saved || confirmedDates.has(col.date)

function touch(studentId, date) {
  pending.add(`${studentId}|${date}`)
  const col = colFor(date)
  if (col && !col.saved) confirmedDates.add(date)
}

function cycle(studentId, date) {
  if (isResolved(studentId, date)) return
  const current = cell(studentId, date)
  const idx = STATUSES.findIndex(s => s.value === current.status)
  const next = STATUSES[(idx + 1) % STATUSES.length].value
  cells.value[studentId][date] = { ...current, status: next, remarks: next === 'present' ? null : current.remarks }
  touch(studentId, date)
}

function toggleIu(studentId, date) {
  const current = cell(studentId, date)
  cells.value[studentId][date] = { ...current, iu: !current.iu }
  touch(studentId, date)
}

function confirmColumn(date) {
  confirmedDates.add(date)
}

function openRemarks(student, col) {
  if (!isException(student.student_id, col.date)) return
  remarkCell.value = { student, col }
  remarkDraft.value = cell(student.student_id, col.date).remarks ?? ''
}
function applyRemark() {
  const { student, col } = remarkCell.value
  const current = cell(student.student_id, col.date)
  cells.value[student.student_id][col.date] = { ...current, remarks: remarkDraft.value.trim() || null }
  touch(student.student_id, col.date)
  remarkCell.value = null
}

// ── Totals ───────────────────────────────────────────────────────────────────

const countedColumns = computed(() => columns.value.filter(counted))

function totalsFor(student) {
  const t = { present: 0, absent: 0, tardy: 0, absentExc: 0, absentUnexc: 0, iu: 0 }
  for (const col of countedColumns.value) {
    const c = cell(student.student_id, col.date)
    t[c.status]++
    if (c.status === 'absent') c.excused === 'excused' ? t.absentExc++ : t.absentUnexc++
    if (c.iu) t.iu++
  }
  if (isDaily.value) {
    const d = data.value.deductions
    const points = t.tardy * d.tardy + student.cutting * d.cutting + t.absentUnexc * d.absence
    t.cutting = student.cutting
    t.daysPresent = Math.max(0, Math.round((countedColumns.value.length - points) * 100) / 100)
  }
  return t
}
const totalsByStudent = computed(() => Object.fromEntries(students.value.map(s => [s.student_id, totalsFor(s)])))

const fmtNum = n => (Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/0+$/, '').replace(/\.$/, ''))
const presentCountForDate = date => students.value.filter(s => cell(s.student_id, date).status === 'present').length

// ── Subject-teacher compliance strip (daily only) ───────────────────────────

const compliance = computed(() => data.value?.compliance ?? null)
const complianceFor = date => compliance.value?.byDate?.[date] ?? null
function complianceTone(c) {
  if (!c) return 'text-slate-300'
  if (c.missing.length) return 'text-red-600'
  if (c.pending) return 'text-slate-500'
  return 'text-emerald-600'
}
function complianceTitle(c) {
  if (!c) return 'No class scheduled for this section on this day'
  const lines = [`${c.logged}/${c.expected} subject teachers logged attendance`]
  if (c.missing.length) lines.push('Not logged: ' + c.missing.map(m => `${m.subject} — ${m.teacher}`).join('; '))
  if (c.pending) lines.push(`${c.pending} still due today`)
  return lines.join('\n')
}
const noneLogged = computed(() => compliance.value?.noneLoggedDays ?? [])

const dayPanelDate = ref(null)
const dayPanel = computed(() => (dayPanelDate.value ? complianceFor(dayPanelDate.value) : null))
const STATE_ORDER = ['missing', 'pending', 'logged', 'waived']
const STATE_LABEL = { missing: 'Not logged', pending: 'Due today', logged: 'Logged', waived: 'Excused' }
const STATE_TONE = {
  missing: 'bg-red-50 text-red-700',
  pending: 'bg-slate-100 text-slate-600',
  logged: 'bg-emerald-50 text-emerald-700',
  waived: 'bg-amber-50 text-amber-700',
}
const dayGroups = computed(() => STATE_ORDER
  .map(state => ({ state, rows: (dayPanel.value?.subjects ?? []).filter(r => r.state === state) }))
  .filter(g => g.rows.length))
const monitorHref = teacherId => route('homeroom-attendance.monitor', {
  section: props.sectionId, quarter: quarter.value, ...(teacherId ? { teacher: teacherId } : {}),
})

// ── RAP cross-check (daily only) ─────────────────────────────────────────────

const rapChecks = computed(() => data.value?.rapChecks ?? [])
const staleChecks = computed(() => rapChecks.value.filter(c => c.stale))
// Sticky name cells must be fully opaque — a translucent row tint lets the
// date cells show through while swiping sideways.
const stickyBg = (student, idx) => (rapMismatchFor(student.student_id).length
  ? 'bg-amber-50'
  : (idx % 2 === 0 ? 'bg-white' : 'bg-slate-50')) + ' group-hover:bg-indigo-50'
const rapMismatchFor = studentId => {
  const out = []
  for (const c of staleChecks.value) {
    const fields = c.mismatches[studentId]
    if (fields) out.push(`${c.label}: ${fields.join(', ')}`)
  }
  return out
}

// ── Persistence ──────────────────────────────────────────────────────────────

async function save() {
  if (!hasPending.value) return
  const records = []
  const dates = new Set([...confirmedDates, ...[...pending].map(k => k.split('|')[1])])
  for (const date of dates) {
    const col = colFor(date)
    if (!col) continue
    for (const s of students.value) {
      // Existing day: only the cells the adviser touched. Unconfirmed
      // (subject-derived) day: the whole column, so every student gets a row.
      if (col.saved && !pending.has(`${s.student_id}|${date}`)) continue
      const c = cell(s.student_id, date)
      const row = { date, student_id: s.student_id, status: c.status, remarks: c.status === 'present' ? null : (c.remarks ?? null) }
      if (isDaily.value) row.incomplete_uniform = !!c.iu
      records.push(row)
    }
  }
  if (!records.length) return

  saving.value = true
  try {
    const body = { section_id: Number(props.sectionId), records }
    if (props.eventType) body.event_type = props.eventType
    await axios.post(route(R.value.records), body)
    await load(quarter.value)
    await Swal.fire({ icon: 'success', title: 'Attendance saved!', timer: 1000, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Failed to save attendance.' })
  } finally {
    saving.value = false
  }
}

async function addDate() {
  if (!newDate.value) return
  addingDate.value = true
  try {
    const body = { section_id: Number(props.sectionId), date: newDate.value }
    if (props.eventType) body.event_type = props.eventType
    const { data: created } = await axios.post(route(R.value.addDate), body)
    newDate.value = ''
    showAddDate.value = false
    await load(created.quarter)
  } catch (err) {
    showError(err, { fallback: 'Failed to add date.' })
  } finally {
    addingDate.value = false
  }
}

async function removeDate(col) {
  const ok = await confirmDelete(`Remove ${longDate(col.date)}? Every student's attendance for this date will be permanently deleted.`)
  if (!ok) return
  try {
    await axios.delete(route(R.value.removeDate, col.id))
    await load(quarter.value)
  } catch (err) {
    showError(err, { fallback: 'Failed to remove date.' })
  }
}

function printQuarter() {
  const params = { section: props.sectionId, quarter: quarter.value }
  if (props.eventType) params.event_type = props.eventType
  window.open(route(R.value.print, params), '_blank', 'noopener')
}

// ── Formatting ───────────────────────────────────────────────────────────────

const shortDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
const weekday = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short' })
const longDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const rangeLabel = tab => {
  if (!tab || (!tab.start_date && !tab.end_date)) return null
  return `${tab.start_date ? shortDate(tab.start_date) : '…'} – ${tab.end_date ? shortDate(tab.end_date) : '…'}`
}
</script>

<template>
  <SkeletonRows v-if="loading && !data" :rows="8" height="h-9" label="Loading attendance" />

  <div v-else-if="data">
    <div v-if="!data.hasCalendar"
      class="mb-4 rounded-xl bg-amber-50 ring-1 ring-amber-200 px-4 py-3 text-sm text-amber-800">
      No Quarter Calendar is set for this school year yet, so every date is listed under <strong>Unassigned</strong>.
      An administrator can set the quarter dates in Class Records → WAT → Quarter Calendar.
    </div>

    <AppTabs :tabs="tabs" :model-value="quarter" @update:model-value="switchQuarter" />

    <!-- Toolbar -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 mt-1 mb-4">
      <p class="text-xs text-slate-500">
        <template v-if="activeTab && !activeTab.configured && activeTab.quarter !== 0">
          This quarter has no dates in the Quarter Calendar yet.
        </template>
        <template v-else-if="rangeLabel(activeTab)">
          {{ rangeLabel(activeTab) }} ·
        </template>
        Click a cell to cycle <span class="font-semibold">P → A → T</span>.
        <template v-if="isDaily">
          Check <span class="font-semibold text-yellow-600">IU</span> to flag Incomplete Uniform.
          Dates logged by subject teachers appear as <span class="font-semibold text-amber-600">unconfirmed</span> columns with a suggested status —
          confirm the day to count it as a school day.
        </template>
        <template v-else>
          Dates are added by hand — every student starts as Present. An Absent or Tardy mark needs a Class Admission Slip from the Registrar
          and becomes read-only once it is issued.
        </template>
      </p>
      <div class="flex items-center gap-2 shrink-0 flex-wrap">
        <div v-if="showAddDate" class="flex items-center gap-2">
          <input v-model="newDate" type="date"
            class="rounded-lg border border-slate-200 px-2 py-1 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <AppButton size="sm" :disabled="!newDate || addingDate" @click="addDate">{{ addingDate ? 'Adding…' : 'Add' }}</AppButton>
          <AppIconButton label="Cancel add date" variant="secondary" size="sm" @click="showAddDate = false; newDate = ''">
            <XMarkIcon class="h-3.5 w-3.5" />
          </AppIconButton>
        </div>
        <AppButton v-else variant="secondary" size="sm" @click="showAddDate = true">
          <PlusIcon class="h-3.5 w-3.5" /> Add Date
        </AppButton>
        <AppButton variant="secondary" size="sm" :disabled="!columns.some(c => c.saved)" @click="printQuarter">
          <PrinterIcon class="h-3.5 w-3.5" /> Print PDF
        </AppButton>
        <AppButton size="sm" :disabled="!hasPending || saving" @click="save">
          {{ saving ? 'Saving…' : (hasPending ? `Save Attendance (${pendingCount} unsaved)` : 'Save Attendance') }}
        </AppButton>
      </div>
    </div>

    <!-- School days nobody logged -->
    <div v-if="isDaily && noneLogged.length" class="mb-4 rounded-xl bg-red-50 ring-1 ring-red-200 px-4 py-2.5 text-xs text-red-800">
      <strong>{{ noneLogged.length }} school day{{ noneLogged.length === 1 ? '' : 's' }}</strong> this quarter had classes but no subject teacher logged attendance, so
      {{ noneLogged.length === 1 ? 'it has' : 'they have' }} no column here:
      {{ noneLogged.slice(0, 6).map(shortDate).join(', ') }}<template v-if="noneLogged.length > 6"> and {{ noneLogged.length - 6 }} more</template>.
      Open <em>Subject Attendance</em> below to see which classes are missing.
    </div>

    <!-- RAP cross-check -->
    <div v-if="isDaily && rapChecks.length" class="mb-4 space-y-2">
      <div v-for="check in rapChecks" :key="`${check.year}-${check.month}`"
        class="rounded-xl px-4 py-2.5 text-xs ring-1 flex flex-wrap items-center justify-between gap-2"
        :class="!check.report_id ? 'bg-slate-50 ring-slate-200 text-slate-600'
          : check.stale ? 'bg-amber-50 ring-amber-200 text-amber-800' : 'bg-emerald-50 ring-emerald-200 text-emerald-800'">
        <span v-if="!check.report_id">
          <strong>{{ check.label }}</strong> — no Record on Attendance and Punctuality generated yet
          ({{ check.school_days_grid }} school day{{ check.school_days_grid === 1 ? '' : 's' }} logged).
        </span>
        <span v-else-if="check.stale">
          <strong>{{ check.label }}</strong> — the RAP is out of date: it counts {{ check.school_days_rap }} school day{{ check.school_days_rap === 1 ? '' : 's' }},
          this grid has {{ check.school_days_grid }}<template v-if="Object.keys(check.mismatches).length">; {{ Object.keys(check.mismatches).length }} student(s) differ (highlighted below)</template>.
          Regenerate it to match.
        </span>
        <span v-else>
          <strong>{{ check.label }}</strong> — matches the RAP ({{ check.school_days_rap }} school day{{ check.school_days_rap === 1 ? '' : 's' }}, status {{ check.status }}).
        </span>
        <Link :href="route('homeroom-attendance.monthly-report.show', { section: sectionId, year: check.year, month: check.month })"
          class="font-semibold underline underline-offset-2">Open RAP</Link>
      </div>
    </div>

    <!-- Empty -->
    <div v-if="!columns.length" class="flex flex-col items-center justify-center py-14 text-slate-400 text-sm gap-1.5 rounded-xl border border-dashed border-slate-200">
      <p>No dates recorded in {{ activeTab?.label ?? 'this quarter' }} yet.</p>
      <p class="text-xs">Click "Add Date" to log a day<template v-if="isDaily"> — school days logged by subject teachers show up here automatically</template>.</p>
    </div>

    <!-- Grid -->
    <div v-else class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
      <table class="min-w-full text-xs border-collapse">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="sticky left-0 z-10 bg-slate-50 px-3 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide w-8 border-r border-slate-100">#</th>
            <th class="sticky left-8 z-10 bg-slate-50 px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide min-w-[180px] border-r border-slate-200">Student</th>
            <th v-for="col in columns" :key="col.date"
              class="px-2 py-2 text-center text-xs font-semibold border-r border-slate-200 group w-16 min-w-[64px] whitespace-nowrap"
              :class="isUnconfirmed(col) ? 'bg-amber-50 text-amber-700' : 'text-slate-500'"
              :title="isUnconfirmed(col) ? 'Logged by a subject teacher — not yet confirmed as a school day' : longDate(col.date)">
              <div class="flex items-center justify-center gap-1">
                <span>{{ shortDate(col.date) }}</span>
                <button v-if="col.saved" type="button" @click="removeDate(col)"
                  class="opacity-0 group-hover:opacity-100 p-0.5 rounded hover:bg-red-50 text-slate-300 hover:text-red-400 transition-all"
                  title="Remove this date">
                  <XMarkIcon class="h-3 w-3" />
                </button>
              </div>
              <div class="text-[11px] font-normal text-slate-400">{{ weekday(col.date) }}</div>
              <div v-if="col.windows?.length" class="text-[11px] font-semibold text-amber-600" :title="windowText(col.windows)">Part-day</div>
              <button v-if="isDaily && complianceFor(col.date)" type="button"
                class="mt-0.5 text-[11px] font-semibold underline-offset-2 hover:underline" :class="complianceTone(complianceFor(col.date))"
                :title="complianceTitle(complianceFor(col.date))" @click="dayPanelDate = col.date">
                {{ complianceFor(col.date).logged }}/{{ complianceFor(col.date).expected }} subj
              </button>
              <div v-else-if="isDaily" class="mt-0.5 text-[11px] font-semibold text-slate-300" :title="complianceTitle(null)">—</div>
              <button v-if="!col.saved && !confirmedDates.has(col.date)" type="button" @click="confirmColumn(col.date)"
                class="mt-0.5 text-[11px] font-semibold text-amber-700 underline underline-offset-2">Confirm</button>
              <div v-else-if="!col.saved" class="mt-0.5 text-[11px] font-semibold text-indigo-600">Unsaved</div>
            </th>
            <template v-if="isDaily">
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-amber-500 uppercase tracking-wide w-14 border-r border-slate-100">Tardy</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-emerald-600 uppercase tracking-wide w-14 border-r border-slate-100" title="Absences excused by an admission slip">Abs · Exc</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-red-400 uppercase tracking-wide w-14 border-r border-slate-100">Abs · Unexc</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-orange-500 uppercase tracking-wide w-14 border-r border-slate-100">Cut</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-yellow-600 uppercase tracking-wide w-14 border-r border-slate-100">IU</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 uppercase tracking-wide w-20">Days Present</th>
            </template>
            <template v-else>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-emerald-600 uppercase tracking-wide w-14 border-r border-slate-100">Present</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-red-400 uppercase tracking-wide w-14 border-r border-slate-100">Absent</th>
              <th class="px-3 py-2.5 text-center text-xs font-semibold text-amber-500 uppercase tracking-wide w-14">Tardy</th>
            </template>
          </tr>
        </thead>
        <tbody>
          <template v-for="(student, idx) in students" :key="student.student_id">
            <tr class="group hover:bg-indigo-50/70 transition-colors border-b border-slate-100"
              :class="rapMismatchFor(student.student_id).length ? 'bg-amber-50/60' : (idx % 2 === 0 ? 'bg-white' : 'bg-slate-50/40')">
              <td class="sticky left-0 z-10 px-3 py-2 text-slate-400 text-center border-r border-slate-100" :class="stickyBg(student, idx)">{{ idx + 1 }}</td>
              <td class="sticky left-8 z-10 px-4 py-2 font-medium text-slate-700 border-r border-slate-200 whitespace-nowrap shadow-[1px_0_0_0_#e2e8f0]" :class="stickyBg(student, idx)"
                :title="rapMismatchFor(student.student_id).join('\n')">
                {{ student.name }}
                <span v-if="rapMismatchFor(student.student_id).length"
                  class="ml-1 inline-flex rounded-md bg-amber-100 px-1.5 py-0.5 text-[11px] font-bold text-amber-700">≠ RAP</span>
              </td>
              <td v-for="col in columns" :key="col.date" class="px-0.5 py-1.5 text-center border-r border-slate-100"
                :class="isUnconfirmed(col) ? 'bg-amber-50/40' : ''">
                <button type="button" @click="cycle(student.student_id, col.date)"
                  :disabled="isResolved(student.student_id, col.date)"
                  :class="[
                    'min-w-[30px] h-6 px-1 rounded-md text-[11px] font-bold transition-colors',
                    STATUS_BY_VALUE[cell(student.student_id, col.date).status].cls,
                    isUnconfirmed(col) ? 'opacity-60' : '',
                    pending.has(`${student.student_id}|${col.date}`) ? 'ring-1 ring-offset-1 ring-indigo-400' : '',
                    isResolved(student.student_id, col.date) ? 'cursor-default' : 'cursor-pointer',
                  ]"
                  :title="isResolved(student.student_id, col.date)
                    ? 'Resolved by an admission slip — read-only'
                    : STATUS_BY_VALUE[cell(student.student_id, col.date).status].label">
                  {{ STATUS_BY_VALUE[cell(student.student_id, col.date).status].code }}
                </button>
                <div v-if="cell(student.student_id, col.date).excused !== 'n_a'"
                  class="mt-0.5 text-[11px] font-semibold"
                  :class="cell(student.student_id, col.date).excused === 'excused' ? 'text-emerald-600' : 'text-red-500'"
                  :title="isDaily ? null : 'Set by the Registrar through a Class Admission Slip'">
                  {{ EXCUSED_LABELS[cell(student.student_id, col.date).excused] }}
                </div>
                <div v-else-if="!isDaily && isException(student.student_id, col.date) && cell(student.student_id, col.date).explicit && !pending.has(`${student.student_id}|${col.date}`)"
                  class="mt-0.5 text-[11px] font-semibold text-amber-600"
                  title="Needs a Class Admission Slip from the Registrar. An absence or tardy covered by the same day's whole-day slip is resolved with it.">
                  Slip needed
                </div>
                <div v-if="isDaily && cell(student.student_id, col.date).cc" class="mt-0.5 flex justify-center">
                  <span class="rounded-md px-1 text-[11px] font-bold"
                    :class="cell(student.student_id, col.date).cc === 'ecc' ? 'bg-emerald-100 text-emerald-700' : 'bg-orange-100 text-orange-700'"
                    title="Marked by a subject teacher on Class Record Attendance (read-only)">
                    {{ cell(student.student_id, col.date).cc === 'ecc' ? 'ECC' : 'CC' }}
                  </span>
                </div>
                <div v-if="isDaily && cell(student.student_id, col.date).events" class="mt-0.5 flex flex-wrap justify-center gap-0.5">
                  <span v-for="(ev, i) in cell(student.student_id, col.date).events" :key="i"
                    class="rounded-md px-1 text-[10px] font-bold"
                    :class="ev.status === 'tardy' ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700'"
                    :title="ev.label + ' (read-only, not part of the whole-day count)'">
                    {{ ev.code }}
                  </span>
                </div>
                <button v-if="isException(student.student_id, col.date) && !isResolved(student.student_id, col.date)" type="button"
                  class="mx-auto mt-0.5 flex items-center justify-center gap-0.5 text-[11px] font-semibold transition-colors"
                  :class="cell(student.student_id, col.date).remarks ? 'text-indigo-600' : 'text-slate-400 hover:text-indigo-600'"
                  :title="cell(student.student_id, col.date).remarks || 'Add an optional remark'"
                  @click.stop="openRemarks(student, col)">
                  <ChatBubbleLeftEllipsisIcon class="h-2.5 w-2.5" />
                  {{ cell(student.student_id, col.date).remarks ? 'Remark' : '+ Remark' }}
                </button>
                <label v-if="isDaily" class="mt-0.5 flex items-center justify-center gap-0.5 cursor-pointer"
                  title="Incomplete Uniform — independent of Present/Absent/Tardy">
                  <input type="checkbox" :checked="cell(student.student_id, col.date).iu" @change="toggleIu(student.student_id, col.date)"
                    class="h-3 w-3 rounded-sm border-slate-300 text-yellow-600 focus:ring-yellow-500" />
                  <span class="text-[11px] font-semibold text-yellow-600">IU</span>
                </label>
              </td>

              <template v-if="isDaily">
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono" :class="totalsByStudent[student.student_id].tardy ? 'text-amber-600' : 'text-slate-300'">{{ totalsByStudent[student.student_id].tardy || '—' }}</td>
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono" :class="totalsByStudent[student.student_id].absentExc ? 'text-emerald-600 font-semibold' : 'text-slate-300'">{{ totalsByStudent[student.student_id].absentExc || '—' }}</td>
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono" :class="totalsByStudent[student.student_id].absentUnexc ? 'text-red-600 font-semibold' : 'text-slate-300'">{{ totalsByStudent[student.student_id].absentUnexc || '—' }}</td>
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono" :class="totalsByStudent[student.student_id].cutting ? 'text-orange-600 font-semibold' : 'text-slate-300'">{{ totalsByStudent[student.student_id].cutting || '—' }}</td>
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono" :class="totalsByStudent[student.student_id].iu ? 'text-yellow-600 font-semibold' : 'text-slate-300'">{{ totalsByStudent[student.student_id].iu || '—' }}</td>
                <td class="px-3 py-2 text-center font-mono font-semibold text-slate-700">{{ fmtNum(totalsByStudent[student.student_id].daysPresent) }}</td>
              </template>
              <template v-else>
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono text-emerald-600 font-semibold">{{ totalsByStudent[student.student_id].present }}</td>
                <td class="px-3 py-2 text-center border-r border-slate-100 font-mono" :class="totalsByStudent[student.student_id].absent ? 'text-red-600 font-semibold' : 'text-slate-300'">{{ totalsByStudent[student.student_id].absent || '—' }}</td>
                <td class="px-3 py-2 text-center font-mono" :class="totalsByStudent[student.student_id].tardy ? 'text-amber-600' : 'text-slate-300'">{{ totalsByStudent[student.student_id].tardy || '—' }}</td>
              </template>
            </tr>
          </template>
        </tbody>
        <tfoot class="bg-slate-50 border-t border-slate-200">
          <tr>
            <td colspan="2" class="sticky left-0 z-10 bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-500 uppercase tracking-wide border-r border-slate-200">Present</td>
            <td v-for="col in columns" :key="col.date" class="px-1 py-2 text-center text-xs font-semibold border-r border-slate-200 text-emerald-600">
              {{ presentCountForDate(col.date) }}
            </td>
            <td :colspan="isDaily ? 6 : 3" class="px-3 py-2 text-right text-[11px] text-slate-400">
              {{ countedColumns.length }} {{ isDaily ? 'school day' : 'date' }}{{ countedColumns.length === 1 ? '' : 's' }} counted
            </td>
          </tr>
        </tfoot>
      </table>
    </div>

    <p v-if="isDaily && columns.length" class="mt-3 text-xs text-slate-400">
      Excused/Unexcused is set by the Registrar through a Class Admission Slip and is read-only here.
      <span class="font-semibold text-orange-600">CC</span> / <span class="font-semibold text-emerald-600">ECC</span> mark a subject teacher's Cut Class and
      count under <em>Cut</em>. Days Present = school days − (tardy, cut and unexcused-absence deductions), the same formula as the RAP.
    </p>

    <AppModal :show="!!dayPanel" title="Subject attendance"
      :subtitle="dayPanelDate ? `${longDate(dayPanelDate)} — ${dayPanel?.logged ?? 0}/${dayPanel?.expected ?? 0} subject teachers logged` : ''"
      size="lg" @close="dayPanelDate = null">
      <div v-for="g in dayGroups" :key="g.state" class="mb-4 last:mb-0">
        <h4 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ STATE_LABEL[g.state] }} <span class="ml-1 font-normal text-slate-400">{{ g.rows.length }}</span></h4>
        <ul class="divide-y divide-slate-100 rounded-lg ring-1 ring-slate-200/70">
          <li v-for="(r, i) in g.rows" :key="i" class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
            <div class="min-w-0">
              <div class="truncate font-medium text-slate-800">{{ r.subject }}</div>
              <div class="truncate text-xs text-slate-500">{{ r.teacher }}</div>
            </div>
            <div class="flex shrink-0 items-center gap-2">
              <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="STATE_TONE[g.state]">{{ STATE_LABEL[g.state] }}</span>
              <Link v-if="g.state === 'missing'" :href="monitorHref(r.teacher_id)" class="text-xs font-medium text-indigo-600 hover:underline">Monitor</Link>
            </div>
          </li>
        </ul>
      </div>
      <div class="mt-4 flex justify-end">
        <Link :href="monitorHref()" class="text-sm font-medium text-indigo-600 hover:underline">Open in Subject Attendance Monitor →</Link>
      </div>
    </AppModal>

    <AppModal :show="!!remarkCell" title="Remark" :subtitle="remarkCell ? `${remarkCell.student.name} — ${longDate(remarkCell.col.date)}` : ''" size="md" @close="remarkCell = null">
      <textarea v-model="remarkDraft" rows="3" maxlength="255" placeholder="Optional context (e.g. reason reported by the student)"
        class="app-input" />
      <div class="mt-4 flex justify-end gap-2">
        <AppButton variant="secondary" size="sm" @click="remarkCell = null">Cancel</AppButton>
        <AppButton size="sm" @click="applyRemark">Apply</AppButton>
      </div>
    </AppModal>
  </div>
</template>
