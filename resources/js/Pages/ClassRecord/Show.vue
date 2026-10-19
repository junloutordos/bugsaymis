<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTabs from '@/Components/AppTabs.vue'
import { confirmAction } from '@/Composables/useConfirm.js'
import { useQuarterApproval } from '@/Composables/useQuarterApproval.js'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { isWithinScheduledWeek, watCountsFromCalendarDays } from '@/Utils/ClassRecord/watUtils.js'
import Swal from 'sweetalert2'
import {
  LockClosedIcon,
  LockOpenIcon,
  CheckCircleIcon,
  ArrowDownTrayIcon,
  PlusIcon,
  XMarkIcon,
  DocumentDuplicateIcon,
  Cog6ToothIcon,
  ChartBarIcon,
  ClipboardDocumentListIcon,
  HeartIcon,
  PlayCircleIcon,
  CalendarDaysIcon,
  BoltIcon,
  ClockIcon,
  ExclamationTriangleIcon,
  PrinterIcon,
} from '@heroicons/vue/24/outline'
import AppDatePicker from '@/Components/AppDatePicker.vue'
import ScoreGrid from './components/ScoreGrid.vue'
import AttendanceGrid from './components/AttendanceGrid.vue'
import IlaGrid from './components/IlaGrid.vue'
import CharacterRatingGrid from './components/CharacterRatingGrid.vue'
import SectionAssessmentCalendar from './components/SectionAssessmentCalendar.vue'
import GradingOptionDetails from './components/GradingOptionDetails.vue'
import QuarterApprovalPanel from './components/QuarterApprovalPanel.vue'
import QuarterStatusChip from './components/QuarterStatusChip.vue'
import SubmitQuarterModal from './components/SubmitQuarterModal.vue'
import UnlockRequestModal from './components/UnlockRequestModal.vue'
import ReturnReasonModal from './components/ReturnReasonModal.vue'
import ReassignApproverModal from './components/ReassignApproverModal.vue'
import { adjectivalColor, fmtGE } from '@/Utils/ClassRecord/gradeUtils.js'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

const props = defineProps({
  classRecord:        Object,
  isAdmin:            { type: Boolean, default: false },
  isMonitorView:      { type: Boolean, default: false },
  hasPin:             { type: Boolean, default: false },
  panel:              { type: Object,  default: () => ({ has_pin: false, signature_uri: null, quarters: {} }) },
  gradingOptions:     { type: Array, default: () => [] },
  stanineLookup:      { type: Array, default: () => [] },
  gradingScheme:      { type: String, default: 'legacy' },
  isCurrentSY:        { type: Boolean, default: true },
  currentSYName:      { type: String, default: null },
  sameSubjectRecords: { type: Array, default: () => [] },
  siblings:           { type: Array, default: () => [] },
  quizzes:            { type: Array, default: () => [] },
  scheduledDays:      { type: Array, default: () => [] },
  scheduledDaysBySubject: { type: Object, default: () => ({}) },
  // Reviewed (locked) weeks and coordinator-opened revision windows of this section's Weekly Assessment Tracker
  watWeeks:           { type: Object, default: () => ({ locked: [], revision: [] }) },
  canOverrideWatLock: { type: Boolean, default: false },
})

const page = usePage()

function hostQuiz(quiz) {
  if (quiz.question_count === 0) {
    alert('Add at least one question before hosting a session.')
    return
  }
  router.post(route('quiz.sessions.store', quiz.id))
}

// ── Quarter tabs ──────────────────────────────────────────────────────────────
const activeQuarter = ref(1)
const activeSubTab  = ref('setup')  // 'setup' | 'scores' | 'attendance'

const currentQuarterData = computed(() =>
  props.classRecord.quarters?.find(q => q.quarter === activeQuarter.value) ?? null
)

// ── Per-quarter grading option ─────────────────────────────────────────────────
// The option in force for the active quarter: the quarter's override if set,
// else the record default. Leaves carry the weight + assessments.
function leavesOf(option) {
  const cats = option?.categories ?? []
  const parentIds = new Set(cats.map(c => c.parent_id).filter(Boolean))
  const byId = Object.fromEntries(cats.map(c => [c.id, c]))
  return cats
    .filter(c => !parentIds.has(c.id))
    .map(c => ({
      ...c,
      display_name: c.parent_id && byId[c.parent_id] ? `${byId[c.parent_id].name} · ${c.name}` : c.name,
    }))
    .sort((a, b) => a.sort_order - b.sort_order)
}

const currentGradingOption = computed(() =>
  currentQuarterData.value?.grading_option ?? props.classRecord.grading_option
)

// Compliance-mode categories (e.g. Values Education) have no "non-graded"
// concept — every assessment IS the checkbox being tracked. The backend
// forces is_graded=true/max_score=1 regardless of what's submitted (see
// ClassRecordAssessmentController::upsert()); the Setup tab mirrors that
// here so the toggle a teacher would otherwise reach for — reading "no
// numeric grade" as "Non-graded" — never appears for this grading mode.
const isSetupComplianceMode = computed(() => currentGradingOption.value?.grading_mode === 'compliance')

// ── Shared (PEHM) record co-teacher scoping ───────────────────────────────────
// Which subject_id(s), if any, the CURRENT user owns on this record — empty
// for a normal (non-shared) record, or for an admin/monitor who isn't
// personally one of the co-teachers. Used to scope which grading-category
// columns and attendance dates this user may edit vs. view read-only.
const ownedSubjectIds = computed(() => {
  const userId = page.props.auth?.user?.id
  const coTeachers = props.classRecord.co_teachers ?? []
  return coTeachers
    .filter(ct => ct.user_id === userId)
    .map(ct => ct.subject_id)
})

// Every distinct subject on a shared record, for the attendance subject
// switcher — empty for a normal (non-shared) record.
const sharedSubjects = computed(() => {
  const coTeachers = props.classRecord.co_teachers ?? []
  const seen = new Map()
  for (const ct of coTeachers) {
    if (ct.subject_id && !seen.has(ct.subject_id)) {
      seen.set(ct.subject_id, { id: ct.subject_id, name: ct.subject?.name ?? `Subject #${ct.subject_id}` })
    }
  }
  return [...seen.values()]
})

const currentLeafCategories = computed(() => leavesOf(currentGradingOption.value))

/**
 * Can the current user edit THIS leaf category's assessments in the Setup
 * tab? Same rule as ScoreGrid's canEditCategory() — a category with no
 * subject_id (normal case) is always editable subject to isLocked/isReadOnly;
 * a subject-tagged leaf on a shared PEHM record is scoped to whichever
 * teacher owns that subject. Admins always pass.
 */
function canEditCategory(cat) {
  if (props.isAdmin) return true
  if (!cat.subject_id) return true
  return ownedSubjectIds.value.includes(cat.subject_id)
}

const isLocked   = computed(() => currentQuarterData.value?.is_locked ?? false)
// Past school year, or viewing as a CID Chief / Academic Unit Head monitor —
// both render every tab fully read-only (no new write surface, no separate
// component needed — every edit affordance in this page already checks this).
const isReadOnly = computed(() => !props.isCurrentSY || props.isMonitorView)

// Sub-tab bar (Setup / Scores / Attendance / ILA / Live Quiz)
// ILA only applies to subjects that reserve an Independent Learning Period.
const subTabs = computed(() => [
  { key: 'setup',       label: 'Setup',              icon: Cog6ToothIcon },
  { key: 'scores',      label: 'Scores & Grades',    icon: ChartBarIcon },
  { key: 'attendance',  label: 'Attendance',          icon: ClipboardDocumentListIcon },
  ...(props.classRecord.subject?.has_ilp ? [{ key: 'ila', label: 'ILA', icon: BoltIcon }] : []),
  { key: 'character',   label: 'Character Rating',    icon: HeartIcon },
  { key: 'quiz',        label: 'Live Quiz',           icon: PlayCircleIcon },
])

watch(subTabs, (tabs) => {
  if (!tabs.some(t => t.key === activeSubTab.value)) activeSubTab.value = 'setup'
})

// ── Assessment setup ──────────────────────────────────────────────────────────
// Build editable assessment rows from the grading option categories
const assessmentDraft = ref({})

function buildDraft(quarter) {
  const draft = {}
  const option = quarter?.grading_option ?? props.classRecord.grading_option
  for (const cat of leavesOf(option)) {
    draft[cat.id] = []
    const existing = (quarter?.assessments ?? [])
      .filter(a => a.grading_category_id === cat.id)
      .sort((a, b) => {
        const aDate = [...(a.activity_dates?.length ? a.activity_dates : [a.activity_date]).filter(Boolean)].sort()[0] ?? '9999-12-31'
        const bDate = [...(b.activity_dates?.length ? b.activity_dates : [b.activity_date]).filter(Boolean)].sort()[0] ?? '9999-12-31'
        return aDate.localeCompare(bDate)
          || Number(a.assessment_number) - Number(b.assessment_number)
          || Number(a.id) - Number(b.id)
      })

    // Show at least max_assessments rows OR all saved rows, whichever is more
    const rowCount = Math.max(cat.max_assessments, existing.length)
    const usedNumbers = new Set(existing.map(a => Number(a.assessment_number)))
    const displayNumbers = existing.map(a => Number(a.assessment_number))
    for (let n = 1; displayNumbers.length < rowCount; n++) {
      if (!usedNumbers.has(n)) displayNumbers.push(n)
    }
    for (const n of displayNumbers) {
      const found = existing.find(a => a.assessment_number === n)
      const foundDates = found
        ? [...new Set((found.activity_dates?.length ? found.activity_dates : [found.activity_date]).filter(Boolean))].sort()
        : []
      const isCompliance = option?.grading_mode === 'compliance'
      draft[cat.id].push({
        grading_category_id: cat.id,
        assessment_number:   n,
        title:               found?.title ?? '',
        is_graded:           isCompliance ? true : (found ? !!found.is_graded : true),
        activity_date:       foundDates[0] ?? '',
        activity_dates:      foundDates,
        max_score:           isCompliance ? 1 : (found?.max_score ?? ''),
        _saved:              !!found,
        _db_id:              found?.id ?? null,  // track DB id for delete validation
        _dateInput:          '',
        _savedDates:         [...foundDates],
        _dateWarning:        null,
        _pendingDeletion:    !!found?.pending_deletion_request,
      })
    }
  }
  return draft
}

// Exam categories' number is policy identity, not a sequencing convenience —
// WatRuleService::deriveType() maps 1/2 to Long Test 1/2 for these codes,
// which controls WAT exam-window cap exemption. Renumbering them by date
// would silently flip which occurrence is exempt, so their displayed code
// always shows the real stored assessment_number, unaffected by date order.
const EXAM_CATEGORY_CODES = ['QE', 'SE', 'PE']

function earliestDraftDate(row) {
  const dates = (row.activity_dates?.length ? row.activity_dates : [row.activity_date]).filter(Boolean)
  return [...dates].sort()[0] ?? '9999-12-31'
}

/**
 * The code shown for a row (e.g. the "2" in "WW2") — live-reactive to date
 * edits, unlike the stored assessment_number. Ranks the category's current
 * draft rows by date (earliest first), so re-dating a row immediately
 * reflows every sibling's displayed number, before the row is even saved.
 */
function assessmentDisplayNumber(cat, row) {
  if (EXAM_CATEGORY_CODES.includes(cat.code)) return row.assessment_number

  const rows = assessmentDraft.value[cat.id] ?? []
  const sorted = [...rows].sort((a, b) =>
    earliestDraftDate(a).localeCompare(earliestDraftDate(b))
      || Number(a.assessment_number) - Number(b.assessment_number)
  )
  const idx = sorted.indexOf(row)
  return idx === -1 ? row.assessment_number : idx + 1
}

function setupSignature(draft) {
  return JSON.stringify(
    Object.entries(draft ?? {})
      .sort(([a], [b]) => Number(a) - Number(b))
      .flatMap(([, rows]) => rows.map(row => ({
        id: row._db_id ?? null,
        category: Number(row.grading_category_id),
        number: Number(row.assessment_number),
        title: String(row.title ?? ''),
        graded: !!row.is_graded,
        dates: [...(row.activity_dates ?? [])].sort(),
        maxScore: String(row.max_score ?? ''),
      })))
  )
}

const setupDirty = computed(() =>
  setupSignature(assessmentDraft.value) !== setupSignature(buildDraft(currentQuarterData.value))
)

function addAssessmentRow(catId) {
  const rows = assessmentDraft.value[catId]
  const nextNum = Math.max(0, ...rows.map(row => Number(row.assessment_number) || 0)) + 1
  rows.push({
    grading_category_id: catId,
    assessment_number:   nextNum,
    title:               '',
    is_graded:           true,
    activity_date:       '',
    activity_dates:      [],
    max_score:           isSetupComplianceMode.value ? 1 : '',
    _saved:              false,
    _db_id:              null,
    _dateInput:          '',
    _savedDates:         [],
    _dateWarning:        null,
  })
}

function onAssessmentGradingChange(row) {
  if (!row.is_graded) row.max_score = ''
}

async function removeAssessmentRow(catId, idx) {
  const row = assessmentDraft.value[catId][idx]

  if ((row.activity_dates ?? []).some(isWatLocked)) {
    await Swal.fire('Week is locked', WAT_LOCK_REASON, 'info')
    return
  }

  if (row._pendingDeletion) {
    await Swal.fire('Deletion Already Requested', 'A deletion request for this assessment is awaiting Assistant CID Chief for Academic Affairs approval.', 'info')
    return
  }

  // Plotted (dated) + already-saved assessments are considered announced to
  // students during their scheduled week — while that week is current, they
  // can no longer be dropped from the grid directly. File a deletion request
  // instead; the row stays until ACIDAA acts on it. Outside that window
  // (week hasn't arrived yet, or has already passed) fall through to a
  // direct delete, same as an unplotted row.
  if (row._db_id && (row.activity_dates ?? []).some(isWithinScheduledWeek)) {
    requestDeletionRow.value = row
    requestDeletionDate.value = null
    requestDeletionReason.value = ''
    showRequestDeletionModal.value = true
    return
  }

  // If it has a DB assessment ID, check if scores exist
  if (row._db_id) {
    try {
      const { data } = await axios.get(
        route('class-records.scores.index', { classRecord: props.classRecord.id, q: activeQuarter.value })
      )
      // Keys are "studentId_assessmentId"; cleared scores remain as null values.
      const hasScores = Object.entries(data).some(([k, v]) => v !== null && k.endsWith(`_${row._db_id}`))
      if (hasScores) {
        await Swal.fire('Cannot Remove', 'This assessment already has scores entered. Clear all scores for it first.', 'warning')
        return
      }
    } catch { /* allow removal if check fails */ }
  }

  assessmentDraft.value[catId].splice(idx, 1)
  // Compact numbering by the existing assessment sequence, not by the
  // chronological display order. Dates control position; labels/types such
  // as LT1/LT2 must not be reassigned merely because an earlier date exists.
  const remainingByNumber = [...assessmentDraft.value[catId]]
    .sort((a, b) => Number(a.assessment_number) - Number(b.assessment_number))
  remainingByNumber.forEach((r, i) => { r.assessment_number = i + 1 })
}

// ── Request deletion of a plotted assessment (ACIDAA approval required) ───────

const showRequestDeletionModal = ref(false)
const requestDeletionRow = ref(null)
const requestDeletionDate = ref(null)
const requestDeletionReason = ref('')
const submittingDeletionRequest = ref(false)

async function submitDeletionRequest() {
  const row = requestDeletionRow.value
  if (! row || ! requestDeletionReason.value.trim()) return

  submittingDeletionRequest.value = true
  try {
    await axios.post(
      route('class-records.assessments.request-deletion', {
        classRecord: props.classRecord.id, q: activeQuarter.value, assessment: row._db_id,
      }),
      {
        reason: requestDeletionReason.value,
        activity_date: requestDeletionDate.value,
      }
    )
    if (!requestDeletionDate.value) row._pendingDeletion = true
    showRequestDeletionModal.value = false
    router.reload({ only: ['classRecord'] })
    await Swal.fire({
      icon: 'success', title: 'Deletion requested',
      text: 'Awaiting Assistant CID Chief for Academic Affairs approval.',
      timer: 2000, showConfirmButton: false,
    })
  } catch (err) {
    showError(err, { fallback: 'Failed to submit deletion request.' })
  } finally {
    submittingDeletionRequest.value = false
  }
}

const savingSetup = ref(false)
const setupErrors = ref([])

watch(activeQuarter, (q) => {
  activeSubTab.value    = 'setup'
  assessmentDraft.value = buildDraft(currentQuarterData.value)
  savingSetup.value     = false
  setupErrors.value     = []
}, { immediate: true })

watch(() => props.classRecord.quarters, () => {
  assessmentDraft.value = buildDraft(currentQuarterData.value)
}, { deep: true })

// Title, Activity Date, and Max Score are all required per row. A row left
// completely untouched is just an unused placeholder and is skipped quietly,
// but a row with only SOME of those fields filled in used to be silently
// dropped from the save — the teacher would think it saved when it hadn't.
// Now it blocks the save with a specific error instead.
async function saveSetup() {
  savingSetup.value = true
  setupErrors.value = []

  const allRows = Object.values(assessmentDraft.value).flat()
  const incomplete = []
  const assessments = []

  for (const a of allRows) {
    const hasTitle = !!a.title
    const hasDate  = (a.activity_dates?.length ?? 0) > 0
    const hasScore = a.max_score !== '' && a.max_score !== null && a.max_score !== undefined

    if (!hasTitle && !hasDate && !hasScore) continue // untouched placeholder row

    if (!hasTitle || !hasDate || (a.is_graded && !hasScore)) {
      const cat = currentLeafCategories.value.find(c => c.id === a.grading_category_id)
      const label = cat ? `${cat.code}${assessmentDisplayNumber(cat, a)}` : `Row ${a.assessment_number}`
      const missing = []
      if (!hasTitle) missing.push('Title')
      if (!hasDate)  missing.push('Activity Date')
      if (a.is_graded && !hasScore) missing.push('Max Score')
      incomplete.push(`${label}: missing ${missing.join(', ')}`)
      continue
    }

    assessments.push({
      id:                   a._db_id,
      grading_category_id:  a.grading_category_id,
      assessment_number:    a.assessment_number,
      title:                a.title,
      is_graded:            a.is_graded,
      activity_date:        a.activity_date,
      activity_dates:       a.activity_dates,
      max_score:            a.is_graded ? a.max_score : null,
    })
  }

  if (incomplete.length) {
    setupErrors.value = incomplete.map(m => `Incomplete row — ${m}.`)
    savingSetup.value = false
    return
  }

  if (!assessments.length) {
    setupErrors.value = ['Add at least one assessment with a title, activity date, and max score.']
    savingSetup.value = false
    return
  }

  try {
    const submit = (confirmScoreRemoval = false) => axios.post(
      route('class-records.assessments.upsert', { classRecord: props.classRecord.id, q: activeQuarter.value }),
      {
        assessments,
        confirm_non_graded_score_removal: confirmScoreRemoval,
      }
    )
    let response
    try {
      response = await submit()
    } catch (err) {
      if (err.response?.status !== 409 || !err.response?.data?.requires_confirmation) throw err
      const result = await Swal.fire({
        icon: 'warning',
        title: 'Remove saved scores?',
        text: err.response.data.message,
        showCancelButton: true,
        confirmButtonText: 'Remove scores and continue',
        confirmButtonColor: '#dc2626',
      })
      if (!result.isConfirmed) return
      response = await submit(true)
    }
    const { data } = response
    if (data.warnings?.length) {
      await Swal.fire({ icon: 'warning', title: 'Saved — please double-check', html: data.warnings.join('<br>') })
    } else {
      await Swal.fire({ icon: 'success', title: 'Setup saved!', timer: 1000, showConfirmButton: false })
    }
    router.reload({ only: ['classRecord'] })
    loadSectionCalendar()
  } catch (err) {
    if (err.response?.status === 422 && err.response?.data?.errors) {
      setupErrors.value = Object.values(err.response.data.errors).flat()
    } else {
      setupErrors.value = [err.response?.data?.message ?? 'Failed to save setup.']
    }
  } finally {
    savingSetup.value = false
  }
}

// ── Section assessment calendar (visibility + 3/day enforcement) ──────────────

const sectionCalendarDays = ref([])
const showSectionCalendar = ref(false)

async function loadSectionCalendar() {
  if (!props.classRecord.section_id) return
  try {
    const { data } = await axios.get(
      route('class-records.assessments.section-calendar', props.classRecord.id)
    )
    sectionCalendarDays.value = data
  } catch { /* calendar is a reference view only — fail silently */ }
}

onMounted(loadSectionCalendar)

// ── WAT rules (mirrors WatRuleService — server re-validates authoritatively) ──
const WAT = { dailyGraded: 3, dailyMajor: 2, weeklyGraded: 15, weeklyMajor: 6 }

const categoriesById = computed(() =>
  Object.fromEntries(currentLeafCategories.value.map(c => [c.id, c]))
)

// Major = worth ≥10% of the quarterly grade (type is server-derived from the
// category, so the weight rule is the whole client-side check). Mirrors
// WatRuleService::isMajor() — compliance-mode options (e.g. Values Ed) score
// a checkbox, not a number, so there is no major-exam concept to apply here.
function isMajorRow(row) {
  const cat = categoriesById.value[row.grading_category_id]
  if (!cat) return false
  if (currentGradingOption.value?.grading_mode === 'compliance') return false
  // Nothing stops plotting more rows than max_assessments (see buildDraft's
  // rowCount above) — divide by however many actually exist when that's
  // larger than the configured cap, mirroring WatRuleService::isMajor().
  const actualCount = assessmentDraft.value[cat.id]?.length ?? 0
  const denominator = Math.max(1, cat.max_assessments, actualCount)
  // rounding guards the exact-10% boundary against float division (0.30 / 3)
  return Math.round((cat.weight / denominator) * 1e6) / 1e6 >= 0.10
}

// Overlays this quarter's own unsaved-but-dated draft rows onto the
// server-side section calendar so a stale/leftover row (dated via a prior
// calendar click or table edit, never saved) is visible and removable
// instead of silently consuming a day's WAT budget with no on-screen trace.
// Server-saved occurrences are already present via sectionCalendarDays.
// Only newly added dates are overlaid here and tagged is_pending so the
// calendar can distinguish them from confirmed entries.
const calendarDaysWithPending = computed(() => {
  const byDate = new Map(sectionCalendarDays.value.map(d => [d.date, { ...d, items: [...d.items] }]))

  for (const cat of currentLeafCategories.value) {
    for (const row of assessmentDraft.value[cat.id] ?? []) {
      for (const date of row.activity_dates ?? []) {
        if ((row._savedDates ?? []).includes(date)) continue
        const entry = byDate.get(date) ?? { date, count: 0, graded_count: 0, major_count: 0, items: [] }
        entry.items.push({
          id:            `pending-${cat.id}-${row.assessment_number}-${date}`,
          title:         row.title || '(untitled)',
          subject_name:  props.classRecord.subject_name,
          teacher_name:  null,
          category_code: cat.code,
          is_graded:     row.is_graded,
          is_major:      isMajorRow(row),
          is_own_record: true,
          is_pending:    true,
          occurrence_number: (row.activity_dates ?? []).indexOf(date) + 1,
          occurrence_total: (row.activity_dates ?? []).length,
        })
        entry.count += 1
        if (row.is_graded && !isSetupComplianceMode.value) {
          entry.graded_count = (entry.graded_count ?? 0) + 1
          if (isMajorRow(row)) entry.major_count = (entry.major_count ?? 0) + 1
        }
        byDate.set(date, entry)
      }
    }
  }

  return [...byDate.values()]
})

// ── Weekly Assessment Tracker review state ────────────────────────────────────
// Once the Homeroom Coordinator signs a section-week it is locked for teachers; while the coordinator
// has asked for revisions the Wednesday cutoff is lifted for that week. The server enforces both.
function mondayKey(dateStr) {
  const d = new Date(dateStr + 'T00:00:00')
  d.setDate(d.getDate() - ((d.getDay() + 6) % 7))
  const pad = n => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}
const isWatLocked = dateStr => !props.canOverrideWatLock && (props.watWeeks?.locked ?? []).includes(mondayKey(dateStr))
const inRevisionWindow = dateStr => (props.watWeeks?.revision ?? []).includes(mondayKey(dateStr))
const WAT_LOCK_REASON = 'This week\'s Weekly Assessment Tracker is already reviewed and signed by the Homeroom Coordinator, so it is locked.'
function pastPlottingDeadline(dateStr) {
  return new Date() > plottingDeadline(dateStr) && !inRevisionWindow(dateStr)
}

// Monday of the date's week, minus 5 days = the preceding Wednesday, cutoff
// at 12:00 NN (not end of day) so coordinators/CID Chief have from Wednesday
// afternoon onward to review the week's plotted assessments.
function plottingDeadline(dateStr) {
  const d = new Date(dateStr + 'T00:00:00')
  const monday = new Date(d)
  monday.setDate(d.getDate() - ((d.getDay() + 6) % 7))
  const wednesday = new Date(monday)
  wednesday.setDate(monday.getDate() - 5)
  wednesday.setHours(12, 0, 0, 0)
  return wednesday
}

// Per-date totals use the server's consolidated WAT counts, with unsaved dates
// already overlaid exactly once by calendarDaysWithPending. This is important
// for elective/science blocks: their visible rows remain separate in the
// calendar but a shared configured block consumes only one WAT unit.
const dateCounts = computed(() => watCountsFromCalendarDays(calendarDaysWithPending.value))

// ── Schedule-day restriction ──────────────────────────────────────────────────
// Faculty may only date assessments on days the class meets per the schedule.
// Fail-open when no schedule is plotted yet; admins keep every day pickable
// so they can plot make-up/special dates (server warns instead of blocking).
const WEEKDAY_ORDER = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']

/**
 * Scheduled weekdays for a given subject_id — looks up
 * scheduledDaysBySubject (populated for every subject on a shared PEHM
 * record, keyed by subject_id) and falls back to the flat scheduledDays
 * prop (the record's own default subject) when the subject isn't known or
 * this is a normal, non-shared record. This is what makes each co-teacher's
 * OWN subject schedule apply instead of always the record creator's.
 */
function scheduledDaysFor(subjectId) {
  if (subjectId != null) {
    const days = props.scheduledDaysBySubject?.[String(subjectId)]
    if (days) return days
  }
  return props.scheduledDays
}

function disabledWeekdaysFor(subjectId) {
  const days = scheduledDaysFor(subjectId)
  if (props.isAdmin || !days.length) return []
  return WEEKDAY_ORDER.filter(d => !days.includes(d))
}

// Per-row disabled weekdays — resolves each leaf category's own subject_id
// (null for a normal record, which resolves to the record's own schedule).
function disabledWeekdaysForCategory(cat) {
  return disabledWeekdaysFor(cat?.subject_id)
}

const disabledWeekdays = computed(() => disabledWeekdaysFor(null))

function meetingDaysLabelFor(subjectId) {
  const days = scheduledDaysFor(subjectId)
  return WEEKDAY_ORDER.filter(d => days.includes(d)).map(d => d.slice(0, 3)).join(' · ')
}

const meetingDaysLabel = computed(() => meetingDaysLabelFor(null))

function onDateChange(row) {
  const date = row._dateInput
  if (!date) {
    row._dateWarning = null
    return
  }
  if ((row.activity_dates ?? []).includes(date)) {
    row._dateWarning = 'That date is already selected.'
    row._dateInput = ''
    return
  }
  if (isWatLocked(date)) {
    row._dateWarning = WAT_LOCK_REASON
    row._dateInput = ''
    return
  }
  const counts = dateCounts.value.get(date) ?? { graded: 0, major: 0 }
  // Compliance rows (Values Education) are exempt from the graded cap.
  const countsAsGraded = row.is_graded && !isSetupComplianceMode.value
  if (countsAsGraded && counts.graded >= WAT.dailyGraded) {
    row._dateWarning  = `Section already has ${WAT.dailyGraded} graded assessments on ${date} — pick another date.`
    row._dateInput = ''
  } else if (countsAsGraded && isMajorRow(row) && counts.major >= WAT.dailyMajor) {
    row._dateWarning  = `Section already has ${WAT.dailyMajor} major assessments on ${date} — pick another date.`
    row._dateInput = ''
  } else if (!props.isAdmin && pastPlottingDeadline(date)) {
    const deadline = plottingDeadline(date).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
    row._dateWarning  = `Plotting deadline passed — assessments must be plotted by 12:00 NN of the Wednesday before their week (${deadline}).`
    row._dateInput = ''
  } else {
    row._dateWarning = null
    row.activity_dates = [...(row.activity_dates ?? []), date].sort()
    row.activity_date = row.activity_dates[0] ?? ''
    row._dateInput = ''
  }
}

async function removeActivityDate(row, date) {
  if (isWatLocked(date)) {
    await Swal.fire('Week is locked', WAT_LOCK_REASON, 'info')
    return
  }
  if (row._db_id && (row._savedDates ?? []).includes(date) && isWithinScheduledWeek(date)) {
    requestDeletionRow.value = row
    requestDeletionDate.value = date
    requestDeletionReason.value = ''
    showRequestDeletionModal.value = true
    return
  }

  row.activity_dates = (row.activity_dates ?? []).filter(value => value !== date)
  row.activity_date = row.activity_dates[0] ?? ''
  row._dateWarning = null
}

// ── Click-to-schedule calendar wiring ──────────────────────────────────────
// Exposes the Setup tab's assessment rows to SectionAssessmentCalendar so a
// teacher can click a day and create/assign an assessment on it, instead of
// only using the per-row date picker in the table. Every category that still
// has editable room (either an existing untitled/undated placeholder row, or
// simply "add another") is offered — the picker lets the teacher type the
// title right there, so the calendar can be used as the primary entry point
// without visiting the table first. The calendar defers to the exact same
// dateCounts/deadline/schedule-day checks used elsewhere on this page — the
// server still re-validates on Save regardless.
const pendingAssessmentCategories = computed(() => {
  const cats = []
  for (const cat of currentLeafCategories.value) {
    if (!canEditCategory(cat)) continue
    if (isLocked.value || isReadOnly.value) continue
    const rows = assessmentDraft.value[cat.id] ?? []
    // An undated row is the natural target for a new date. A row that
    // already has a date but was never saved (_db_id is null) is a leftover
    // from an earlier, uncommitted attempt — e.g. dated via the calendar,
    // then the page was reused before Save was clicked. Surfacing it here
    // (instead of only ever creating a fresh row) prevents the picker from
    // silently stacking a second draft entry on top of the first, which
    // used to double-count toward the daily/weekly cap client-side while
    // the teacher could see only one (the earlier, still-unsaved) entry.
    const openRow = rows.find(r => !r.activity_date)
    const unsavedDatedRows = rows.filter(r => r.activity_date && !r._db_id)
    cats.push({
      key:      String(cat.id),
      label:    `${cat.code} — ${cat.display_name}`,
      catId:    cat.id,
      subjectId: cat.subject_id ?? null,
      openRow,
      unsavedDatedRows,
    })
  }
  return cats
})

// Schedule-day + plotting-deadline feasibility for a candidate date, mirrors
// the same two checks onDateChange() applies per-row (fail-open on schedule
// when no scheduledDays are known yet; admins bypass both like elsewhere).
// `subjectId` scopes the schedule check to one co-teacher's own subject —
// omitted, it falls back to the record's own default subject (unaffected,
// non-shared records only ever have the one).
function calendarDateFeasibility(dateStr, subjectId = null) {
  if (isWatLocked(dateStr)) return { ok: false, reason: WAT_LOCK_REASON }
  if (!props.isAdmin) {
    const days = scheduledDaysFor(subjectId)
    if (days.length) {
      const weekday = WEEKDAY_ORDER[(new Date(`${dateStr}T00:00:00`).getDay() + 6) % 7]
      if (!days.includes(weekday)) {
        return { ok: false, reason: `${props.classRecord.subject_name ?? 'This subject'} has no scheduled class with this section on ${weekday}s.` }
      }
    }
  }
  if (!props.isAdmin && pastPlottingDeadline(dateStr)) {
    const deadline = plottingDeadline(dateStr).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
    return { ok: false, reason: `Plotting deadline passed — must be plotted by 12:00 NN of the Wednesday before (${deadline}).` }
  }
  return { ok: true, reason: null }
}

// Grid-level (pre-category-choice) feasibility: a day is only greyed out if
// it fails for EVERY one of the teacher's own pending categories — on a
// shared PEHM record, a co-teacher's calendar spans just their own
// subject(s), but this stays permissive so a mixed set never blocks a day
// that's genuinely open for at least one of them. The picker itself (once a
// category is chosen) re-checks strictly against that category's own subject.
function calendarCellFeasibility(dateStr) {
  if (!pendingAssessmentCategories.value.length) return { ok: true, reason: null }
  let lastResult = { ok: true, reason: null }
  for (const cat of pendingAssessmentCategories.value) {
    const result = calendarDateFeasibility(dateStr, cat.subjectId)
    if (result.ok) return result
    lastResult = result
  }
  return lastResult
}

async function onCalendarSchedule({ catId, title, isGraded, maxScore, date, dates, targetRecordIds }) {
  try {
    const { data } = await axios.post(
      route('class-records.assessments.plot', {
        classRecord: props.classRecord.id,
        q: activeQuarter.value,
      }),
      {
        grading_category_id: catId,
        title,
        max_score: maxScore,
        is_graded: isGraded,
        activity_date: date,
        activity_dates: dates ?? [date],
        target_class_record_ids: targetRecordIds,
      },
    )

    await loadSectionCalendar()
    router.reload({ only: ['classRecord'] })

    if (data.skipped?.length) {
      await Swal.fire({
        icon: 'warning',
        title: 'Assessment saved',
        html: `Saved directly to ${data.created.length} Class Record Setup(s).<br><br>` +
          data.skipped.map(row => `<div class="text-left text-xs"><strong>${row.label}</strong>: ${row.reason}</div>`).join(''),
      })
    } else {
      await Swal.fire({
        icon: 'success',
        title: 'Assessment saved to Setup',
        text: `Saved directly to ${data.created.length} section(s).`,
        timer: 1600,
        showConfirmButton: false,
      })
    }
  } catch (err) {
    Swal.fire(
      'Could not save assessment',
      Object.values(err.response?.data?.errors ?? {}).flat()[0]
        ?? err.response?.data?.message
        ?? 'That assessment could not be saved.',
      'error',
    )
  }
}

// Removes a stale/leftover unsaved-but-dated row directly from the calendar
// (the "Unsaved" badge + X button in the day-detail panel) — the synthetic
// id `pending-{catId}-{assessmentNumber}` set in calendarDaysWithPending()
// is parsed back to find and clear that exact row. Clears the date rather
// than splicing the row out entirely, so its title/max-score (if any were
// typed) aren't lost — same soft-touch as un-dating a row in the table.
function onCalendarClearPending(item) {
  const match = /^pending-(\d+)-(\d+)-(\d{4}-\d{2}-\d{2})$/.exec(item.id)
  if (!match) return
  const catId = Number(match[1])
  const assessmentNumber = Number(match[2])
  const date = match[3]
  const row = (assessmentDraft.value[catId] ?? []).find(r => r.assessment_number === assessmentNumber)
  if (!row) return
  row.activity_dates = (row.activity_dates ?? []).filter(value => value !== date)
  row.activity_date = row.activity_dates[0] ?? ''
  row._dateWarning   = null
}

// ── Copy assessments ──────────────────────────────────────────────────────────

const copyingFrom = ref(false)
const showCopyFromRecordModal = ref(false)

const currentHasAssessments = computed(() =>
  (currentQuarterData.value?.assessments?.length ?? 0) > 0
)

// Blank placeholder rows (no plotted date) don't block a grading-option change;
// the server clears them and still rejects when scores exist.
const currentHasPlottedAssessments = computed(() =>
  (currentQuarterData.value?.assessments ?? []).some(a => (a.activity_dates?.length ?? 0) > 0)
)

const quartersWithAssessments = computed(() =>
  (props.classRecord.quarters ?? [])
    .filter(q => q.quarter !== activeQuarter.value && (q.assessments?.length ?? 0) > 0)
    .sort((a, b) => a.quarter - b.quarter)
)

const sameSubjectRecords = computed(() =>
  (props.sameSubjectRecords ?? []).filter(r => r.id !== props.classRecord.id)
)

async function copyFromQuarter(sourceQ) {
  copyingFrom.value = true
  try {
    await axios.post(
      route('class-records.assessments.copy-from', { classRecord: props.classRecord.id, q: activeQuarter.value }),
      { source_quarter: sourceQ }
    )
    router.reload({ only: ['classRecord'] })
  } catch (err) {
    showError(err, { fallback: 'Failed to copy assessments.' })
  } finally {
    copyingFrom.value = false
  }
}

const copyFromRecordId   = ref(null)
const copyFromRecordQ    = ref(1)
const copyingFromRecord  = ref(false)

async function copyFromRecord() {
  if (!copyFromRecordId.value) return
  copyingFromRecord.value = true
  try {
    await axios.post(
      route('class-records.assessments.copy-from-record', { classRecord: props.classRecord.id, q: activeQuarter.value }),
      { source_class_record_id: copyFromRecordId.value, source_quarter: copyFromRecordQ.value }
    )
    showCopyFromRecordModal.value = false
    router.reload({ only: ['classRecord'] })
  } catch (err) {
    showError(err, { fallback: 'Failed to copy.' })
  } finally {
    copyingFromRecord.value = false
  }
}

// ── Add co-teacher (admin) ─────────────────────────────────────────────────────

const showAddCoTeacherModal        = ref(false)
const loadingCoTeacherCandidates   = ref(false)
const coTeacherCandidates          = ref({ subjects: [], teachers_by_subject: {} })
const selectedCoTeacherSubjectId   = ref(null)
const selectedCoTeacherUserId      = ref(null)
const addingCoTeacher              = ref(false)

watch(selectedCoTeacherSubjectId, () => { selectedCoTeacherUserId.value = null })

async function openAddCoTeacherModal() {
  selectedCoTeacherSubjectId.value = null
  selectedCoTeacherUserId.value    = null
  showAddCoTeacherModal.value      = true
  loadingCoTeacherCandidates.value = true
  try {
    const { data } = await axios.get(route('class-records.co-teacher-candidates', props.classRecord.id))
    coTeacherCandidates.value = data
  } catch (err) {
    showError(err, { fallback: 'Failed to load eligible subjects.' })
    coTeacherCandidates.value = { subjects: [], teachers_by_subject: {} }
  } finally {
    loadingCoTeacherCandidates.value = false
  }
}

async function submitAddCoTeacher() {
  if (!selectedCoTeacherSubjectId.value || !selectedCoTeacherUserId.value) return
  addingCoTeacher.value = true
  try {
    await axios.post(route('class-records.join', props.classRecord.id), {
      subject_id: selectedCoTeacherSubjectId.value,
      teacher_id: selectedCoTeacherUserId.value,
    })
    showAddCoTeacherModal.value = false
    router.reload({ only: ['classRecord'] })
  } catch (err) {
    showError(err, { fallback: 'Failed to add co-teacher.' })
  } finally {
    addingCoTeacher.value = false
  }
}

// ── Apply this setup to other sections (push direction) ───────────────────────

const showApplyToSectionsModal = ref(false)
const applyToSectionIds         = ref([])
const applyingToSections        = ref(false)

const applyEligibleRecords = computed(() =>
  sameSubjectRecords.value.filter(r => r.school_year === props.currentSYName)
)
const applyPastYearRecords = computed(() =>
  sameSubjectRecords.value.filter(r => r.school_year !== props.currentSYName)
)

function openApplyToSectionsModal() {
  if (setupDirty.value) {
    Swal.fire('Save Setup First', 'Save your current Setup changes before applying them to other sections.', 'warning')
    return
  }
  applyToSectionIds.value = []
  showApplyToSectionsModal.value = true
}

const sourceApplyCategoryIds = computed(() => {
  const ids = (currentQuarterData.value?.assessments ?? [])
    .filter(assessment => {
      if (props.isAdmin || !(props.classRecord.co_teachers?.length)) return true
      const category = currentLeafCategories.value.find(cat => cat.id === assessment.grading_category_id)
      return category ? canEditCategory(category) : false
    })
    .map(assessment => Number(assessment.grading_category_id))

  return [...new Set(ids)]
})

function applyTargetStatus(record) {
  const quarter = (record.apply_quarters ?? []).find(row => row.number === activeQuarter.value)
  if (!quarter) return { ok: false, reason: 'Quarter information is unavailable.' }
  if (quarter.is_locked) return { ok: false, reason: 'Quarter is locked.' }

  const sourceOptionId = currentQuarterData.value?.effective_grading_option_id
    ?? currentQuarterData.value?.grading_option_id
    ?? props.classRecord.grading_option_id
  if (Number(quarter.effective_grading_option_id) !== Number(sourceOptionId)) {
    return { ok: false, reason: 'Uses a different grading option.' }
  }

  const editableIds = new Set((quarter.editable_category_ids ?? []).map(Number))
  if (sourceApplyCategoryIds.value.some(id => !editableIds.has(id))) {
    return { ok: false, reason: 'You do not have access to the matching category on this section.' }
  }

  const categoryScoped = !props.isAdmin && (props.classRecord.co_teachers?.length ?? 0) > 0
  if (categoryScoped) {
    const existingIds = new Set((quarter.assessment_category_ids ?? []).map(Number))
    if (sourceApplyCategoryIds.value.some(id => existingIds.has(id))) {
      return { ok: false, reason: 'Your PEHM subject already has assessments in this quarter.' }
    }
  } else if (quarter.assessment_count > 0) {
    return { ok: false, reason: 'Setup already contains assessments.' }
  }

  if ((quarter.schedule_conflicts ?? []).length) {
    return {
      ok: false,
      reason: `Class does not meet on ${quarter.schedule_conflicts.join(', ')}.`,
    }
  }

  return { ok: true, reason: 'Ready to apply.' }
}

async function applyToSections() {
  if (!applyToSectionIds.value.length) return
  applyingToSections.value = true
  try {
    const { data } = await axios.post(
      route('class-records.assessments.apply-to-sections', { classRecord: props.classRecord.id, q: activeQuarter.value }),
      { target_class_record_ids: applyToSectionIds.value }
    )
    showApplyToSectionsModal.value = false

    const appliedLines = (data.applied ?? []).map(a => {
      const warn = a.warnings?.length ? ` (${a.warnings.join(' ')})` : ''
      return `✓ ${a.label}: ${a.count} assessment(s) applied${warn}`
    })
    const skippedLines = (data.skipped ?? []).map(s => `✗ ${s.label}: ${s.reason}`)

    await Swal.fire({
      icon: skippedLines.length && !appliedLines.length ? 'warning' : 'success',
      title: 'Apply to Other Sections',
      html: [...appliedLines, ...skippedLines].map(l => `<div class="text-left text-xs">${l}</div>`).join(''),
    })
  } catch (err) {
    showError(err, { fallback: 'Failed to apply setup.' })
  } finally {
    applyingToSections.value = false
  }
}

// ── Final annual grades ───────────────────────────────────────────────────────
const showFinalGrades    = ref(false)
const finalGrades        = ref([])
const finalGradesLoading = ref(false)
const finalGradesError   = ref(null)
const finalGradesMode    = ref('numeric')  // 'numeric' | 'compliance' — set from the API response
const finalGradesScheme  = ref('legacy')   // 'legacy' | 'v2' (CIM 4.6 Rev 2 cumulative) — set from the API response

const allQuartersExist = computed(() =>
  [1, 2, 3, 4].every(q => (props.classRecord.quarters ?? []).some(qt => qt.quarter === q))
)

// The record's OWN pass label (e.g. "Completed") — used to color-code the
// remark column green/red without re-deriving the rule client-side.
const complianceSyPassLabel = computed(() => props.classRecord.grading_option?.compliance_pass_label ?? 'Completed')

const finalGradesSyRuleLabel = computed(() => {
  const rule = props.classRecord.grading_option?.compliance_sy_rule
  return rule === 'average_threshold' ? 'average of all 4 quarters vs. threshold' : 'every quarter must pass'
})

function fmtCompliancePct(val) {
  return val === null || val === undefined ? '—' : `${Number(val).toFixed(2)}%`
}

async function loadFinalGrades() {
  finalGradesLoading.value = true
  finalGradesError.value   = null
  try {
    const { data } = await axios.get(route('class-records.final-grades', props.classRecord.id))
    finalGrades.value = data.students ?? []
    finalGradesMode.value = data.gradingMode ?? 'numeric'
    finalGradesScheme.value = data.gradingScheme ?? 'legacy'
    if (data.message && !data.students?.length) {
      finalGradesError.value = data.message
    }
  } catch (err) {
    finalGradesError.value = err.response?.data?.message ?? 'Failed to load final grades.'
  } finally {
    finalGradesLoading.value = false
  }
}

function openFinalGrades() {
  showFinalGrades.value = true
  if (!finalGrades.value.length && !finalGradesLoading.value) {
    loadFinalGrades()
  }
}

// ── Quarter approval (submit → AUH → ACIDAA → CID Chief, lock, unlock) ─────────
const approval = useQuarterApproval(props.classRecord.id)
// The loaded schoolYear relation serializes as `school_year` and shadows the string column.
const syName = computed(() => props.classRecord.school_year?.name ?? props.classRecord.school_year)
const panelQuarter = computed(() => props.panel.quarters?.[activeQuarter.value] ?? null)
const scoreGridRef = ref(null)

// CSV for the PSHS system: approved quarters only, and only records with a numeric grade.
const csvExportBlockedReason = computed(() => {
  if (currentGradingOption.value?.grading_mode === 'compliance') return 'Compliance-graded records have no numeric grade to export.'
  if (panelQuarter.value?.state !== 'approved') return `Quarter ${activeQuarter.value} must be approved before the CSV can be exported.`
  return null
})

const showSubmitModal = ref(false)
const showUnlockModal = ref(false)
const unlockMode = ref('request')
const showReturnModal = ref(false)
const showReassignModal = ref(false)
const approvePin = ref({ show: false, loading: false, error: '' })
const cosignPin = ref({ show: false, loading: false, error: '' })

// Later quarters that are locked reopen together with this one (server enforces the same rule).
const alsoReopens = computed(() =>
  [1, 2, 3, 4].filter(n => n > activeQuarter.value && props.panel.quarters?.[n]?.is_locked)
)

function stateOf(n) {
  return props.panel.quarters?.[n]?.state ?? 'draft'
}

const QUARTER_STATE_LABEL = {
  draft: 'draft', awaiting_auh: 'in review', awaiting_acidaa: 'in review', awaiting_cid: 'in review',
  returned: 'returned', unlock_pending: 'unlock requested', reopened: 'reopened',
}
const unapprovedQuarters = computed(() => [1, 2, 3, 4].filter(n => stateOf(n) !== 'approved'))

function openSubmit() {
  approval.error.value = ''
  showSubmitModal.value = true
}

async function confirmSubmit(pin) {
  // Unsaved scores are not part of what the approvers will see — flush them first.
  const saved = await (scoreGridRef.value?.flushPendingScores?.() ?? true)
  if (saved === false) {
    approval.error.value = 'Some scores have not been saved yet. Wait for "Saved ✓" in the score grid, then try again.'
    return
  }
  if (await approval.submit(activeQuarter.value, pin)) showSubmitModal.value = false
}

async function withdrawSubmission() {
  const ok = await confirmAction({
    title: `Withdraw Quarter ${activeQuarter.value}?`,
    text: 'The quarter unlocks again so you can keep editing. Nobody has signed it yet.',
    confirmText: 'Withdraw',
  })
  if (!ok) return
  const result = await approval.cancel(panelQuarter.value.open_approval_id)
  if (!result) showError({ response: { data: { message: approval.error.value } } }, { fallback: 'Could not withdraw.' })
}

function openUnlock(mode) {
  unlockMode.value = mode
  approval.error.value = ''
  showUnlockModal.value = true
}

async function confirmUnlock({ reason, pin }) {
  const q = activeQuarter.value
  const done = unlockMode.value === 'emergency'
    ? await approval.emergencyUnlock(q, reason, pin)
    : await approval.requestUnlock(q, reason, pin)
  if (done) showUnlockModal.value = false
}

function openCoSign() {
  cosignPin.value = { show: true, loading: false, error: '' }
}

async function confirmCoSign(pin) {
  cosignPin.value.loading = true
  const done = await approval.coSign(activeQuarter.value, pin)
  cosignPin.value.loading = false
  if (done) cosignPin.value.show = false
  else cosignPin.value.error = approval.error.value
}

function openApprove() {
  approvePin.value = { show: true, loading: false, error: '' }
}

async function confirmApprove(pin) {
  approvePin.value.loading = true
  const done = await approval.approve(panelQuarter.value.open_approval_id, pin)
  approvePin.value.loading = false
  if (done) approvePin.value.show = false
  else approvePin.value.error = approval.error.value
}

function openReassign() {
  approval.error.value = ''
  showReassignModal.value = true
}

async function confirmReassign(userId) {
  const q = panelQuarter.value
  if (await approval.reassign(q.open_approval_id, q.reassign_stage, userId)) showReassignModal.value = false
}

function openReturn() {
  approval.error.value = ''
  showReturnModal.value = true
}

async function confirmReturn(reason) {
  if (await approval.returnTo(panelQuarter.value.open_approval_id, reason)) showReturnModal.value = false
}

// Print = the same server-rendered PDF, sent to the browser's print dialog via a hidden same-origin iframe.
function printQuarter() {
  const url = route('class-records.quarters.pdf', { classRecord: props.classRecord.id, q: activeQuarter.value })
  const frame = document.createElement('iframe')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;'
  frame.onload = () => {
    try {
      frame.contentWindow.focus()
      frame.contentWindow.print()
    } catch {
      window.open(url, '_blank')   // fallback: open the PDF and print from its viewer
    }
    setTimeout(() => frame.remove(), 60000)
  }
  frame.src = url
  document.body.appendChild(frame)
}

// ── Change grading option ────────────────────────────────────────────────────
const showChangeGradingOptionModal = ref(false)
const changeGradingOptionId        = ref(null)
const changingGradingOption        = ref(false)
const changeGradingOptionError     = ref(null)

const changeGradingOptionSelected = computed(() =>
  props.gradingOptions.find(o => o.id === changeGradingOptionId.value) ?? null
)

function openChangeGradingOptionModal() {
  changeGradingOptionId.value    = props.classRecord.grading_option_id
  changeGradingOptionError.value = null
  showChangeGradingOptionModal.value = true
}

async function saveGradingOptionChange() {
  changingGradingOption.value    = true
  changeGradingOptionError.value = null
  try {
    await axios.put(route('class-records.update', props.classRecord.id), {
      grading_option_id: changeGradingOptionId.value,
    })
    showChangeGradingOptionModal.value = false
    router.reload()
  } catch (err) {
    changeGradingOptionError.value = err.response?.data?.message ?? 'Failed to change grading option.'
  } finally {
    changingGradingOption.value = false
  }
}

// ── Per-quarter grading option change ─────────────────────────────────────────
const showQuarterOptionModal   = ref(false)
const quarterOptionId          = ref(null)
const savingQuarterOption      = ref(false)
const quarterOptionError       = ref(null)
const applyToRemainingQuarters = ref(false)

// Options applicable to the active quarter (null applicable_quarters = all).
function optionAppliesToQuarter(opt, q) {
  const aq = opt?.applicable_quarters
  return !aq || aq.length === 0 || aq.map(Number).includes(q)
}
const applicableGradingOptions = computed(() =>
  props.gradingOptions.filter(o => optionAppliesToQuarter(o, activeQuarter.value))
)

const quarterOptionSelected = computed(() =>
  props.gradingOptions.find(o => o.id === quarterOptionId.value) ?? null
)

function openQuarterOptionModal() {
  quarterOptionId.value = currentGradingOption.value?.id ?? props.classRecord.grading_option_id
  quarterOptionError.value = null
  applyToRemainingQuarters.value = false
  showQuarterOptionModal.value = true
}

/** Put the grading option for one quarter; returns null on success or a skip/failure reason. */
async function applyGradingOptionToQuarter(q) {
  try {
    await axios.put(
      route('class-records.quarters.grading-option', { classRecord: props.classRecord.id, q }),
      { grading_option_id: quarterOptionId.value },
    )
    return null
  } catch (err) {
    return err.response?.data?.message ?? 'Failed to change grading option.'
  }
}

async function saveQuarterOption() {
  savingQuarterOption.value = true
  quarterOptionError.value  = null

  const failure = await applyGradingOptionToQuarter(activeQuarter.value)
  if (failure) {
    quarterOptionError.value = failure
    savingQuarterOption.value = false
    return
  }

  const results = [{ quarter: activeQuarter.value, status: 'applied' }]

  if (applyToRemainingQuarters.value) {
    const option = quarterOptionSelected.value
    for (let q = activeQuarter.value + 1; q <= 4; q++) {
      const qt = props.classRecord.quarters?.find(x => x.quarter === q)
      if (qt?.is_locked) {
        results.push({ quarter: q, status: 'skipped', reason: 'locked' })
        continue
      }
      if ((qt?.assessments?.length ?? 0) > 0) {
        results.push({ quarter: q, status: 'skipped', reason: 'already has assessments' })
        continue
      }
      if (!optionAppliesToQuarter(option, q)) {
        results.push({ quarter: q, status: 'skipped', reason: 'option does not apply to this quarter' })
        continue
      }
      const err = await applyGradingOptionToQuarter(q)
      results.push(err ? { quarter: q, status: 'failed', reason: err } : { quarter: q, status: 'applied' })
    }
  }

  showQuarterOptionModal.value = false
  savingQuarterOption.value = false
  await router.reload({ only: ['classRecord'] })

  if (results.length > 1) {
    const applied = results.filter(r => r.status === 'applied').map(r => `Q${r.quarter}`)
    const rest = results.filter(r => r.status !== 'applied').map(r => `Q${r.quarter} (${r.reason})`)
    const lines = [`Applied: ${applied.join(', ')}.`]
    if (rest.length) lines.push(`Not changed: ${rest.join(', ')}.`)
    Swal.fire('Grading Option Updated', lines.join(' '), 'success')
  }
}

</script>

<template>
  <Head :title="`Class Record — ${classRecord.display_name}`" />
  <AdminLayout :title="classRecord.display_name">
    <div class="space-y-5">

      <AppPageHeader
        :title="classRecord.display_name"
        :subtitle="`${classRecord.year_level_section} · SY ${syName} · ${classRecord.grading_option?.name ?? ''}`"
        :breadcrumb="[
          { label: 'Class Records', href: route('class-records.page.index') },
          { label: classRecord.display_name },
        ]">
        <template #actions>
          <AppButton v-if="classRecord.can_change_grading_option" variant="secondary" @click="openChangeGradingOptionModal">
            <Cog6ToothIcon class="h-4 w-4" /> Change Grading Option
          </AppButton>
          <AppButton variant="secondary" as="a" :href="route('class-records.export', classRecord.id)">
            <ArrowDownTrayIcon class="h-4 w-4" /> Export All
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Co-teacher roster: only shown for a shared (e.g. PEHM) record -->
      <div v-if="classRecord.co_teachers?.length || isAdmin" class="flex flex-wrap items-center gap-2 text-sm">
        <span v-if="classRecord.co_teachers?.length" class="text-slate-500 font-medium">Shared with:</span>
        <span v-for="ct in classRecord.co_teachers" :key="ct.id"
          class="inline-flex items-center gap-1.5 rounded-full bg-indigo-50 text-indigo-700 px-3 py-1 text-xs font-medium">
          {{ ct.subject?.name ?? 'Subject' }} — {{ ct.user?.name ?? '—' }}
          <span v-if="ct.is_primary" class="text-indigo-400">(primary)</span>
        </span>
        <AppButton v-if="isAdmin" size="sm" variant="secondary" @click="openAddCoTeacherModal">
          <PlusIcon class="h-3.5 w-3.5" /> Add Co-teacher
        </AppButton>
      </div>

      <!-- Read-only banner: past school year, or a CID Chief / AUH monitor view -->
      <div v-if="isReadOnly"
        class="flex items-start gap-3 rounded-xl border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">
        <LockClosedIcon class="h-4 w-4 mt-0.5 shrink-0 text-warning-500" />
        <span v-if="isMonitorView">
          You're viewing this class record in <strong>read-only monitoring mode</strong>. You can review activity and
          status here, but only the teacher or an administrator can make changes.
        </span>
        <span v-else>
          This class record is from <strong>SY {{ syName }}</strong> and is
          <strong>read-only</strong>. The school year is no longer active.
        </span>
      </div>

      <!-- Quarter tabs -->
      <div class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70">
        <!-- Quarter tab bar -->
        <div class="flex border-b border-slate-100">
          <button v-for="q in [1,2,3,4]" :key="q"
            @click="showFinalGrades = false; activeQuarter = q"
            :class="[
              'px-6 py-3 text-sm font-medium transition-colors border-b-2 -mb-px',
              !showFinalGrades && activeQuarter === q
                ? 'border-indigo-500 text-indigo-600'
                : 'border-transparent text-slate-500 hover:text-slate-700',
            ]">
            Quarter {{ q }}
            <span class="ml-2 inline-flex items-center align-middle"><QuarterStatusChip variant="dot" :state="stateOf(q)" /></span>
          </button>
          <button
            @click="openFinalGrades"
            :disabled="!allQuartersExist"
            :title="!allQuartersExist ? 'All 4 quarters must exist first' : ''"
            :class="[
              'px-6 py-3 text-sm font-medium transition-colors border-b-2 -mb-px',
              showFinalGrades
                ? 'border-indigo-500 text-indigo-600'
                : 'border-transparent text-slate-500 hover:text-slate-700',
              !allQuartersExist ? 'opacity-40 cursor-not-allowed' : '',
            ]">
            Final Grades
          </button>
        </div>

        <template v-if="!showFinalGrades">
        <QuarterApprovalPanel
          v-if="panelQuarter"
          :quarter="panelQuarter"
          :read-only="!isCurrentSY"
          @submit="openSubmit"
          @withdraw="withdrawSubmission"
          @request-unlock="openUnlock('request')"
          @emergency-unlock="openUnlock('emergency')"
          @approve="openApprove"
          @co-sign="openCoSign"
          @return="openReturn"
          @reassign="openReassign" />
        <!-- Quarter export buttons -->
        <div class="flex justify-end gap-1 px-4 pt-2">
          <a :href="route('class-records.quarters.export', { classRecord: classRecord.id, q: activeQuarter })"
            class="inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-indigo-600 px-2 py-1 rounded hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-3.5 w-3.5" /> Excel Q{{ activeQuarter }}
          </a>
          <a :href="route('class-records.quarters.pdf', { classRecord: classRecord.id, q: activeQuarter })"
            target="_blank"
            class="inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-red-600 px-2 py-1 rounded hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-3.5 w-3.5" /> PDF Q{{ activeQuarter }}
          </a>
          <template v-if="!isMonitorView">
            <span v-if="csvExportBlockedReason" :title="csvExportBlockedReason"
              class="inline-flex items-center gap-1.5 text-xs text-slate-300 px-2 py-1 cursor-not-allowed">
              <ArrowDownTrayIcon class="h-3.5 w-3.5" /> CSV Q{{ activeQuarter }}
            </span>
            <a v-else :href="route('class-records.quarters.export-csv', { classRecord: classRecord.id, q: activeQuarter })"
              title="CSV for the PSHS system"
              class="inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-indigo-600 px-2 py-1 rounded hover:bg-slate-50">
              <ArrowDownTrayIcon class="h-3.5 w-3.5" /> CSV Q{{ activeQuarter }}
            </a>
          </template>
          <button type="button" @click="printQuarter"
            class="inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-slate-800 px-2 py-1 rounded hover:bg-slate-50">
            <PrinterIcon class="h-3.5 w-3.5" /> Print Q{{ activeQuarter }}
          </button>
        </div>

        <div class="px-4 pt-1">
        <AppTabs :tabs="subTabs" v-model="activeSubTab">

        <!-- ── Live Quiz sub-tab ─────────────────────────────────────────── -->
        <div v-if="activeSubTab === 'quiz'" class="p-5">
          <div v-if="!isCurrentSY" class="bg-warning-50 border border-warning-100 text-warning-700 text-sm rounded-lg px-4 py-3 mb-4">
            This class record is from a past school year — quizzes can't be hosted for locked records.
          </div>
          <template v-else>
            <div class="flex justify-end mb-3">
              <AppButton as="a" size="sm"
                :href="route('quiz.create', { source_type: 'class_record', source_id: classRecord.id })">
                <PlusIcon class="w-4 h-4" /> New Quiz
              </AppButton>
            </div>
            <div v-if="quizzes.length === 0" class="text-center py-10 text-sm text-slate-400">
              No quizzes yet — create one to run a live review game with this class.
            </div>
            <div v-else class="bg-white rounded-xl border border-slate-200 divide-y divide-slate-100">
              <div v-for="q in quizzes" :key="q.id" class="flex items-center justify-between px-4 py-3">
                <div>
                  <p class="text-sm font-medium text-slate-700">{{ q.title }}</p>
                  <span class="text-xs text-slate-400 capitalize">{{ q.status }} · {{ q.question_count }} question{{ q.question_count === 1 ? '' : 's' }}</span>
                </div>
                <div class="flex items-center gap-3">
                  <button type="button" class="text-sm text-success-600 hover:underline" @click="hostQuiz(q)">Host</button>
                  <a :href="route('quiz.edit', q.id)" class="text-sm text-indigo-600 hover:underline">Manage</a>
                </div>
              </div>
            </div>
          </template>
        </div>

        <!-- ── Setup sub-tab ─────────────────────────────────────────────── -->
        <div v-if="activeSubTab === 'setup'" class="p-5">

          <!-- Lock / unlock controls -->
          <div class="flex items-center justify-between mb-4">
            <p class="text-xs text-slate-500">
              Configure assessment titles, dates, and max scores for each category.
            </p>
            <div class="flex items-center gap-2">
              <AppButton variant="secondary" size="sm"
                :disabled="!classRecord.section_id"
                :title="!classRecord.section_id ? 'No section linked to this class record' : ''"
                @click="showSectionCalendar = true">
                <CalendarDaysIcon class="h-3.5 w-3.5" /> {{ pendingAssessmentCategories.length ? 'Schedule via Calendar' : 'View Section Calendar' }}
              </AppButton>
              <AppBadge v-if="isLocked && isCurrentSY" color="amber">
                <span class="inline-flex items-center gap-1"><LockClosedIcon class="h-3 w-3" /> Locked</span>
              </AppBadge>
              <AppBadge v-else-if="!isCurrentSY" color="amber">
                <span class="inline-flex items-center gap-1"><LockClosedIcon class="h-3 w-3" /> Past School Year</span>
              </AppBadge>
            </div>
          </div>

          <!-- Per-quarter grading option -->
          <div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2">
            <div class="text-xs text-slate-600">
              <span class="font-semibold text-slate-700">Q{{ activeQuarter }} grading option:</span>
              {{ currentGradingOption?.name ?? '—' }}
              <span class="text-slate-400">· weights total {{ Math.round(currentLeafCategories.reduce((s, c) => s + Number(c.weight || 0), 0) * 100) }}%</span>
            </div>
            <AppButton v-if="!isLocked && !isReadOnly" variant="secondary" size="sm"
              :disabled="currentHasPlottedAssessments"
              :title="currentHasPlottedAssessments ? 'Clear this quarter\'s assessments before changing its grading option' : ''"
              @click="openQuarterOptionModal">
              <Cog6ToothIcon class="h-3.5 w-3.5" /> Change Q{{ activeQuarter }} Grading Option
            </AppButton>
          </div>

          <!-- Copy-from banner (shown only when quarter has no assessments yet) -->
          <div v-if="!isLocked && !isReadOnly && !currentHasAssessments && (quartersWithAssessments.length || sameSubjectRecords.length)"
            class="mb-4 flex flex-wrap items-center gap-2 p-3 bg-indigo-50 border border-indigo-100 rounded-lg text-xs">
            <DocumentDuplicateIcon class="h-4 w-4 text-indigo-400 shrink-0" />
            <span class="text-slate-600">No assessments yet. Copy structure from:</span>
            <AppButton v-for="q in quartersWithAssessments" :key="q.quarter"
              size="sm" :disabled="copyingFrom" @click="copyFromQuarter(q.quarter)">
              {{ copyingFrom ? 'Copying…' : `Q${q.quarter}` }}
            </AppButton>
            <AppButton v-if="sameSubjectRecords.length"
              variant="secondary" size="sm" :disabled="copyingFrom" @click="showCopyFromRecordModal = true">
              Another section…
            </AppButton>
          </div>

          <!-- Apply-to-sections banner (shown once this quarter has assessments) -->
          <div v-if="!isLocked && !isReadOnly && currentHasAssessments && sameSubjectRecords.length"
            class="mb-4 flex flex-wrap items-center gap-2 p-3 bg-indigo-50 border border-indigo-100 rounded-lg text-xs">
            <DocumentDuplicateIcon class="h-4 w-4 text-indigo-400 shrink-0" />
            <span class="text-slate-600">Teach other sections of {{ classRecord.subject_name }}?</span>
            <AppButton variant="secondary" size="sm" :disabled="setupDirty"
              :title="setupDirty ? 'Save Setup before applying it to other sections.' : ''"
              @click="openApplyToSectionsModal">
              Apply This Setup to Other Sections…
            </AppButton>
            <span v-if="setupDirty" class="text-amber-600">Save Setup first to include your latest changes.</span>
          </div>

          <!-- WAT plotting rules reminder -->
          <div v-if="!isLocked && !isReadOnly"
            class="mb-4 bg-slate-50 border border-slate-100 text-slate-500 rounded-lg px-3 py-2 text-[11px]">
            <span class="font-semibold text-slate-600">WAT rules:</span>
            plot assessments no later than the Wednesday before their week (same-week plotting is not allowed)
            · max {{ WAT.dailyGraded }} graded ({{ WAT.dailyMajor }} major) per section per day
            · max {{ WAT.weeklyGraded }} graded ({{ WAT.weeklyMajor }} major) per section per week.
            <template v-if="scheduledDays.length">
              <br><span class="font-semibold text-slate-600">Class meets:</span>
              {{ meetingDaysLabel }}<span v-if="!isAdmin"> — other days are disabled in the date picker.</span>
            </template>
          </div>

          <!-- Errors -->
          <div v-if="setupErrors.length"
            class="mb-4 bg-danger-50 border border-danger-100 text-danger-700 rounded-lg px-4 py-3 text-xs space-y-1">
            <p v-for="e in setupErrors" :key="e">{{ e }}</p>
          </div>

          <!-- Category groups -->
          <div class="space-y-6">
            <div v-for="cat in currentLeafCategories" :key="cat.id">
              <div class="flex items-center gap-2 mb-2">
                <span class="inline-flex items-center px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700 text-xs font-bold">
                  {{ cat.code }}
                </span>
                <span class="text-sm font-semibold text-slate-700">{{ cat.display_name }}</span>
                <span class="text-xs text-slate-400">({{ Math.round(cat.weight * 100) }}%)</span>
              </div>

              <div class="overflow-x-auto rounded-lg border border-slate-100">
                <table class="min-w-full text-sm">
                  <thead class="bg-slate-50/80">
                    <tr>
                      <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 w-16">#</th>
                      <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500">Title / Description <span class="text-danger-500">*</span></th>
                      <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 w-32">{{ isSetupComplianceMode ? 'Scoring' : 'Category' }}</th>
                      <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 min-w-56">Activity Dates <span class="text-danger-500">*</span></th>
                      <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 w-28">
                        <template v-if="isSetupComplianceMode">Compliance</template>
                        <template v-else>Max Score <span class="text-slate-400">(graded only)</span></template>
                      </th>
                      <th v-if="!isLocked && !isReadOnly && canEditCategory(cat)" class="px-2 py-2 w-8"></th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-slate-100">
                    <tr v-for="(row, rIdx) in assessmentDraft[cat.id]" :key="rIdx"
                      class="hover:bg-slate-50/40">
                      <td class="px-4 py-2 text-xs font-bold text-slate-500 whitespace-nowrap">
                        {{ cat.code }}{{ assessmentDisplayNumber(cat, row) }}
                      </td>
                      <td class="px-4 py-2">
                        <input v-model="row.title" type="text"
                          :disabled="isLocked || isReadOnly || !canEditCategory(cat)"
                          :placeholder="`${cat.code}${assessmentDisplayNumber(cat, row)} title…`"
                          class="w-full rounded border border-slate-200 px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-indigo-400 disabled:bg-slate-50 disabled:text-slate-400" />
                      </td>
                      <td class="px-4 py-2">
                        <span v-if="isSetupComplianceMode" class="text-xs italic text-slate-400">Checkbox item</span>
                        <select v-else v-model="row.is_graded"
                          :disabled="isLocked || isReadOnly || !canEditCategory(cat)"
                          @change="onAssessmentGradingChange(row)"
                          class="w-full rounded border border-slate-200 px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-indigo-400 disabled:bg-slate-50 disabled:text-slate-400">
                          <option :value="true">Graded</option>
                          <option :value="false">Non-graded</option>
                        </select>
                        <span v-if="isMajorRow(row)" class="inline-block mt-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 text-[10px] font-semibold uppercase tracking-wide">Major</span>
                      </td>
                      <td class="px-4 py-2">
                        <div v-if="row.activity_dates?.length" class="mb-1.5 flex flex-wrap gap-1">
                          <span v-for="(date, dateIndex) in row.activity_dates" :key="date"
                            :class="['inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px]',
                              isWatLocked(date) ? 'border-slate-200 bg-slate-100 text-slate-500' : 'border-indigo-100 bg-indigo-50 text-indigo-700']"
                            :title="isWatLocked(date) ? WAT_LOCK_REASON : undefined">
                            <LockClosedIcon v-if="isWatLocked(date)" class="h-3 w-3 text-slate-400" />
                            {{ date }}
                            <span v-if="dateIndex === 0" class="text-[9px] font-semibold uppercase text-indigo-400">Primary</span>
                            <button v-if="!isLocked && !isReadOnly && canEditCategory(cat)" type="button"
                              class="text-indigo-400 hover:text-red-500" title="Remove this date"
                              @click="removeActivityDate(row, date)">
                              <XMarkIcon class="h-3 w-3" />
                            </button>
                          </span>
                        </div>
                        <AppDatePicker v-model="row._dateInput"
                          :disabled="isLocked || isReadOnly || !canEditCategory(cat)"
                          :disabled-weekdays="disabledWeekdaysForCategory(cat)"
                          @change="onDateChange(row)" />
                        <p class="mt-1 text-[10px] text-slate-400">Choose another date to add it to the same assessment.</p>
                        <p v-if="row._dateWarning" class="text-red-500 text-[11px] mt-1">{{ row._dateWarning }}</p>
                      </td>
                      <td class="px-4 py-2">
                        <span v-if="isSetupComplianceMode" class="text-xs italic text-slate-400">Complied / not complied</span>
                        <input v-else-if="row.is_graded" v-model.number="row.max_score" type="number" min="0.01" step="0.5" @wheel="$event.target.blur()"
                          :disabled="isLocked || isReadOnly || !canEditCategory(cat)"
                          placeholder="e.g. 30"
                          class="w-full rounded border border-slate-200 px-2 py-1 text-sm focus:outline-none focus:ring-1 focus:ring-indigo-400 disabled:bg-slate-50 disabled:text-slate-400" />
                        <span v-else class="text-xs italic text-slate-400">Not applicable</span>
                      </td>
                      <td v-if="!isLocked && !isReadOnly && canEditCategory(cat)" class="px-2 py-2 text-center">
                        <span v-if="row._pendingDeletion"
                          class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 text-[10px] font-semibold uppercase tracking-wide whitespace-nowrap cursor-pointer"
                          title="Awaiting Assistant CID Chief for Academic Affairs approval"
                          @click="removeAssessmentRow(cat.id, rIdx)">
                          <ClockIcon class="h-3 w-3" /> Deletion Requested
                        </span>
                        <AppIconButton v-else-if="row._db_id && row.activity_dates?.length"
                          label="Request deletion (already plotted / announced to students)" variant="danger" size="sm"
                          @click="removeAssessmentRow(cat.id, rIdx)">
                          <ExclamationTriangleIcon class="h-4 w-4" />
                        </AppIconButton>
                        <AppIconButton v-else label="Remove this assessment row" variant="danger" size="sm"
                          @click="removeAssessmentRow(cat.id, rIdx)">
                          <XMarkIcon class="h-4 w-4" />
                        </AppIconButton>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <!-- Add row button per category -->
              <div v-if="!isLocked && !isReadOnly && canEditCategory(cat)" class="mt-1.5">
                <button @click="addAssessmentRow(cat.id)"
                  class="inline-flex items-center gap-1.5 text-indigo-600 hover:text-indigo-700 text-xs font-medium">
                  <PlusIcon class="h-3.5 w-3.5" /> Add {{ cat.code }} Row
                </button>
              </div>
              <p v-else-if="!canEditCategory(cat)" class="text-[11px] text-slate-400 mt-1.5 italic">
                Read-only — this subject is taught by a different teacher on this shared record.
              </p>
            </div>
          </div>

          <!-- Save setup button -->
          <div class="mt-5 flex justify-end">
            <AppButton v-if="!isLocked && !isReadOnly" :loading="savingSetup" @click="saveSetup">
              {{ savingSetup ? 'Saving…' : 'Save Setup' }}
            </AppButton>
          </div>
        </div>

        <!-- ── Scores & Grades sub-tab ───────────────────────────────────── -->
        <div v-if="activeSubTab === 'scores'" class="p-5">
          <ScoreGrid
            ref="scoreGridRef"
            :class-record-id="classRecord.id"
            :quarter-number="activeQuarter"
            :quarter-data="currentQuarterData"
            :grading-option="currentGradingOption"
            :stanine-lookup="stanineLookup"
            :grading-scheme="gradingScheme"
            :previous-grades="{}"
            :is-locked="isLocked || isReadOnly"
            :subject-type="classRecord.subject?.subject_type ?? null"
            :allow-cross-grade="!!classRecord.allow_cross_grade"
            :section-id="classRecord.section_id ?? null"
            :siblings="props.siblings"
            :owned-subject-ids="ownedSubjectIds"
            :is-admin="isAdmin"
            :is-compliance-mode="currentGradingOption?.grading_mode === 'compliance'"
            :compliance-pass-threshold="Number(currentGradingOption?.compliance_pass_threshold ?? 0.75)"
            :compliance-pass-label="currentGradingOption?.compliance_pass_label ?? 'Completed'"
            :compliance-fail-label="currentGradingOption?.compliance_fail_label ?? 'Not Completed'"
            @reload="router.reload({ only: ['classRecord'] })"
          />
        </div>

        <!-- ── Attendance sub-tab ────────────────────────────────────────── -->
        <div v-if="activeSubTab === 'attendance'" class="p-5">
          <AttendanceGrid
            :class-record-id="classRecord.id"
            :quarter-number="activeQuarter"
            :quarter-data="currentQuarterData"
            :is-locked="isLocked || isReadOnly"
            :shared-subjects="sharedSubjects"
            :owned-subject-ids="ownedSubjectIds"
            :is-admin="isAdmin"
          />
        </div>

        <!-- ── Character Rating sub-tab (CIM 4.6 §3.4) ─────────────────── -->
        <div v-if="activeSubTab === 'character'" class="p-5">
          <CharacterRatingGrid
            :key="`${classRecord.id}-${activeQuarter}`"
            :class-record-id="classRecord.id"
            :quarter-number="activeQuarter"
            :read-only="isReadOnly"
          />
        </div>

        <!-- ── ILA sub-tab ───────────────────────────────────────────────── -->
        <div v-if="activeSubTab === 'ila'" class="p-5">
          <IlaGrid
            :class-record-id="classRecord.id"
            :quarter-number="activeQuarter"
            :quarter-data="currentQuarterData"
            :is-locked="isLocked || isReadOnly"
            :leaf-categories="currentLeafCategories"
            @reload="router.reload({ only: ['classRecord'] })"
          />
        </div>

        </AppTabs>
        </div>
        </template>

        <!-- ── Final Grades tab ──────────────────────────────────────────── -->
        <div v-if="showFinalGrades" class="p-5">

          <!-- Annual grades are only final once every quarter is approved -->
          <div v-if="unapprovedQuarters.length"
            class="mb-4 rounded-lg border border-warning-200 bg-warning-50 px-4 py-3 text-sm text-warning-700">
            <p class="font-medium">These annual grades are provisional.</p>
            <p class="mt-0.5">
              {{ unapprovedQuarters.map(n => `Q${n} (${QUARTER_STATE_LABEL[stateOf(n)] ?? 'not approved'})`).join(', ') }}
              {{ unapprovedQuarters.length === 1 ? 'is' : 'are' }} not approved and locked yet.
            </p>
          </div>

          <!-- Loading -->
          <div v-if="finalGradesLoading"
            class="flex items-center justify-center py-12 text-slate-400 text-sm">
            Loading final grades…
          </div>

          <!-- Error / not-ready message -->
          <div v-else-if="finalGradesError"
            class="flex flex-col items-center gap-3 py-10">
            <div class="rounded-xl border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700 w-full max-w-lg text-center">
              {{ finalGradesError }}
            </div>
            <AppButton variant="secondary" size="sm" @click="loadFinalGrades">Retry</AppButton>
          </div>

          <!-- Table -->
          <template v-else-if="finalGrades.length">
            <p class="text-xs text-slate-500 mb-4">
              <template v-if="finalGradesMode === 'compliance'">
                School-year remark is computed from Q1–Q4 compliance percentages per the grading option's
                configured rule ({{ finalGradesSyRuleLabel }}).
              </template>
              <template v-else-if="finalGradesScheme === 'v2'">
                Grades are cumulative (CIM 4.6): each quarter's Final Grade = ⅔ of that quarter's GE + ⅓ of the previous
                quarter's Final Grade. The annual Final Grade is the Q4 Final Grade.
              </template>
              <template v-else>
                Final annual grade = simple average of Q1–Q4 grade equivalents, rounded to 3 decimal places.
              </template>
            </p>
            <div class="overflow-x-auto rounded-xl border border-slate-100">
              <table class="min-w-full text-sm">
                <thead class="bg-slate-50/80">
                  <tr>
                    <th class="px-3 py-2.5 text-left text-xs font-semibold text-slate-500 w-10">#</th>
                    <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500">Student</th>
                    <template v-if="finalGradesMode === 'compliance'">
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-20">Q1 %</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-20">Q2 %</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-20">Q3 %</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-20">Q4 %</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-24">Average %</th>
                      <th class="px-3 py-2.5 text-left text-xs font-semibold text-slate-500">Remark</th>
                    </template>
                    <template v-else>
                      <!-- V2 is cumulative: each quarter column is that quarter's Final Grade; the annual grade is Q4's -->
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-16">Q1 {{ finalGradesScheme === 'v2' ? 'Final' : 'GE' }}</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-16">Q2 {{ finalGradesScheme === 'v2' ? 'Final' : 'GE' }}</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-16">Q3 {{ finalGradesScheme === 'v2' ? 'Final' : 'GE' }}</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-16">Q4 {{ finalGradesScheme === 'v2' ? 'Final' : 'GE' }}</th>
                      <th class="px-3 py-2.5 text-center text-xs font-semibold text-slate-500 w-20">Final GE</th>
                      <th class="px-3 py-2.5 text-left text-xs font-semibold text-slate-500">Rating</th>
                    </template>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                  <tr v-for="(student, idx) in finalGrades" :key="student.studentId"
                    :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50/40'">
                    <td class="px-3 py-2.5 text-xs text-slate-400 text-center">{{ student.sequenceNumber }}</td>
                    <td class="px-4 py-2.5 text-sm font-medium text-slate-800">
                      {{ student.familyName }}, {{ student.givenName }}
                      <span v-if="student.middleInitial"> {{ student.middleInitial }}.</span>
                    </td>
                    <template v-if="finalGradesMode === 'compliance'">
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtCompliancePct(student.q1Compliance) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtCompliancePct(student.q2Compliance) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtCompliancePct(student.q3Compliance) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtCompliancePct(student.q4Compliance) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono font-bold text-slate-800">{{ fmtCompliancePct(student.averageCompliance) }}</td>
                      <td class="px-3 py-2.5 text-sm font-medium" :class="student.remark === complianceSyPassLabel ? 'text-emerald-600' : 'text-red-600'">
                        {{ student.remark }}
                      </td>
                    </template>
                    <template v-else>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtGE(student.q1GE) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtGE(student.q2GE) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtGE(student.q3GE) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono text-slate-600">{{ fmtGE(student.q4GE) }}</td>
                      <td class="px-3 py-2.5 text-center font-mono font-bold text-slate-800">{{ fmtGE(student.finalGE) }}</td>
                      <td class="px-3 py-2.5 text-sm" :class="adjectivalColor(student.adjectival)">{{ student.adjectival }}</td>
                    </template>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>

          <!-- Empty fallback -->
          <div v-else class="flex flex-col items-center justify-center py-12 text-slate-400 text-sm gap-2">
            <p>No student data found. Ensure all 4 quarters have scores entered.</p>
            <AppButton variant="secondary" size="sm" @click="loadFinalGrades">Retry</AppButton>
          </div>
        </div>
      </div>
    </div>
  </AdminLayout>

  <!-- Copy-from-record modal -->
  <AppModal :show="showCopyFromRecordModal" title="Copy from Another Section"
    subtitle="Select a class record with the same subject to copy its assessment structure."
    size="md" @close="showCopyFromRecordModal = false">
    <div class="space-y-3">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Source Class Record</label>
        <select v-model="copyFromRecordId"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option :value="null" disabled>Select section…</option>
          <option v-for="r in sameSubjectRecords" :key="r.id" :value="r.id">
            {{ r.year_level_section }} ({{ r.school_year }})
          </option>
        </select>
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Copy from Quarter</label>
        <select v-model="copyFromRecordQ"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option v-for="n in 4" :key="n" :value="n">Quarter {{ n }}</option>
        </select>
      </div>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="showCopyFromRecordModal = false">Cancel</AppButton>
      <AppButton :loading="copyingFromRecord" :disabled="!copyFromRecordId || copyingFromRecord" @click="copyFromRecord">
        {{ copyingFromRecord ? 'Copying…' : 'Copy Assessments' }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Request deletion modal -->
  <AppModal :show="showRequestDeletionModal" title="Request Assessment Deletion"
    subtitle="This assessment is already plotted and announced to students — it can only be removed once the Assistant CID Chief for Academic Affairs approves. State your reason below."
    size="md" @close="showRequestDeletionModal = false">
    <div class="space-y-3">
      <p v-if="requestDeletionRow" class="text-sm text-slate-600">
        <strong>{{ requestDeletionRow.title || 'Untitled assessment' }}</strong>
        — {{ requestDeletionDate || requestDeletionRow.activity_dates?.join(', ') }}
      </p>
      <p v-if="requestDeletionDate" class="mt-1 text-xs text-slate-400">
        Only this implementation date will be removed. The assessment and its scores will remain.
      </p>
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Reason for Deletion <span class="text-danger-500">*</span></label>
        <textarea v-model="requestDeletionReason" rows="3" maxlength="1000"
          placeholder="Why does this assessment need to be removed?"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
      </div>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="showRequestDeletionModal = false">Cancel</AppButton>
      <AppButton :loading="submittingDeletionRequest" :disabled="!requestDeletionReason.trim() || submittingDeletionRequest" @click="submitDeletionRequest">
        {{ submittingDeletionRequest ? 'Submitting…' : 'Submit Request' }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Apply-to-sections modal -->
  <AppModal :show="showApplyToSectionsModal" title="Apply This Setup to Other Sections"
    subtitle="Pushes this quarter's assessments (titles, dates, weights) to the sections you pick — each one is checked against its own grading option and WAT limits; anything ineligible is skipped and reported below."
    size="md" @close="showApplyToSectionsModal = false">
    <div class="space-y-3">
      <div v-if="applyEligibleRecords.length" class="space-y-1.5 max-h-64 overflow-y-auto">
        <label v-for="r in applyEligibleRecords" :key="r.id"
          :class="['flex items-start gap-2 rounded-lg border px-3 py-2 text-sm',
            applyTargetStatus(r).ok ? 'border-slate-200 hover:bg-slate-50 cursor-pointer' : 'border-slate-100 bg-slate-50 cursor-not-allowed opacity-70']">
          <input type="checkbox" :value="r.id" v-model="applyToSectionIds"
            :disabled="!applyTargetStatus(r).ok"
            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
          <span class="min-w-0">
            <span class="block">{{ r.year_level_section }} <span class="text-slate-400">({{ r.school_year }})</span></span>
            <span :class="['block text-[11px]', applyTargetStatus(r).ok ? 'text-emerald-600' : 'text-slate-400']">
              {{ applyTargetStatus(r).reason }}
            </span>
          </span>
        </label>
      </div>
      <p v-else class="text-sm text-slate-400">No other current-school-year sections found for this subject.</p>
      <p v-if="applyPastYearRecords.length" class="text-xs text-slate-400">
        {{ applyPastYearRecords.length }} section(s) from past school years aren't shown — they're read-only.
      </p>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="showApplyToSectionsModal = false">Cancel</AppButton>
      <AppButton :loading="applyingToSections" :disabled="!applyToSectionIds.length || applyingToSections" @click="applyToSections">
        {{ applyingToSections ? 'Applying…' : `Apply to ${applyToSectionIds.length || ''} Section(s)` }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Add co-teacher modal -->
  <AppModal :show="showAddCoTeacherModal" title="Add Co-teacher"
    subtitle="Attach a teacher for another PEHM-group subject on this shared class record."
    size="md" @close="showAddCoTeacherModal = false">
    <div class="space-y-3">
      <div v-if="loadingCoTeacherCandidates" class="flex items-center gap-2 text-sm text-slate-400 py-4">
        <svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
          <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/>
        </svg>
        Loading eligible subjects…
      </div>
      <p v-else-if="!coTeacherCandidates.subjects.length" class="text-sm text-slate-400">
        This subject doesn't support shared class records, or every slot is already covered.
      </p>
      <template v-else>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Subject</label>
          <select v-model="selectedCoTeacherSubjectId"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option :value="null" disabled>Select subject…</option>
            <option v-for="s in coTeacherCandidates.subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Teacher</label>
          <select v-model="selectedCoTeacherUserId"
            :disabled="!selectedCoTeacherSubjectId"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option :value="null" disabled>Select teacher…</option>
            <option v-for="t in coTeacherCandidates.teachers_by_subject[selectedCoTeacherSubjectId] ?? []" :key="t.id" :value="t.id">
              {{ t.name }}
            </option>
          </select>
          <p v-if="selectedCoTeacherSubjectId && !(coTeacherCandidates.teachers_by_subject[selectedCoTeacherSubjectId] ?? []).length"
             class="text-xs text-warning-600 mt-1">
            No teacher is assigned to teach this subject for this section in Faculty Loading yet.
          </p>
        </div>
      </template>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="showAddCoTeacherModal = false">Cancel</AppButton>
      <AppButton :loading="addingCoTeacher" :disabled="!selectedCoTeacherSubjectId || !selectedCoTeacherUserId || addingCoTeacher" @click="submitAddCoTeacher">
        {{ addingCoTeacher ? 'Adding…' : 'Add Co-teacher' }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Change grading option modal -->
  <AppModal :show="showChangeGradingOptionModal" title="Change Grading Option"
    subtitle="Only available before any assessments or scores are entered for this record."
    size="md" @close="showChangeGradingOptionModal = false">
    <div class="space-y-3">
      <select v-model="changeGradingOptionId"
        class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <option v-for="opt in gradingOptions" :key="opt.id" :value="opt.id">
          {{ opt.name }}{{ opt.owner_designation ? ` (${opt.owner_designation.name.replace(/^Academic Unit Head\s*-\s*/i, '')})` : '' }}
        </option>
      </select>
      <GradingOptionDetails :option="changeGradingOptionSelected" />
      <p v-if="changeGradingOptionError" class="text-xs text-red-500">{{ changeGradingOptionError }}</p>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="showChangeGradingOptionModal = false">Cancel</AppButton>
      <AppButton :loading="changingGradingOption"
        :disabled="!changeGradingOptionId || changeGradingOptionId === classRecord.grading_option_id"
        @click="saveGradingOptionChange">
        {{ changingGradingOption ? 'Saving…' : 'Save Change' }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Per-quarter grading option modal -->
  <AppModal :show="showQuarterOptionModal" :title="`Change Q${activeQuarter} Grading Option`"
    subtitle="Only options applicable to this quarter are shown. Available before this quarter has any assessments."
    size="md" @close="showQuarterOptionModal = false">
    <div class="space-y-3">
      <select v-model="quarterOptionId"
        class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <option v-for="opt in applicableGradingOptions" :key="opt.id" :value="opt.id">
          {{ opt.name }}{{ opt.owner_designation ? ` (${opt.owner_designation.name.replace(/^Academic Unit Head\s*-\s*/i, '')})` : '' }}
        </option>
      </select>
      <GradingOptionDetails :option="quarterOptionSelected" />
      <label v-if="activeQuarter < 4" class="flex items-start gap-2 text-xs text-slate-600">
        <input type="checkbox" v-model="applyToRemainingQuarters" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        <span>Also apply to Q{{ activeQuarter + 1 }}–Q4, skipping any that already have assessments, are locked, or don't accept this option.</span>
      </label>
      <p v-if="quarterOptionError" class="text-xs text-red-500">{{ quarterOptionError }}</p>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="showQuarterOptionModal = false">Cancel</AppButton>
      <AppButton :loading="savingQuarterOption" :disabled="!quarterOptionId || savingQuarterOption" @click="saveQuarterOption">
        {{ savingQuarterOption ? 'Saving…' : 'Save Change' }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Approve & sign (approver) -->
  <DigitalSignaturePin
    :show="approvePin.show"
    :has-pin="panel.has_pin"
    :loading="approvePin.loading"
    :server-error="approvePin.error"
    :signature-uri="panel.signature_uri"
    confirm-label="Sign and approve"
    @confirm="confirmApprove"
    @cancel="approvePin.show = false"
  />

  <!-- Co-sign as a teacher on a shared record -->
  <DigitalSignaturePin
    :show="cosignPin.show"
    :has-pin="panel.has_pin"
    :loading="cosignPin.loading"
    :server-error="cosignPin.error"
    :signature-uri="panel.signature_uri"
    confirm-label="Sign as teacher"
    @confirm="confirmCoSign"
    @cancel="cosignPin.show = false"
  />

  <SubmitQuarterModal
    :show="showSubmitModal"
    :quarter="activeQuarter"
    :stats="panelQuarter?.stats ?? {}"
    :has-pin="panel.has_pin"
    :busy="approval.busy.value"
    :error="approval.error.value"
    :can-bypass="isAdmin"
    @close="showSubmitModal = false"
    @confirm="confirmSubmit" />

  <UnlockRequestModal
    :show="showUnlockModal"
    :quarter="activeQuarter"
    :also-reopens="alsoReopens"
    :mode="unlockMode"
    :has-pin="panel.has_pin"
    :busy="approval.busy.value"
    :error="approval.error.value"
    @close="showUnlockModal = false"
    @confirm="confirmUnlock" />

  <ReassignApproverModal
    :show="showReassignModal"
    :stage="panelQuarter?.reassign_stage ?? 'auh'"
    :candidates="panelQuarter?.reassign_candidates ?? []"
    :busy="approval.busy.value"
    :error="approval.error.value"
    @close="showReassignModal = false"
    @confirm="confirmReassign" />

  <ReturnReasonModal
    :show="showReturnModal"
    :busy="approval.busy.value"
    :error="approval.error.value"
    @close="showReturnModal = false"
    @confirm="confirmReturn" />

  <!-- Section assessment calendar -->
  <SectionAssessmentCalendar
    :show="showSectionCalendar"
    :section-label="classRecord.year_level_section"
    :days="calendarDaysWithPending"
    :editable="pendingAssessmentCategories.length > 0"
    :pending-rows="pendingAssessmentCategories"
    :same-subject-records="applyEligibleRecords"
    :disabled-dates="calendarCellFeasibility"
    :is-compliance-mode="isSetupComplianceMode"
    @close="showSectionCalendar = false"
    @schedule="onCalendarSchedule"
    @clear-pending="onCalendarClearPending"
  />
</template>
