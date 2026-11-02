<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { AdjustmentsHorizontalIcon, ChevronDownIcon, PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  packetId: Number,
  panel: { type: Object, default: null },
  adjustments: { type: Object, default: () => ({}) },
  editable: Boolean,
})

const CATEGORIES = ['ET', 'UT', 'ECC', 'UCC', 'EA', 'UA']
const LABELS = {
  ET: 'Excused tardy', UT: 'Unexcused tardy', ECC: 'Excused cutting', UCC: 'Unexcused cutting', EA: 'Excused absence', UA: 'Unexcused absence',
}
const REASON_KINDS = [['tardies', 'Tardies'], ['absences', 'Absences'], ['cutting', 'Cutting class']]
const STATUSES = ['filed', 'received', 'under_review', 'resolved']
const SCHOLAR_CHOICES = [['system', 'System value'], ['City', 'City'], ['Regional', 'Regional'], ['None', 'None']]
const TABS = [['attendance', 'Attendance counts'], ['reasons', 'Attendance reasons'], ['profile', 'Student profile'], ['cases', 'Discipline cases']]
const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'
const head = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'

const root = ref(null)
const open = ref(false)
const tab = ref('attendance')
const busy = ref(false)
const error = ref('')
const reason = ref('')

const attendanceAdj = computed(() => props.adjustments.attendance ?? [])
const caseAdj = computed(() => props.adjustments.cases ?? [])
const profileAdj = computed(() => props.adjustments.profile ?? [])
const reasonAdj = computed(() => props.adjustments.reasons ?? [])
const characterAdj = computed(() => props.adjustments.character ?? [])
const cellAdj = computed(() => props.adjustments.character_cells ?? [])
const traitAdj = computed(() => props.adjustments.character_traits ?? [])
const count = computed(() => attendanceAdj.value.length + caseAdj.value.length + profileAdj.value.length + reasonAdj.value.length + characterAdj.value.length + cellAdj.value.length + traitAdj.value.length)
const monthLabel = (ym) => new Date(`${ym}-01T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' })
const dateLabel = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const pretty = (s) => s.charAt(0).toUpperCase() + s.slice(1).replace('_', ' ')
const kindLabel = (k) => REASON_KINDS.find((x) => x[0] === k)?.[1] ?? k

function focus(t) {
  open.value = true
  tab.value = t
  error.value = ''
  setTimeout(() => root.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50)
}
defineExpose({ focus })

function errorText(e) {
  const errs = e.response?.data?.errors
  return errs ? Object.values(errs).flat()[0] : e.response?.data?.message || 'Could not save.'
}
async function send(method, name, params, body) {
  busy.value = true; error.value = ''
  try {
    await axios[method](route(name, params), body)
    router.reload({ preserveScroll: true })
    return true
  } catch (e) { error.value = errorText(e); return false } finally { busy.value = false }
}

// ---- attendance counts -----------------------------------------------------------------------
const key = (sid, month, cat) => `${sid}|${month}|${cat}`
const system = (sid, month, cat) => props.panel?.system?.[sid]?.[month]?.[cat] ?? 0
const overridden = (sid, month, cat) => props.panel?.overrides?.[key(sid, month, cat)]
const effective = (sid, month, cat) => overridden(sid, month, cat)?.value ?? system(sid, month, cat)
const draft = reactive({})

// Unexcused tardy / cutting / absence still standing in the grid (live: follows what is typed, not only what is saved).
const UNEXCUSED = ['UT', 'UCC', 'UA']
const standing = (sid, month, cat) => UNEXCUSED.includes(cat) && Number(draft[key(sid, month, cat)]) > 0
const flaggedStudents = computed(() => (props.panel?.students ?? []).filter((s) =>
  props.panel.months.some((m) => UNEXCUSED.some((c) => standing(s.id, m.key, c)))))
const flaggedCount = (cat) => (props.panel?.students ?? []).filter((s) => props.panel.months.some((m) => standing(s.id, m.key, cat))).length
const onlyFlagged = ref(false)
const gridStudents = computed(() => (onlyFlagged.value ? flaggedStudents.value : props.panel?.students ?? []))
watch(() => flaggedStudents.value.length, (n) => { if (n === 0) onlyFlagged.value = false })
const flaggedIds = computed(() => new Set(flaggedStudents.value.map((s) => s.id)))
const dayList = (sid, month, cat) => (props.panel?.unexcused_dates?.[key(sid, month, cat)] ?? []).map((d) => d.slice(8)).join(', ')

// An override that now equals the system value changes nothing; it only pins the cell. Clearing it lets the system value flow again.
const isRedundant = (sid, month, cat) => overridden(sid, month, cat)?.value === system(sid, month, cat)
const redundant = computed(() => Object.keys(props.panel?.overrides ?? {}).flatMap((k) => {
  const [sid, month, category] = k.split('|')
  return isRedundant(Number(sid), month, category) ? [{ student_id: Number(sid), month, category, value: null }] : []
}))
const removeRedundant = () => send('put', 'scm.packets.adjustments.attendance', props.packetId, { reason: '', changes: redundant.value })

function cellTitle(sid, month, cat) {
  const base = overridden(sid, month, cat)
    ? `System: ${system(sid, month, cat)} · ${overridden(sid, month, cat).reason}`
    : `System: ${system(sid, month, cat)}`
  const days = UNEXCUSED.includes(cat) ? dayList(sid, month, cat) : ''
  const note = isRedundant(sid, month, cat) ? ' · matches the system value now, can be removed' : ''
  return (days ? `${base} · system days: ${days}` : base) + note
}

function cellClass(sid, month, cat) {
  if (Number(draft[key(sid, month, cat)]) !== system(sid, month, cat)) return 'border-amber-300 bg-amber-50 font-semibold text-amber-900'
  if (isRedundant(sid, month, cat)) return 'border-dashed border-slate-400 bg-white text-slate-700'
  if (standing(sid, month, cat)) return cat === 'UCC' ? 'border-rose-400 bg-rose-50 font-semibold text-rose-800' : 'border-rose-200 bg-white font-semibold text-rose-700'
  return 'border-slate-200 bg-white text-slate-700'
}

const changes = computed(() => {
  const out = []
  for (const s of props.panel?.students ?? []) {
    for (const m of props.panel.months) {
      for (const c of CATEGORIES) {
        const v = Number(draft[key(s.id, m.key, c)])
        if (!Number.isInteger(v) || v < 0 || v > 31 || v === effective(s.id, m.key, c)) continue
        out.push({ student_id: s.id, month: m.key, category: c, value: v === system(s.id, m.key, c) ? null : v })
      }
    }
  }
  return out
})
const needsReason = computed(() => changes.value.some((c) => c.value !== null))
const canSave = computed(() => changes.value.length > 0 && (!needsReason.value || reason.value.trim() !== ''))

async function saveAttendance() {
  if (await send('put', 'scm.packets.adjustments.attendance', props.packetId, { reason: reason.value, changes: changes.value })) reason.value = ''
}

// ---- scholar category ------------------------------------------------------------------------
const scholarDraft = reactive({})
const scholarCurrent = (sid) => props.panel?.scholars?.[sid]?.override ?? 'system'
const scholarChanges = computed(() => (props.panel?.students ?? [])
  .filter((s) => scholarDraft[s.id] !== undefined && scholarDraft[s.id] !== scholarCurrent(s.id))
  .map((s) => ({ student_id: s.id, value: scholarDraft[s.id] === 'system' ? null : scholarDraft[s.id] })))
const scholarNeedsReason = computed(() => scholarChanges.value.some((c) => c.value !== null))
const scholarCanSave = computed(() => scholarChanges.value.length > 0 && (!scholarNeedsReason.value || reason.value.trim() !== ''))

async function saveScholar() {
  if (await send('put', 'scm.packets.adjustments.profile', props.packetId, { reason: reason.value, changes: scholarChanges.value })) reason.value = ''
}

// ---- attendance reasons ----------------------------------------------------------------------
const reasonDraft = reactive({ tardies: [], absences: [], cutting: [] })
const reasonJust = reactive({ tardies: '', absences: '', cutting: '' })

function resetDrafts() {
  Object.keys(draft).forEach((k) => delete draft[k])
  Object.keys(scholarDraft).forEach((k) => delete scholarDraft[k])
  for (const s of props.panel?.students ?? []) {
    scholarDraft[s.id] = scholarCurrent(s.id)
    for (const m of props.panel.months) {
      for (const c of CATEGORIES) draft[key(s.id, m.key, c)] = effective(s.id, m.key, c)
    }
  }
  for (const [k] of REASON_KINDS) {
    reasonDraft[k] = (props.panel?.reasons?.[k]?.manual ?? []).map((r) => ({ ...r }))
    reasonJust[k] = props.panel?.reasons?.[k]?.justification ?? ''
  }
}
watch(() => props.panel, resetDrafts, { immediate: true })

const addReasonRow = (k) => reasonDraft[k].push({ reason: '', count: 1 })
const removeReasonRow = (k, i) => reasonDraft[k].splice(i, 1)
const reasonValid = (k) => reasonDraft[k].every((r) => r.reason.trim() && Number.isInteger(r.count) && r.count >= 1 && r.count <= 999)
const reasonDirty = (k) => JSON.stringify(reasonDraft[k]) !== JSON.stringify(props.panel?.reasons?.[k]?.manual ?? [])
  || (reasonDraft[k].length > 0 && reasonJust[k] !== (props.panel?.reasons?.[k]?.justification ?? ''))
const reasonCanSave = (k) => reasonDirty(k) && reasonValid(k) && (reasonDraft[k].length === 0 || reasonJust[k].trim() !== '')
const saveReasons = (k) => send('put', 'scm.packets.adjustments.reasons', props.packetId, { kind: k, rows: reasonDraft[k], justification: reasonJust[k] })
const resetReasons = (k) => send('put', 'scm.packets.adjustments.reasons', props.packetId, { kind: k, rows: [], justification: '' })

// ---- manual discipline cases -----------------------------------------------------------------
const blank = () => ({ id: null, student_id: '', incident_date: '', offense: '', status: 'filed', action_taken: '', reason: '' })
const form = reactive(blank())
const editing = computed(() => form.id !== null)
const caseValid = computed(() => form.student_id && form.incident_date && form.offense.trim() && form.reason.trim())

function edit(c) { Object.assign(form, { ...c, action_taken: c.action_taken ?? '' }); error.value = '' }
function clearForm() { Object.assign(form, blank()); error.value = '' }

async function saveCase() {
  const body = { student_id: form.student_id, incident_date: form.incident_date, offense: form.offense, status: form.status, action_taken: form.action_taken || null, reason: form.reason }
  const ok = editing.value
    ? await send('put', 'scm.packets.adjustments.cases.update', [props.packetId, form.id], body)
    : await send('post', 'scm.packets.adjustments.cases.store', props.packetId, body)
  if (ok) clearForm()
}
async function removeCase(c) {
  if (!(await confirmDelete(`Delete the case "${c.offense}" for ${c.name}?`))) return
  await send('delete', 'scm.packets.adjustments.cases.destroy', [props.packetId, c.id])
}
</script>

<template>
  <section ref="root" class="rounded-xl border border-slate-200 bg-white">
    <button class="flex w-full items-center justify-between gap-3 px-5 py-3 text-left" @click="open = !open">
      <span class="inline-flex items-center gap-2 text-sm font-semibold text-slate-800">
        <AdjustmentsHorizontalIcon class="h-4 w-4 text-indigo-600" />
        Adjustments
        <span v-if="count" class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">{{ count }} adjusted</span>
        <span v-else class="text-xs font-normal text-slate-500">none yet</span>
      </span>
      <ChevronDownIcon class="h-4 w-4 text-slate-400 transition-transform" :class="open ? 'rotate-180' : ''" />
    </button>

    <div v-if="open" class="space-y-4 border-t border-slate-100 px-5 py-4">
      <p class="text-sm text-slate-600">
        Corrections to the system data (for example when admission slips or discipline cases were not yet in use). Grades come from the Class Record module and cannot be adjusted here.
        Every change needs a reason, is audit-logged, and is listed in the printed packet's appendix.
      </p>

      <!-- read-only list for checkers and frozen packets -->
      <template v-if="!editable">
        <div v-if="!count" class="text-sm text-slate-500">No adjustments on this packet.</div>
        <table v-if="attendanceAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Month', 'Item', 'System', 'Adjusted', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="a in attendanceAdj" :key="`${a.student_id}${a.month}${a.category}`" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ a.name }}</td><td class="px-2 py-1.5">{{ monthLabel(a.month) }}</td><td class="px-2 py-1.5">{{ LABELS[a.category] }}</td>
              <td class="px-2 py-1.5">{{ a.system }}</td><td class="px-2 py-1.5 font-semibold">{{ a.value }}</td><td class="px-2 py-1.5 text-slate-600">{{ a.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="reasonAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Reasons table', 'System responses', 'Manual list', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="r in reasonAdj" :key="r.kind" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ kindLabel(r.kind) }}</td><td class="px-2 py-1.5">{{ r.system_total }}</td>
              <td class="px-2 py-1.5">{{ r.rows.map((x) => `${x.reason} (${x.count})`).join('; ') }}</td><td class="px-2 py-1.5 text-slate-600">{{ r.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="profileAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Scholar (system)', 'Scholar (adjusted)', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="p in profileAdj" :key="p.student_id" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ p.name }}</td><td class="px-2 py-1.5">{{ p.system }}</td><td class="px-2 py-1.5 font-semibold">{{ p.value }}</td><td class="px-2 py-1.5 text-slate-600">{{ p.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="characterAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Overall rating (set)', 'Memo', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="c in characterAdj" :key="c.student_id" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5 font-semibold">{{ c.rating }}</td><td class="px-2 py-1.5">{{ c.memo_ref }}</td><td class="px-2 py-1.5 text-slate-600">{{ c.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="cellAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Trait', 'Teacher', 'Teacher rated', 'Set to', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="c in cellAdj" :key="`${c.student_id}-${c.trait}-${c.slot}`" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5">{{ c.trait }}</td><td class="px-2 py-1.5">{{ c.by }}</td>
              <td class="px-2 py-1.5">{{ c.teacher ?? 'none' }}</td><td class="px-2 py-1.5 font-semibold">{{ c.rating }}</td><td class="px-2 py-1.5 text-slate-600">{{ c.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="traitAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Trait mode', 'Computed', 'Set to', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="c in traitAdj" :key="`${c.student_id}-${c.trait}`" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5">{{ c.trait }}</td><td class="px-2 py-1.5">{{ c.computed ?? 'none' }}</td>
              <td class="px-2 py-1.5 font-semibold">{{ c.rating }}</td><td class="px-2 py-1.5 text-slate-600">{{ c.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="caseAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Date', 'Offense', 'Status', 'Action taken', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="c in caseAdj" :key="c.id" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5">{{ dateLabel(c.date) }}</td><td class="px-2 py-1.5">{{ c.offense }}</td>
              <td class="px-2 py-1.5">{{ pretty(c.status) }}</td><td class="px-2 py-1.5">{{ c.sanction }}</td><td class="px-2 py-1.5 text-slate-600">{{ c.reason }}</td>
            </tr>
          </tbody>
        </table>
      </template>

      <!-- editor -->
      <template v-else-if="panel">
        <div class="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 text-sm font-medium">
          <button v-for="t in TABS" :key="t[0]" class="rounded-md px-3.5 py-1.5"
            :class="tab === t[0] ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'" @click="tab = t[0]; error = ''; reason = ''">{{ t[1] }}</button>
        </div>

        <!-- attendance counts -->
        <div v-if="tab === 'attendance'" class="space-y-3">
          <p class="text-xs text-slate-500">
            Type the corrected monthly count. Months are shared with later quarters' year-to-date standing. Entering the system value again removes the override.
            ET/UT = tardy, ECC/UCC = cutting, EA/UA = absence (E = excused, U = unexcused).
          </p>
          <div v-if="editable && redundant.length" class="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
            <span>{{ redundant.length }} saved override{{ redundant.length === 1 ? '' : 's' }} now match{{ redundant.length === 1 ? 'es' : '' }} the system value (dashed cells).</span>
            <button :class="ghost" :disabled="busy" @click="removeRedundant">Remove {{ redundant.length }} redundant override{{ redundant.length === 1 ? '' : 's' }}</button>
          </div>
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
            <template v-if="flaggedStudents.length">
              <span class="font-medium text-rose-700">{{ flaggedStudents.length }} student{{ flaggedStudents.length === 1 ? '' : 's' }} still have unexcused counts:</span>
              <span class="text-slate-600">cutting {{ flaggedCount('UCC') }} · absence {{ flaggedCount('UA') }} · tardy {{ flaggedCount('UT') }}</span>
              <label class="flex items-center gap-1.5 text-slate-700"><input v-model="onlyFlagged" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"> Show only these</label>
            </template>
            <span v-else class="text-slate-500">No unexcused tardy, cutting or absence left in this quarter.</span>
          </div>
          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full text-xs">
              <thead class="bg-slate-50/80">
                <tr>
                  <th rowspan="2" :class="[head, 'sticky left-0 z-10 bg-slate-50 px-3 py-2 text-left']">Student</th>
                  <th v-for="m in panel.months" :key="m.key" colspan="6" :class="[head, 'border-l border-slate-200 px-2 py-2 text-center']">{{ m.label }}</th>
                </tr>
                <tr>
                  <template v-for="m in panel.months" :key="m.key">
                    <th v-for="(c, i) in CATEGORIES" :key="c" :title="LABELS[c]" :class="[head, 'px-1 py-1 text-center', i === 0 ? 'border-l border-slate-200' : '']">{{ c }}</th>
                  </template>
                </tr>
              </thead>
              <tbody>
                <tr v-for="s in gridStudents" :key="s.id" class="border-t border-slate-100">
                  <td class="sticky left-0 z-10 whitespace-nowrap bg-white px-3 py-1.5 text-sm text-slate-800">
                    <span v-if="flaggedIds.has(s.id)" class="mr-1.5 inline-block h-1.5 w-1.5 rounded-full bg-rose-500 align-middle" title="Has unexcused counts"></span>{{ s.name }}
                  </td>
                  <template v-for="m in panel.months" :key="m.key">
                    <td v-for="(c, i) in CATEGORIES" :key="c" :class="['px-0.5 py-1', i === 0 ? 'border-l border-slate-200' : '']">
                      <input v-model.number="draft[key(s.id, m.key, c)]" type="number" min="0" max="31"
                        :title="cellTitle(s.id, m.key, c)"
                        class="w-11 rounded border px-1 py-1 text-center text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        :class="cellClass(s.id, m.key, c)">
                    </td>
                  </template>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end">
            <div>
              <label class="text-sm font-medium text-slate-700">Reason <span v-if="needsReason" class="text-red-600">*</span></label>
              <input v-model="reason" maxlength="500" placeholder="e.g. Admission slips were not operational in Q1" :class="input">
            </div>
            <button :class="primary" :disabled="busy || !canSave" @click="saveAttendance">Save {{ changes.length || '' }} change{{ changes.length === 1 ? '' : 's' }}</button>
          </div>
        </div>

        <!-- attendance reasons -->
        <div v-else-if="tab === 'reasons'" class="space-y-5">
          <p class="text-xs text-slate-500">
            These feed the "Underlying reasons" tables of the Attendance Infraction Report. A manual list <b>replaces</b> the system list for that table in this quarter; reset it to go back to the system list.
          </p>
          <div v-for="[k, label] in REASON_KINDS" :key="k" class="rounded-lg border border-slate-200 p-3">
            <div class="flex items-center justify-between"><h4 class="text-sm font-semibold text-slate-800">{{ label }}</h4>
              <button v-if="panel.reasons[k].manual" :class="ghost" :disabled="busy" @click="resetReasons(k)">Reset to system list</button></div>
            <div class="mt-2 grid gap-4 md:grid-cols-2">
              <div>
                <div :class="head">System list</div>
                <ul v-if="panel.reasons[k].system.length" class="mt-1 space-y-0.5 text-sm text-slate-600">
                  <li v-for="r in panel.reasons[k].system" :key="r.reason">{{ r.reason }} <span class="text-slate-400">({{ r.count }})</span></li>
                </ul>
                <p v-else class="mt-1 text-sm text-slate-400">No remarks were recorded.</p>
              </div>
              <div>
                <div :class="head">Manual list</div>
                <div v-for="(r, i) in reasonDraft[k]" :key="i" class="mt-1 flex items-center gap-2">
                  <input v-model="r.reason" maxlength="255" placeholder="Reason" :class="input">
                  <input v-model.number="r.count" type="number" min="1" max="999" class="w-20 rounded-lg border border-slate-200 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <button class="rounded-lg p-2 text-slate-400 hover:bg-red-50 hover:text-red-600" title="Remove" @click="removeReasonRow(k, i)"><TrashIcon class="h-4 w-4" /></button>
                </div>
                <button :class="[ghost, 'mt-2 inline-flex items-center gap-1']" @click="addReasonRow(k)"><PlusIcon class="h-4 w-4" /> Add reason</button>
                <template v-if="reasonDraft[k].length">
                  <input v-model="reasonJust[k]" maxlength="500" placeholder="Reason for the manual list *" :class="[input, 'mt-2']">
                </template>
                <div class="mt-2"><button :class="primary" :disabled="busy || !reasonCanSave(k)" @click="saveReasons(k)">Save {{ label.toLowerCase() }}</button></div>
              </div>
            </div>
          </div>
        </div>

        <!-- student profile -->
        <div v-else-if="tab === 'profile'" class="space-y-3">
          <p class="text-xs text-slate-500">Scholar category feeds the Class Profile city/regional rows and the Director's List scholar column. It applies to every quarter of the school year.</p>
          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full text-sm">
              <thead class="bg-slate-50/80"><tr><th :class="[head, 'px-3 py-2 text-left']">Student</th><th :class="[head, 'px-3 py-2 text-left']">System</th><th :class="[head, 'px-3 py-2 text-left']">Scholar category</th></tr></thead>
              <tbody>
                <tr v-for="s in panel.students" :key="s.id" class="border-t border-slate-100">
                  <td class="px-3 py-1.5">{{ s.name }}</td>
                  <td class="px-3 py-1.5 text-slate-500">{{ panel.scholars[s.id]?.system }}</td>
                  <td class="px-3 py-1.5">
                    <select v-model="scholarDraft[s.id]" class="rounded-lg border px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                      :class="scholarDraft[s.id] !== 'system' ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-slate-200 bg-white'"
                      :title="panel.scholars[s.id]?.reason || ''">
                      <option v-for="c in SCHOLAR_CHOICES" :key="c[0]" :value="c[0]">{{ c[1] }}</option>
                    </select>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end">
            <div>
              <label class="text-sm font-medium text-slate-700">Reason <span v-if="scholarNeedsReason" class="text-red-600">*</span></label>
              <input v-model="reason" maxlength="500" placeholder="e.g. Student record has the wrong scholarship category" :class="input">
            </div>
            <button :class="primary" :disabled="busy || !scholarCanSave" @click="saveScholar">Save {{ scholarChanges.length || '' }} change{{ scholarChanges.length === 1 ? '' : 's' }}</button>
          </div>
        </div>

        <!-- discipline cases -->
        <div v-else class="space-y-4">
          <div class="grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3 sm:grid-cols-2">
            <div>
              <label :class="head">Student</label>
              <select v-model="form.student_id" :class="input"><option value="">Select…</option><option v-for="s in panel.students" :key="s.id" :value="s.id">{{ s.name }}</option></select>
            </div>
            <div>
              <label :class="head">Incident date</label>
              <input v-model="form.incident_date" type="date" :min="panel.quarter.start" :max="panel.quarter.end" :class="input">
            </div>
            <div class="sm:col-span-2"><label :class="head">Offense</label><input v-model="form.offense" maxlength="255" :class="input"></div>
            <div>
              <label :class="head">Status</label>
              <select v-model="form.status" :class="input"><option v-for="s in STATUSES" :key="s" :value="s">{{ pretty(s) }}</option></select>
            </div>
            <div><label :class="head">Action taken</label><input v-model="form.action_taken" maxlength="1000" :class="input"></div>
            <div class="sm:col-span-2"><label :class="head">Reason for adding manually *</label><input v-model="form.reason" maxlength="500" placeholder="e.g. Discipline module was not yet in use" :class="input"></div>
            <div class="flex gap-2 sm:col-span-2">
              <button :class="primary" :disabled="busy || !caseValid" @click="saveCase">{{ editing ? 'Update case' : 'Add case' }}</button>
              <button v-if="editing" :class="ghost" @click="clearForm">Cancel</button>
            </div>
          </div>

          <div v-if="!panel.cases.length" class="text-sm text-slate-500">No manual cases in this quarter.</div>
          <table v-else class="w-full text-sm">
            <thead><tr><th v-for="h in ['Student', 'Date', 'Offense', 'Status', '']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
            <tbody>
              <tr v-for="c in panel.cases" :key="c.id" class="border-t border-slate-100">
                <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5">{{ dateLabel(c.incident_date) }}</td><td class="px-2 py-1.5">{{ c.offense }}</td><td class="px-2 py-1.5">{{ pretty(c.status) }}</td>
                <td class="px-2 py-1.5 text-right">
                  <AppActionCell>
                    <AppIconButton intent="edit" @click="edit(c)" />
                    <AppIconButton intent="delete" @click="removeCase(c)" />
                  </AppActionCell>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
      </template>
    </div>
  </section>
</template>
