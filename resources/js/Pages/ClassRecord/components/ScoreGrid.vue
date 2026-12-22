<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { useStudentSortMode, sexRankDiff } from '@/Composables/useStudentSort'
import axios from 'axios'
import Swal from 'sweetalert2'
import {
  computeStudentGrade,
  fmtGE,
  computeStudentCompliance,
  adjectivalColor,
} from '@/Utils/ClassRecord/gradeUtils.js'
import ManageStudentsModal from './ManageStudentsModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { sessionExpired } from '@/Composables/useSession.js'
import { LockClosedIcon, UsersIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'


const props = defineProps({
  classRecordId:   { type: Number,  required: true },
  quarterNumber:   { type: Number,  required: true },    // 1–4
  quarterData:     { type: Object,  default: null },     // { id, is_locked, assessments, students }
  gradingOption:   { type: Object,  required: true },    // { categories: [...] }
  stanineLookup:   { type: Array,   required: true },
  previousGrades:  { type: Object,  default: () => ({}) }, // { studentId: runningGrade }
  // 'v2' = CIM 4.6 Rev 2 cumulative grading (SY 2026-2027+); 'legacy' = stanine GE + 2dp running grade.
  gradingScheme:   { type: String,  default: 'legacy' },
  isLocked:        { type: Boolean, default: false },
  subjectType:     { type: String,  default: null },
  allowCrossGrade: { type: Boolean, default: false },
  sectionId:       { type: Number,  default: null },
  siblings:        { type: Array,   default: () => [] },
  // On a shared (e.g. PEHM) record, the subject_id(s) the CURRENT user owns —
  // null/empty means "not a shared record" or "admin/monitor with no owned
  // subject", both of which fall through to normal (every category editable,
  // subject to isLocked) since categories with no subject_id are unscoped.
  ownedSubjectIds: { type: Array,   default: () => [] },
  isAdmin:         { type: Boolean, default: false },
  // True when this record's grading option is compliance-mode (e.g. Values
  // Education) — the score grid renders checkboxes instead of number inputs
  // and the summary columns show Compliance %/Remarks instead of GE/Adjectival.
  isComplianceMode: { type: Boolean, default: false },
  compliancePassThreshold: { type: Number, default: 0.75 },
  compliancePassLabel:     { type: String, default: 'Completed' },
  complianceFailLabel:     { type: String, default: 'Not Completed' },
})

const emit = defineEmits(['reload'])

// ── Derived data ──────────────────────────────────────────────────────────────

const categories = computed(() => {
  const cats = [...(props.gradingOption?.categories ?? [])]
  const parentIds = new Set(cats.map(c => c.parent_id).filter(Boolean))
  const byId = Object.fromEntries(cats.map(c => [c.id, c]))
  return cats
    .filter(c => !parentIds.has(c.id)) // leaves carry weight + assessments
    .map(c => ({
      ...c,
      displayName: c.parent_id && byId[c.parent_id] ? `${byId[c.parent_id].name} · ${c.name}` : c.name,
    }))
    .sort((a, b) => a.sort_order - b.sort_order)
})

/**
 * Can the current user edit scores under this category? A category with no
 * subject_id (the normal, non-shared case) is always editable (subject to
 * isLocked/read-only elsewhere) — this only restricts leaves that ARE
 * subject-tagged on a shared PEHM record, to whichever teacher owns that
 * subject. Admins always pass.
 */
function canEditCategory(cat) {
  if (props.isAdmin) return true
  if (!cat.subject_id) return true
  return props.ownedSubjectIds.includes(cat.subject_id)
}

const studentSortMode = useStudentSortMode('alpha')

const students = computed(() =>
  [...(props.quarterData?.students ?? [])].sort((a, b) =>
    sexRankDiff(studentSortMode.value, a, b)
    || (a.sequence_number - b.sequence_number)
    || String(a.family_name).localeCompare(String(b.family_name))
    || String(a.given_name).localeCompare(String(b.given_name))
    || (a.id - b.id)
  )
)

function earliestAssessmentDate(assessment) {
  const dates = assessment.activity_dates?.length
    ? assessment.activity_dates
    : [assessment.activity_date].filter(Boolean)
  return [...dates].sort()[0] ?? '9999-12-31'
}

function compareAssessmentsByDate(a, b) {
  return earliestAssessmentDate(a).localeCompare(earliestAssessmentDate(b))
    || Number(a.assessment_number) - Number(b.assessment_number)
    || Number(a.id) - Number(b.id)
}

// Assessments grouped by category
const assessmentsByCategory = computed(() => {
  const map = {}
  for (const cat of categories.value) {
    map[cat.id] = (props.quarterData?.assessments ?? [])
      .filter(a => a.grading_category_id === cat.id && a.is_graded !== false)
      .sort(compareAssessmentsByDate)
  }
  return map
})

// Exam categories' number is policy identity (Long Test 1/2 — see
// WatRuleService::deriveType()), not a sequencing convenience — see the
// matching note in Show.vue's assessmentDisplayNumber(). Their column always
// shows the real stored assessment_number regardless of date order.
const EXAM_CATEGORY_CODES = ['QE', 'SE', 'PE']

function assessmentDisplayNumber(cat, assessment) {
  if (EXAM_CATEGORY_CODES.includes(cat.code)) return assessment.assessment_number

  const idx = (assessmentsByCategory.value[cat.id] ?? []).indexOf(assessment)
  return idx === -1 ? assessment.assessment_number : idx + 1
}

// Flat list of assessments in display order
const allAssessments = computed(() =>
  categories.value.flatMap(cat => assessmentsByCategory.value[cat.id] ?? [])
)

// ── Local score state ─────────────────────────────────────────────────────────

const scores  = ref({})   // { `${studentId}_${assessmentId}`: number|null }
const loading = ref(true)
const saveStatus = ref('idle')  // 'idle' | 'saving' | 'saved' | 'error'
const saveError  = ref(null)    // persistent human-readable message, or null
let   saveTimer  = null
let   retryTimer = null
let   inFlight   = false
const retryCount = ref(0)
const dirtyKeys  = ref(new Set())

// ── Unsaved-draft persistence (localStorage) ──────────────────────────────────
// A safety net for the window between a keystroke and the debounced save
// actually landing: if the tab is closed, the network drops, or the session
// expires before that happens, the pending edits would otherwise vanish
// silently. Every dirty score is mirrored here and only cleared once the
// server has actually confirmed it.

function draftStorageKey() {
  return `crScoreDraft:${props.classRecordId}:${props.quarterNumber}`
}

function loadDraftFromStorage() {
  try {
    const raw = localStorage.getItem(draftStorageKey())
    return raw ? JSON.parse(raw) : null
  } catch {
    return null
  }
}

function persistDraftToStorage() {
  try {
    if (!dirtyKeys.value.size) {
      localStorage.removeItem(draftStorageKey())
      return
    }
    const draft = {}
    for (const key of dirtyKeys.value) draft[key] = scores.value[key] ?? null
    localStorage.setItem(draftStorageKey(), JSON.stringify(draft))
  } catch {
    // best-effort only — localStorage may be unavailable/full
  }
}

async function loadScores() {
  if (!props.quarterData) return
  loading.value = true
  try {
    const { data } = await axios.get(
      route('class-records.scores.index', { classRecord: props.classRecordId, q: props.quarterNumber })
    )
    // data is { "studentId_assessmentId": score }
    scores.value = {}
    for (const [key, val] of Object.entries(data)) {
      scores.value[key] = val !== null ? Number(val) : null
    }

    // Restore any unsaved draft left behind by a lost connection, an expired
    // session, or a tab close that happened before the debounced save fired.
    const draft = loadDraftFromStorage()
    // Ignore keys for assessments/students no longer in this quarter — otherwise a
    // stale id makes every save fail and the draft can never clear.
    const liveAssessments = new Set((props.quarterData?.assessments ?? []).map(a => a.id))
    const liveStudents = new Set((props.quarterData?.students ?? []).map(st => st.id))
    const draftKeys = draft
      ? Object.keys(draft).filter(key => {
          const [studentId, assessmentId] = key.split('_').map(Number)
          return liveStudents.has(studentId) && liveAssessments.has(assessmentId)
        })
      : []
    if (draft && draftKeys.length !== Object.keys(draft).length) {
      try {
        if (draftKeys.length) localStorage.setItem(draftStorageKey(), JSON.stringify(Object.fromEntries(draftKeys.map(k => [k, draft[k]]))))
        else localStorage.removeItem(draftStorageKey())
      } catch { /* best-effort */ }
    }
    if (draftKeys.length) {
      for (const key of draftKeys) {
        scores.value[key] = draft[key]
        dirtyKeys.value.add(key)
      }
      Swal.fire({
        toast: true, position: 'top-end', icon: 'info', showConfirmButton: false, timer: 3500,
        title: `Restored ${draftKeys.length} unsaved score(s) — re-saving now…`,
      })
      flushSave()
    }
  } catch (err) {
    console.error('Failed to load scores', err)
  } finally {
    loading.value = false
  }
}

onMounted(loadScores)
watch(() => props.quarterData?.id, loadScores)

// The previous quarter's Final Grade per student (the ⅓ term for Q2–Q4), taken from the
// server's cumulative computation so the grid can never drift from the PDF/Excel export.
const previousFinals = ref({}) // { quarter-student row id: previous Final Grade }

async function loadPreviousFinals() {
  previousFinals.value = {}
  if (props.quarterNumber <= 1 || props.isComplianceMode || !props.quarterData) return
  try {
    const { data } = await axios.get(
      route('class-records.quarters.grades', { classRecord: props.classRecordId, q: props.quarterNumber - 1 })
    )
    const byMaster = {}
    for (const s of data.students ?? []) {
      if (s.masterStudentId != null && s.runningGrade != null) byMaster[s.masterStudentId] = Number(s.runningGrade)
    }
    const map = {}
    for (const st of students.value) {
      if (st.student_id != null && byMaster[st.student_id] != null) map[st.id] = byMaster[st.student_id]
    }
    previousFinals.value = map
  } catch (err) {
    console.error('Failed to load previous quarter grades', err)
  }
}

onMounted(loadPreviousFinals)
watch(() => [props.quarterData?.id, props.quarterNumber], loadPreviousFinals)

function scoreKey(studentId, assessmentId) {
  return `${studentId}_${assessmentId}`
}

function getScore(studentId, assessmentId) {
  const key = scoreKey(studentId, assessmentId)
  return scores.value[key] ?? null
}

function setScore(studentId, assessmentId, val) {
  const key = scoreKey(studentId, assessmentId)
  const parsed = val === '' || val === null || val === undefined ? null : Number(val)
  scores.value[key] = parsed
  dirtyKeys.value.add(key)
  persistDraftToStorage()
  scheduleSave()
}

// ── Debounced auto-save ───────────────────────────────────────────────────────

function scheduleSave() {
  clearTimeout(saveTimer)
  clearTimeout(retryTimer)
  saveStatus.value = 'idle'
  saveError.value  = null
  retryCount.value = 0
  saveTimer = setTimeout(flushSave, 1500)
}

async function flushSave() {
  clearTimeout(saveTimer)
  if (inFlight || !dirtyKeys.value.size || props.isLocked) return

  inFlight = true
  saveStatus.value = 'saving'
  const keysToSave = [...dirtyKeys.value]
  // Snapshot exactly what's being sent, so a key edited again while this
  // request is in flight doesn't get incorrectly marked as saved.
  const sentValues = Object.fromEntries(keysToSave.map(key => [key, scores.value[key]]))

  const payload = keysToSave.map(key => {
    const [studentId, assessmentId] = key.split('_').map(Number)
    return { student_id: studentId, assessment_id: assessmentId, score: sentValues[key] }
  })

  try {
    await axios.post(
      route('class-records.scores.upsert', { classRecord: props.classRecordId, q: props.quarterNumber }),
      { scores: payload }
    )
    for (const key of keysToSave) {
      if (scores.value[key] === sentValues[key]) dirtyKeys.value.delete(key)
    }
    persistDraftToStorage()
    retryCount.value = 0
    saveError.value  = null
    saveStatus.value = 'saved'
    setTimeout(() => { if (saveStatus.value === 'saved') saveStatus.value = 'idle' }, 3000)
  } catch (err) {
    console.error('Auto-save failed', err)
    persistDraftToStorage() // dirty keys were never removed on failure — still tracked

    if (err.response?.status === 419 || err.response?.status === 401) {
      saveStatus.value = 'error'
      saveError.value  = 'Your session expired before these changes could be saved. Reload to log back in — your unsaved scores will be restored and re-saved automatically.'
      sessionExpired.value = true
      return
    }

    saveStatus.value = 'error'

    // A 4xx (locked quarter, no edit access, past school year, invalid score…) is a
    // decision by the server and will not succeed on retry — say why instead of looping.
    const status = err.response?.status
    if (status >= 400 && status < 500 && status !== 408 && status !== 429) {
      const data = err.response.data
      const reason = (data?.errors && Object.values(data.errors).flat()[0]) || data?.message
      saveError.value = `${keysToSave.length} score(s) could not be saved: ${reason || `the server refused the request (HTTP ${status})`}. Your entries are kept on this device.`
      retryCount.value = 4 // shows "Retry now" once the cause is fixed
      return
    }

    retryCount.value += 1
    if (retryCount.value <= 3) {
      saveError.value = `Save failed — retrying (attempt ${retryCount.value} of 3)…`
      clearTimeout(retryTimer)
      retryTimer = setTimeout(flushSave, retryCount.value * 5000)
    } else {
      saveError.value = `${keysToSave.length} score(s) could not be saved after several attempts.`
    }
  } finally {
    inFlight = false
  }
}

function retryNow() {
  retryCount.value = 0
  clearTimeout(retryTimer)
  flushSave()
}

// ── Flush on navigation away / tab close ──────────────────────────────────────
// The Scores sub-tab is torn down via v-if the instant the teacher switches
// quarters or sub-tabs — any edit still sitting in the 1.5s debounce window
// would otherwise be silently dropped instead of sent.

onBeforeUnmount(() => {
  clearTimeout(saveTimer)
  clearTimeout(retryTimer)
  if (dirtyKeys.value.size) flushSave()
})

function handleBeforeUnload(e) {
  if (!dirtyKeys.value.size) return
  e.preventDefault()
  e.returnValue = ''
}
onMounted(() => window.addEventListener('beforeunload', handleBeforeUnload))
onBeforeUnmount(() => window.removeEventListener('beforeunload', handleBeforeUnload))

// ── Computed grades ───────────────────────────────────────────────────────────

const computedGrades = computed(() => {
  const result = {}
  const catsForComputation = categories.value.map(cat => ({
    id:          cat.id,
    code:        cat.code,
    weight:      Number(cat.weight),
    assessments: (assessmentsByCategory.value[cat.id] ?? []).map(a => ({
      id:       a.id,
      maxScore: Number(a.max_score),
    })),
  }))

  for (const student of students.value) {
    const sid      = student.id
    const scoreMap = {}
    for (const a of allAssessments.value) {
      scoreMap[a.id] = getScore(sid, a.id)
    }

    if (props.isComplianceMode) {
      result[sid] = computeStudentCompliance(
        catsForComputation,
        scoreMap,
        props.compliancePassThreshold,
        props.compliancePassLabel,
        props.complianceFailLabel,
      )
      continue
    }

    const prevGrade = props.previousGrades[sid] ?? previousFinals.value[sid] ?? null
    result[sid] = computeStudentGrade(
      catsForComputation,
      scoreMap,
      props.stanineLookup,
      prevGrade,
      props.quarterNumber,
      props.gradingScheme,
    )
  }
  return result
})

// Class statistics (GE scale: lower = better, 1.000 = Excellent, 5.000 = Failed)
// Not applicable in compliance mode — there is no GE/adjectival to average.
const classStats = computed(() => {
  if (props.isComplianceMode) return null
  const grades = students.value.map(s => computedGrades.value[s.id]).filter(Boolean)
  if (!grades.length) return null

  const twPcts = grades.map(g => g.twPct * 100)
  const ges    = grades.map(g => g.gradeEquivalent)
  const adjCounts = {}
  for (const g of grades) {
    adjCounts[g.adjectivalEquivalent] = (adjCounts[g.adjectivalEquivalent] ?? 0) + 1
  }
  const avgGE = ges.reduce((s, v) => s + v, 0) / ges.length
  return {
    count:   grades.length,
    avg:     twPcts.reduce((s, v) => s + v, 0) / twPcts.length,
    avgGE,
    bestGE:  Math.min(...ges),   // lowest GE = best performance
    worstGE: Math.max(...ges),   // highest GE = weakest performance
    adjCounts,
  }
})

// At-risk students (by quarter grade this quarter) — not applicable in
// compliance mode, which has no adjectival/failed concept at the category level.
const atRiskCounts = computed(() => {
  const failed = [], conditional = [], fair = []
  if (props.isComplianceMode) return { failed, conditional, fair }
  for (const student of students.value) {
    const grade = computedGrades.value[student.id]
    if (!grade) continue
    const adj = (grade.adjectivalEquivalent ?? '').toLowerCase()
    if (adj === 'failed') failed.push(student)
    else if (adj.includes('condition')) conditional.push(student)
    else if (adj === 'fair') fair.push(student)
  }
  return { failed, conditional, fair }
})

function rowBg(studentId, isEven) {
  const grade = computedGrades.value[studentId]
  if (props.isComplianceMode) {
    return grade && grade.passed === false ? 'bg-red-50' : (isEven ? 'bg-white' : 'bg-slate-50/40')
  }
  const adj = (grade?.adjectivalEquivalent ?? '').toLowerCase()
  if (adj === 'failed') return 'bg-red-50'
  if (adj.includes('condition')) return 'bg-orange-50'
  if (adj === 'fair') return 'bg-amber-50'
  return isEven ? 'bg-white' : 'bg-slate-50/40'
}

// Frozen (sticky) cells must be fully opaque or scrolled score cells show through
// them, so the striped row uses the solid equivalent of slate-50/40 over white.
function stickyBg(studentId, isEven) {
  const bg = rowBg(studentId, isEven)
  return bg === 'bg-slate-50/40' ? 'bg-[#fdfdfe] night:bg-slate-50' : bg
}

// ── Keyboard navigation ───────────────────────────────────────────────────────

const inputRefs = ref({})

function setRef(studentId, assessmentId, el) {
  if (el) inputRefs.value[scoreKey(studentId, assessmentId)] = el
}

function onKeydown(e, studentIdx, assessmentIdx) {
  if (e.key === 'Enter') {
    e.preventDefault()
    const nextStudent = students.value[studentIdx + 1]
    if (nextStudent) {
      const assessment = allAssessments.value[assessmentIdx]
      const el = inputRefs.value[scoreKey(nextStudent.id, assessment.id)]
      el?.focus()
    }
  }
  // Tab is handled by browser naturally
}

// Called by the record page before a quarter is submitted: write any unsaved scores now.
// Resolves false when something could not be saved, so the submission is held back.
async function flushPendingScores() {
  await flushSave()
  return dirtyKeys.value.size === 0
}
defineExpose({ flushPendingScores })

// ── Student management modal ──────────────────────────────────────────────────

const showStudentsModal = ref(false)

function onStudentsSaved() {
  emit('reload')
  loadScores()
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function scoreOutOfRange(studentId, assessment) {
  const val = getScore(studentId, assessment.id)
  if (val === null) return false
  return val < 0 || val > Number(assessment.max_score)
}

const showRunning = computed(() => props.quarterNumber > 1)
const isV2 = computed(() => props.gradingScheme === 'v2' && !props.isComplianceMode)
// V2 Q2–Q4: TW% + Current(GE, ×2/3) + Previous(GE, ×1/3) + Final(Sum, GE, Adjectival) = 8 columns
const v2Cumulative = computed(() => isV2.value && showRunning.value)
const summaryColspan = computed(() => {
  if (props.isComplianceMode) return 2
  if (isV2.value) return showRunning.value ? 8 : 3
  return showRunning.value ? 6 : 3
})
const fmt3 = v => (v === null || v === undefined || isNaN(v)) ? '—' : Number(v).toFixed(3)
const fmt2 = v => (v === null || v === undefined || isNaN(v)) ? '—' : Number(v).toFixed(2)
</script>

<template>
  <div class="space-y-4">

    <!-- Toolbar -->
    <div class="flex items-center justify-between">
      <div class="flex items-center gap-2">
        <!-- Save indicator -->
        <span v-if="saveStatus === 'saving'" class="text-xs text-slate-400">Saving…</span>
        <span v-if="saveStatus === 'saved'"  class="text-xs text-emerald-600 font-medium">Saved ✓</span>
      </div>
      <div class="flex items-center gap-2">
        <AppButton variant="secondary" size="sm" @click="showStudentsModal = true">
          <UsersIcon class="h-3.5 w-3.5" /> Manage Students
        </AppButton>
      </div>
    </div>

    <!-- Persistent save-failure banner — does not auto-dismiss, unlike the toolbar status text -->
    <div v-if="saveError"
      class="flex items-center gap-2 bg-red-50 border border-red-100 text-red-700 rounded-lg px-4 py-2.5 text-sm">
      <ExclamationTriangleIcon class="h-4 w-4 shrink-0" />
      <span class="flex-1">{{ saveError }}</span>
      <button v-if="retryCount > 3" type="button" @click="retryNow" class="underline font-medium shrink-0">
        Retry now
      </button>
    </div>

    <!-- At-risk summary chips -->
    <div v-if="atRiskCounts.failed.length || atRiskCounts.conditional.length || atRiskCounts.fair.length"
      class="flex flex-wrap items-center gap-2 text-xs">
      <span class="text-slate-400 font-medium">At Risk (Q{{ quarterNumber }}):</span>
      <span v-if="atRiskCounts.failed.length"
        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-red-100 text-red-700 font-semibold">
        {{ atRiskCounts.failed.length }} Failed
      </span>
      <span v-if="atRiskCounts.conditional.length"
        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-orange-100 text-orange-700 font-semibold">
        {{ atRiskCounts.conditional.length }} Conditional
      </span>
      <span v-if="atRiskCounts.fair.length"
        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 font-semibold">
        {{ atRiskCounts.fair.length }} Fair
      </span>
    </div>

    <!-- Locked banner -->
    <div v-if="isLocked"
      class="flex items-center gap-2 bg-warning-50 border border-warning-100 text-warning-700 rounded-lg px-4 py-2.5 text-sm">
      <LockClosedIcon class="h-4 w-4 shrink-0" />
      This quarter is submitted or approved, so scores are read-only. To change them, request an unlock above.
    </div>

    <!-- Loading -->
    <SkeletonRows v-if="loading" :rows="8" height="h-9" class="p-4" label="Loading scores" />

    <!-- No students -->
    <div v-else-if="!students.length" class="py-12 text-center text-slate-400 text-sm">
      No students in roster. Click "Manage Students" to add them.
    </div>

    <!-- No assessments -->
    <div v-else-if="!allAssessments.length" class="py-12 text-center text-slate-400 text-sm">
      No graded assessments configured. Non-graded activities remain available in Setup and the assessment calendar.
    </div>

    <!-- Score grid -->
    <div v-else
      class="relative isolate max-h-[calc(100vh-14rem)] overflow-auto overscroll-contain rounded-xl border border-slate-100 shadow-sm">
      <table class="text-xs border-collapse" style="min-width: max-content;">
        <!-- ── Two-row header ──────────────────────────────────────── -->
        <thead class="sticky top-0 z-30 bg-slate-50 shadow-[0_2px_4px_rgba(15,23,42,0.10)]">
          <!-- Row 1: Group headers -->
          <tr class="bg-slate-100">
            <!-- Fixed left cols spanning 2 rows -->
            <th rowspan="2" class="sticky left-0 z-40 bg-slate-100 border border-slate-200 px-2 py-1.5 text-slate-500 font-semibold w-8">#</th>
            <th rowspan="2" class="sticky left-8 z-40 bg-slate-100 border border-slate-200 px-2 py-1.5 text-slate-500 font-semibold whitespace-nowrap">Family Name</th>
            <th rowspan="2" class="sm:sticky sm:left-32 z-40 bg-slate-100 border border-slate-200 px-2 py-1.5 text-slate-500 font-semibold whitespace-nowrap">Given Name</th>
            <th rowspan="2" class="sm:sticky sm:left-56 z-40 bg-slate-100 border border-slate-200 px-2 py-1.5 text-slate-500 font-semibold w-10">MI</th>
            <th rowspan="2" class="sm:sticky sm:left-64 z-40 bg-slate-100 border border-slate-200 px-2 py-1.5 text-slate-500 font-semibold w-10">Sex</th>

            <!-- Category group headers -->
            <th v-for="cat in categories" :key="cat.id"
              :colspan="(assessmentsByCategory[cat.id]?.length ?? 0) + 3"
              class="border border-slate-200 px-2 py-1.5 text-center font-bold text-indigo-700 bg-indigo-50 whitespace-nowrap">
              {{ cat.displayName }} ({{ Math.round(cat.weight * 100) }}%)
            </th>

            <!-- Summary group -->
            <template v-if="v2Cumulative">
              <th rowspan="2" class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 bg-slate-50 min-w-[52px]">TW%</th>
              <th colspan="2" class="border border-slate-200 px-2 py-1.5 text-center font-bold text-slate-600 bg-slate-50">Q{{ quarterNumber }}</th>
              <th colspan="2" class="border border-slate-200 px-2 py-1.5 text-center font-bold text-slate-600 bg-slate-50">Q{{ quarterNumber - 1 }}</th>
              <th colspan="3" class="border border-slate-200 px-2 py-1.5 text-center font-bold text-emerald-700 bg-emerald-50">Final Grade</th>
            </template>
            <th v-else :colspan="summaryColspan"
              class="border border-slate-200 px-2 py-1.5 text-center font-bold text-slate-600 bg-slate-50">
              Summary
            </th>
          </tr>

          <!-- Row 2: Sub-headers -->
          <tr class="bg-slate-50">
            <!-- Per category: assessments + T, %, W% -->
            <template v-for="cat in categories" :key="cat.id">
              <!-- Individual assessment columns -->
              <th v-for="a in assessmentsByCategory[cat.id]" :key="a.id"
                class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[56px]">
                <div>{{ cat.code }}{{ assessmentDisplayNumber(cat, a) }}</div>
                <div v-if="!isComplianceMode" class="text-[11px] text-slate-400 font-normal">/{{ a.max_score }}</div>
              </th>
              <!-- T, %, W% -->
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-500 min-w-[44px]">T</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-500 min-w-[48px]">%</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-500 min-w-[48px]">W%</th>
            </template>

            <!-- Summary: compliance mode = %/Remark; numeric = TW%, Score%, GE, Adj, [Running GE, Running Adj] for Q2+ -->
            <template v-if="isComplianceMode">
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[70px]">Compliance %</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[100px]">Remarks</th>
            </template>
            <template v-else-if="v2Cumulative">
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[44px]">GE</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[56px]">× 2/3</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[44px]">GE</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[56px]">× 1/3</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[52px]">Sum</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[44px]">GE</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[90px]">Adjectival</th>
            </template>
            <template v-else-if="isV2">
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[52px]">TW%</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[44px]">GE</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[90px]">Adjectival</th>
            </template>
            <template v-else>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[52px]">TW%</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[52px]">Score%</th>
              <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[44px]">GE</th>
              <template v-if="showRunning">
                <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[56px]">Run GE</th>
                <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[80px]">Adjectival</th>
                <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[80px]">Run Adj</th>
              </template>
              <template v-else>
                <th class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-600 min-w-[90px]">Adjectival</th>
              </template>
            </template>
          </tr>
        </thead>

        <!-- ── Student rows ───────────────────────────────────────── -->
        <tbody>
          <tr v-for="(student, sIdx) in students" :key="student.id"
            :class="rowBg(student.id, sIdx % 2 === 0)">

            <!-- Fixed left columns -->
            <td :class="['sticky left-0 z-10 border border-slate-200 px-2 py-1 text-center text-slate-400', stickyBg(student.id, sIdx % 2 === 0)]">
              {{ sIdx + 1 }}
            </td>
            <td :class="['sticky left-8 z-10 border border-slate-200 px-2 py-1 font-medium text-slate-700 whitespace-nowrap', stickyBg(student.id, sIdx % 2 === 0)]">
              {{ student.family_name }}
            </td>
            <td :class="['sm:sticky sm:left-32 z-10 border border-slate-200 px-2 py-1 text-slate-600 whitespace-nowrap', stickyBg(student.id, sIdx % 2 === 0)]">
              {{ student.given_name }}
            </td>
            <td :class="['sm:sticky sm:left-56 z-10 border border-slate-200 px-2 py-1 text-slate-500', stickyBg(student.id, sIdx % 2 === 0)]">
              {{ student.middle_initial ?? '' }}
            </td>
            <td :class="['sm:sticky sm:left-64 z-10 border border-slate-200 px-2 py-1 text-center text-slate-500', stickyBg(student.id, sIdx % 2 === 0)]">
              {{ student.sex }}
            </td>

            <!-- Score inputs + computed per category -->
            <template v-for="cat in categories" :key="cat.id">
              <!-- Assessment inputs: checkbox in compliance mode, number in numeric mode -->
              <td v-for="a in assessmentsByCategory[cat.id]" :key="a.id"
                class="border border-slate-200 p-0.5 text-center">
                <input
                  v-if="isComplianceMode"
                  type="checkbox"
                  :checked="getScore(student.id, a.id) === Number(a.max_score)"
                  :disabled="isLocked || !canEditCategory(cat)"
                  :title="!canEditCategory(cat) ? 'Read-only — this subject is taught by a different teacher on this shared record.' : 'Complied with this activity'"
                  @change="setScore(student.id, a.id, $event.target.checked ? a.max_score : 0)"
                  class="h-4 w-4 rounded text-indigo-600 focus:ring-indigo-400 disabled:opacity-40"
                />
                <input
                  v-else
                  type="number"
                  :min="0" :max="a.max_score" step="0.5"
                  :value="getScore(student.id, a.id) ?? ''"
                  :disabled="isLocked || !canEditCategory(cat)"
                  :title="!canEditCategory(cat) ? 'Read-only — this subject is taught by a different teacher on this shared record.' : null"
                  :ref="el => setRef(student.id, a.id, el)"
                  @input="setScore(student.id, a.id, $event.target.value)"
                  @keydown="onKeydown($event, sIdx, allAssessments.indexOf(a))"
                  @wheel="$event.target.blur()"
                  :class="[
                    '[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none w-14 text-center rounded px-1 py-0.5 text-sm focus:outline-none focus:ring-1 focus:ring-indigo-400 disabled:bg-slate-50 disabled:text-slate-400',
                    scoreOutOfRange(student.id, a)
                      ? 'border border-red-400 bg-red-50 text-red-700'
                      : 'border-0 bg-transparent',
                  ]"
                />
              </td>

              <!-- T, %, W% computed -->
              <template v-if="computedGrades[student.id]">
                <td class="border border-slate-200 px-2 py-1 text-center text-slate-600 bg-slate-50/60 tabular-nums">
                  {{ computedGrades[student.id].categoryResults.find(r => r.catId === cat.id)?.total.toFixed(1) ?? '—' }}
                </td>
                <td class="border border-slate-200 px-2 py-1 text-center text-slate-600 bg-slate-50/60 tabular-nums">
                  {{ (computedGrades[student.id].categoryResults.find(r => r.catId === cat.id)?.percentage * 100).toFixed(2) ?? '—' }}%
                </td>
                <td class="border border-slate-200 px-2 py-1 text-center text-slate-600 bg-slate-50/60 tabular-nums">
                  {{ (computedGrades[student.id].categoryResults.find(r => r.catId === cat.id)?.weightedPercentage * 100).toFixed(2) ?? '—' }}%
                </td>
              </template>
              <template v-else>
                <td v-for="_ in 3" :key="_" class="border border-slate-200 px-2 py-1 text-center text-slate-300 bg-slate-50/60">—</td>
              </template>
            </template>

            <!-- Summary columns -->
            <template v-if="computedGrades[student.id] && isComplianceMode">
              <td class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-700 bg-indigo-50/50 tabular-nums">
                {{ computedGrades[student.id].compliancePercentage.toFixed(2) }}%
              </td>
              <td :class="['border border-slate-200 px-2 py-1 text-center text-[11px] font-medium', computedGrades[student.id].passed ? 'text-emerald-600' : 'text-red-600']">
                {{ computedGrades[student.id].remark }}
              </td>
            </template>
            <template v-else-if="computedGrades[student.id] && v2Cumulative">
              <td class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-700 bg-indigo-50/50 tabular-nums">
                {{ (computedGrades[student.id].twPct * 100).toFixed(2) }}%
              </td>
              <td class="border border-slate-200 px-2 py-1 text-center text-slate-700 tabular-nums">{{ fmtGE(computedGrades[student.id].gradeEquivalent) }}</td>
              <td class="border border-slate-200 px-2 py-1 text-center text-slate-500 tabular-nums">{{ fmt2(computedGrades[student.id].currentWeighted) }}</td>
              <td class="border border-slate-200 px-2 py-1 text-center text-slate-700 tabular-nums">{{ fmtGE(computedGrades[student.id].previousGrade) }}</td>
              <td class="border border-slate-200 px-2 py-1 text-center text-slate-500 tabular-nums">{{ fmt2(computedGrades[student.id].previousWeighted) }}</td>
              <td class="border border-slate-200 px-2 py-1 text-center text-slate-700 tabular-nums">{{ fmt3(computedGrades[student.id].average) }}</td>
              <td class="border border-slate-200 px-2 py-1 text-center font-bold text-slate-800 bg-emerald-50/50 tabular-nums">{{ fmtGE(computedGrades[student.id].runningGrade) }}</td>
              <td :class="['border border-slate-200 px-2 py-1 text-center text-[11px]', adjectivalColor(computedGrades[student.id].runningAdjectival)]">
                {{ computedGrades[student.id].runningAdjectival }}
              </td>
            </template>
            <template v-else-if="computedGrades[student.id] && isV2">
              <td class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-700 bg-indigo-50/50 tabular-nums">
                {{ (computedGrades[student.id].twPct * 100).toFixed(2) }}%
              </td>
              <td class="border border-slate-200 px-2 py-1 text-center font-bold text-slate-800 bg-indigo-50/50 tabular-nums">{{ fmtGE(computedGrades[student.id].gradeEquivalent) }}</td>
              <td :class="['border border-slate-200 px-2 py-1 text-center text-[11px]', adjectivalColor(computedGrades[student.id].adjectivalEquivalent)]">
                {{ computedGrades[student.id].adjectivalEquivalent }}
              </td>
            </template>
            <template v-else-if="computedGrades[student.id]">
              <td class="border border-slate-200 px-2 py-1 text-center font-semibold text-slate-700 bg-indigo-50/50 tabular-nums">
                {{ (computedGrades[student.id].twPct * 100).toFixed(2) }}%
              </td>
              <td class="border border-slate-200 px-2 py-1 text-center text-slate-700 bg-indigo-50/50 tabular-nums">
                {{ computedGrades[student.id].percentScore.toFixed(2) }}%
              </td>
              <td class="border border-slate-200 px-2 py-1 text-center font-bold text-slate-800 bg-indigo-50/50 tabular-nums">
                {{ fmtGE(computedGrades[student.id].gradeEquivalent) }}
              </td>
              <template v-if="showRunning">
                <td class="border border-slate-200 px-2 py-1 text-center font-bold text-slate-800 bg-emerald-50/50 tabular-nums">
                  {{ fmtGE(computedGrades[student.id].runningGrade) }}
                </td>
                <td :class="['border border-slate-200 px-2 py-1 text-center text-[11px]', adjectivalColor(computedGrades[student.id].adjectivalEquivalent)]">
                  {{ computedGrades[student.id].adjectivalEquivalent }}
                </td>
                <td :class="['border border-slate-200 px-2 py-1 text-center text-[11px]', adjectivalColor(computedGrades[student.id].runningAdjectival)]">
                  {{ computedGrades[student.id].runningAdjectival }}
                </td>
              </template>
              <template v-else>
                <td :class="['border border-slate-200 px-2 py-1 text-center text-[11px]', adjectivalColor(computedGrades[student.id].adjectivalEquivalent)]">
                  {{ computedGrades[student.id].adjectivalEquivalent }}
                </td>
              </template>
            </template>
            <template v-else>
              <td v-for="_ in summaryColspan" :key="_" class="border border-slate-200 px-2 py-1 text-center text-slate-300">—</td>
            </template>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Class statistics summary -->
    <div v-if="classStats && students.length" class="bg-white rounded-xl border border-slate-100 shadow-sm p-4">
      <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Class Summary — Q{{ quarterNumber }}</h3>
      <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-sm">
        <div class="bg-slate-50 rounded-lg p-3 text-center">
          <div class="text-xs text-slate-400">Students</div>
          <div class="text-lg font-bold text-slate-800 tabular-nums">{{ classStats.count }}</div>
        </div>
        <div class="bg-slate-50 rounded-lg p-3 text-center">
          <div class="text-xs text-slate-400">Avg Score</div>
          <div class="text-lg font-bold text-slate-800 tabular-nums">{{ classStats.avg.toFixed(2) }}%</div>
        </div>
        <div class="bg-indigo-50 rounded-lg p-3 text-center">
          <div class="text-xs text-slate-400">Avg GE</div>
          <div class="text-lg font-bold text-indigo-700 tabular-nums">{{ fmtGE(classStats.avgGE) }}</div>
        </div>
        <div class="bg-emerald-50 rounded-lg p-3 text-center">
          <div class="text-xs text-slate-400">Best GE</div>
          <div class="text-lg font-bold text-emerald-700 tabular-nums">{{ fmtGE(classStats.bestGE) }}</div>
        </div>
        <div class="bg-red-50 rounded-lg p-3 text-center">
          <div class="text-xs text-slate-400">Weakest GE</div>
          <div class="text-lg font-bold text-red-600 tabular-nums">{{ fmtGE(classStats.worstGE) }}</div>
        </div>
      </div>
      <!-- Adjectival distribution -->
      <div class="mt-3 flex flex-wrap gap-2">
        <div v-for="(count, adj) in classStats.adjCounts" :key="adj"
          class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-slate-50 border border-slate-100 text-xs">
          <span :class="adjectivalColor(adj)">{{ adj }}</span>
          <span class="font-semibold text-slate-700">{{ count }}</span>
          <span class="text-slate-400">({{ ((count / classStats.count) * 100).toFixed(0) }}%)</span>
        </div>
      </div>
    </div>

  </div>

  <!-- Manage students modal -->
  <ManageStudentsModal
    :show="showStudentsModal"
    :class-record-id="classRecordId"
    :quarter="quarterNumber"
    :initial-students="students"
    :subject-type="subjectType"
    :allow-cross-grade="allowCrossGrade"
    :section-id="sectionId"
    :siblings="siblings"
    @cross-grade-changed="emit('reload')"
    @close="showStudentsModal = false"
    @saved="onStudentsSaved"
  />
</template>
