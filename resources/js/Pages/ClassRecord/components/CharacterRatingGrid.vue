<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { CheckCircleIcon, LockClosedIcon, ArrowUturnLeftIcon, InformationCircleIcon, UserGroupIcon, PrinterIcon, ArrowDownTrayIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

const props = defineProps({
  classRecordId: { type: Number, required: true },
  quarterNumber: { type: Number, required: true },
  readOnly:      { type: Boolean, default: false },   // past school year / monitor view
})
const emit = defineEmits(['status'])

// CIM 4.6 §3.4.1 — trait names, with the §3.4.3 rubric for an "E" in one line each.
const TRAIT_HELP = {
  A: 'Always values and manifests integrity, honesty and truth in the pursuit of knowledge; true to his/her words, actions and intentions.',
  B: 'Always produces quality work, accomplishes tasks with minimal supervision, uses resources appropriately, finds ways to accomplish tasks.',
  C: 'Always demonstrates behavior befitting a scholar based on the PSHSS Code of Conduct.',
  D: 'Always actively and willingly contributes to the goals and objectives of the class and the school.',
  E: 'Always takes the initiative to do what needs to be done with less prodding and with accountability.',
  F: 'Always displays high regard for authority and every member of the community; cares for school resources and facilities.',
  G: 'Always exemplifies neatness, cleanliness, appropriateness and decency in all situations.',
}
const SCALE = [
  { code: 'E',  label: 'Excellent',         rubric: 'ALWAYS — consistently, never failing to show the trait in almost everyday situations.',
    on: 'bg-emerald-600 text-white border-emerald-600', off: 'text-emerald-700 hover:bg-emerald-50' },
  { code: 'VG', label: 'Very Good',         rubric: 'OFTEN to RARELY — neither always, nor never.',
    on: 'bg-indigo-600 text-white border-indigo-600', off: 'text-indigo-700 hover:bg-indigo-50' },
  { code: 'NI', label: 'Needs Improvement', rubric: 'NEVER — not at any time; a level 2 or higher offense in the area, per the Code of Conduct.',
    on: 'bg-amber-500 text-white border-amber-500', off: 'text-amber-700 hover:bg-amber-50' },
]

const loading   = ref(true)
const traits    = ref([])
const students  = ref([])
const mine      = reactive({})     // classRecordStudentId -> { A..G -> code|null }
const board     = ref([])
const isRater   = ref(false)
const status    = ref('draft')
const locked    = ref(false)
const showGuide = ref(false)
const rowState  = reactive({})     // id -> 'dirty' | 'saving' | 'saved' | 'error'
const busy      = ref(false)
const signing   = ref({ has_pin: false, signature_uri: null, signed_at: null })
const pinModal  = reactive({ show: false, loading: false, error: '' })
const timers    = {}

const editable = computed(() => isRater.value && !locked.value && !props.readOnly)
const isComplete = computed(() => status.value === 'complete')

function rowDone(id) {
  const r = mine[id]
  return !!r && traits.value.every(t => !!r[t.code])
}
const ratedCount = computed(() => students.value.filter(s => rowDone(s.id)).length)
const total      = computed(() => students.value.length)
const pct        = computed(() => (total.value ? Math.round((ratedCount.value / total.value) * 100) : 0))
const canComplete = computed(() => editable.value && !isComplete.value && total.value > 0 && ratedCount.value === total.value)

// Print / export read what is saved on the server, so wait for pending autosaves first.
const unsaved = computed(() => Object.values(rowState).some(v => v === 'dirty' || v === 'saving'))
const printUrl  = computed(() => route('class-records.character-rating.pdf', [props.classRecordId, props.quarterNumber]))
const exportUrl = computed(() => route('class-records.character-rating.export', [props.classRecordId, props.quarterNumber]))
const signedLabel = computed(() => signing.value.signed_at
  ? new Date(signing.value.signed_at).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  : null)
const setupMissing = computed(() => !signing.value.has_pin || !signing.value.signature_uri)

const boardDone = computed(() => board.value.filter(b => b.status === 'complete').length)

const STATUS_CHIP = {
  complete:    { label: 'Complete',    cls: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
  in_progress: { label: 'In progress', cls: 'bg-amber-50 text-amber-700 ring-amber-200' },
  not_started: { label: 'Not started', cls: 'bg-slate-100 text-slate-600 ring-slate-200' },
}

async function load() {
  loading.value = true
  try {
    const { data } = await axios.get(route('class-records.character-rating.index', [props.classRecordId, props.quarterNumber]))
    traits.value   = data.traits
    students.value = data.students
    isRater.value  = data.is_rater
    status.value   = data.status ?? 'draft'
    locked.value   = data.locked
    board.value    = data.board
    signing.value  = data.signing ?? { has_pin: false, signature_uri: null, signed_at: null }
    for (const k of Object.keys(mine)) delete mine[k]
    for (const s of data.students) {
      mine[s.id] = Object.fromEntries(data.traits.map(t => [t.code, data.mine?.[s.id]?.[t.code] ?? null]))
    }
    emit('status', { complete: status.value === 'complete', rated: ratedCount.value, total: total.value })
  } catch (e) {
    showError(e, { fallback: 'Could not load the character rating.' })
  } finally {
    loading.value = false
  }
}

function setRating(studentId, trait, code) {
  if (!editable.value) return
  mine[studentId][trait] = mine[studentId][trait] === code ? null : code
  if (isComplete.value) status.value = 'draft'   // server reverts a completed sheet to draft on edit
  queue(studentId)
}

function queue(id) {
  rowState[id] = 'dirty'
  clearTimeout(timers[id])
  timers[id] = setTimeout(() => save(id), 450)
}

async function save(id) {
  rowState[id] = 'saving'
  try {
    const { data } = await axios.post(route('class-records.character-rating.store', [props.classRecordId, props.quarterNumber]), {
      class_record_student_id: id, ratings: { ...mine[id] },
    })
    board.value = data.board
    rowState[id] = 'saved'
    emit('status', { complete: false, rated: ratedCount.value, total: total.value })
  } catch (e) {
    rowState[id] = 'error'
    showError(e, { fallback: 'A rating could not be saved.' })
  }
}

async function fillBlank(code) {
  busy.value = true
  try {
    const { data } = await axios.post(route('class-records.character-rating.fill', [props.classRecordId, props.quarterNumber]), { rating: code, only_blank: true })
    for (const s of students.value) {
      mine[s.id] = Object.fromEntries(traits.value.map(t => [t.code, data.mine?.[s.id]?.[t.code] ?? null]))
    }
    board.value = data.board
    if (isComplete.value) status.value = 'draft'
  } catch (e) {
    showError(e, { fallback: 'Could not fill the empty cells.' })
  } finally {
    busy.value = false
  }
}

function markComplete() {
  pinModal.error = ''
  pinModal.show = true
}

async function confirmPin(pin) {
  pinModal.loading = true
  pinModal.error = ''
  try {
    const { data } = await axios.post(route('class-records.character-rating.complete', [props.classRecordId, props.quarterNumber]), { pin })
    status.value = data.status
    board.value = data.board
    pinModal.show = false
    signing.value = { ...signing.value, signed_at: new Date().toISOString() }
    emit('status', { complete: true, rated: ratedCount.value, total: total.value })
  } catch (e) {
    const d = e.response?.data
    pinModal.error = d?.errors?.pin?.[0] || d?.message || 'Could not sign the character rating.'
  } finally {
    pinModal.loading = false
  }
}

async function reopen() {
  busy.value = true
  try {
    const { data } = await axios.post(route('class-records.character-rating.reopen', [props.classRecordId, props.quarterNumber]))
    status.value = data.status
    board.value = data.board
    signing.value = { ...signing.value, signed_at: null }
    emit('status', { complete: false, rated: ratedCount.value, total: total.value })
  } catch (e) {
    showError(e, { fallback: 'Could not reopen the character rating.' })
  } finally {
    busy.value = false
  }
}

// Keyboard: with a cell focused, E / V / N rate it, Backspace clears, arrows move.
function onKey(e, studentId, traitIdx, rowIdx) {
  const k = e.key.toLowerCase()
  const map = { e: 'E', v: 'VG', n: 'NI' }
  if (map[k] && editable.value) { e.preventDefault(); mine[studentId][traits.value[traitIdx].code] = map[k]; if (isComplete.value) status.value = 'draft'; queue(studentId); focusCell(rowIdx, Math.min(traitIdx + 1, traits.value.length - 1)) }
  else if (k === 'backspace' && editable.value) { e.preventDefault(); mine[studentId][traits.value[traitIdx].code] = null; queue(studentId) }
  else if (k === 'arrowright') { e.preventDefault(); focusCell(rowIdx, Math.min(traitIdx + 1, traits.value.length - 1)) }
  else if (k === 'arrowleft')  { e.preventDefault(); focusCell(rowIdx, Math.max(traitIdx - 1, 0)) }
  else if (k === 'arrowdown')  { e.preventDefault(); focusCell(Math.min(rowIdx + 1, students.value.length - 1), traitIdx) }
  else if (k === 'arrowup')    { e.preventDefault(); focusCell(Math.max(rowIdx - 1, 0), traitIdx) }
}
function focusCell(r, t) {
  document.getElementById(`crc-${r}-${t}`)?.focus()
}

// flush pending autosaves before leaving
onBeforeUnmount(() => {
  for (const [id, t] of Object.entries(timers)) {
    if (rowState[id] === 'dirty') { clearTimeout(t); save(Number(id)) }
  }
})

onMounted(load)
watch(() => props.quarterNumber, load)

const ratingCls = (code) => ({
  E: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  VG: 'bg-indigo-50 text-indigo-700 ring-indigo-200',
  NI: 'bg-amber-50 text-amber-700 ring-amber-200',
}[code] || 'bg-slate-50 text-slate-300 ring-slate-100')
</script>

<template>
  <SkeletonRows v-if="loading" :rows="8" height="h-9" label="Loading character rating" />

  <div v-else class="space-y-4">
    <!-- Header: progress + actions -->
    <div class="flex flex-col gap-4 rounded-xl ring-1 ring-slate-200/70 bg-white p-4 lg:flex-row lg:items-center lg:justify-between shadow-sm">
      <div class="min-w-0 flex-1">
        <div class="flex items-center gap-2">
          <h3 class="text-sm font-semibold text-slate-800">Character Rating · Quarter {{ quarterNumber }}</h3>
          <span v-if="isRater"
            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1"
            :class="isComplete ? STATUS_CHIP.complete.cls : (ratedCount ? STATUS_CHIP.in_progress.cls : STATUS_CHIP.not_started.cls)">
            <CheckCircleIcon v-if="isComplete" class="h-3.5 w-3.5" />
            {{ isComplete ? 'Complete' : (ratedCount ? 'In progress' : 'Not started') }}
          </span>
          <span v-if="isComplete && signedLabel" class="inline-flex items-center gap-1 text-[11px] text-slate-500"><PencilSquareIcon class="h-3.5 w-3.5" /> Signed {{ signedLabel }}</span>
          <span v-if="locked" class="inline-flex items-center gap-1 text-[11px] text-slate-500"><LockClosedIcon class="h-3.5 w-3.5" /> Locked</span>
        </div>
        <p class="mt-1 text-xs text-slate-500">
          <template v-if="isRater">
            Rate each scholar on the seven CIM 4.6 traits. Ratings are consolidated automatically by the class adviser's
            Scholarship Committee packet (mode of at least five teachers). Other teachers cannot see your ratings.
          </template>
          <template v-else>
            Individual ratings are private to each subject teacher. You can see who has completed theirs.
          </template>
        </p>
        <div v-if="isRater" class="mt-3 flex items-center gap-3">
          <div class="h-2 w-full max-w-xs overflow-hidden rounded-full bg-slate-100">
            <div class="h-full rounded-full bg-indigo-600 transition-all" :style="{ width: pct + '%' }" />
          </div>
          <span class="text-xs font-medium tabular-nums text-slate-600">{{ ratedCount }} / {{ total }} scholars</span>
        </div>
      </div>

      <div v-if="isRater" class="flex flex-wrap items-center gap-2">
        <button type="button" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-700 hover:underline" @click="showGuide = !showGuide">
          <InformationCircleIcon class="h-4 w-4" /> Rubric guide
        </button>
        <a :href="unsaved ? undefined : printUrl" target="_blank" rel="noopener" :aria-disabled="unsaved"
          class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
          :class="unsaved ? 'pointer-events-none opacity-50' : ''" :title="isComplete ? 'Print the signed sheet' : 'Print a draft (unsigned) copy'">
          <PrinterIcon class="h-4 w-4" /> Print
        </a>
        <a :href="unsaved ? undefined : exportUrl" :aria-disabled="unsaved"
          class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
          :class="unsaved ? 'pointer-events-none opacity-50' : ''" :title="isComplete ? 'Export the signed sheet to Excel' : 'Export a draft (unsigned) copy to Excel'">
          <ArrowDownTrayIcon class="h-4 w-4" /> Export
        </a>
        <template v-if="editable">
          <div class="inline-flex items-center overflow-hidden rounded-lg border border-slate-200 text-xs">
            <span class="bg-slate-50 px-2 py-1.5 font-medium text-slate-500">Fill blanks</span>
            <button v-for="s in SCALE" :key="s.code" type="button" :disabled="busy"
              class="border-l border-slate-200 px-2.5 py-1.5 font-semibold disabled:opacity-50" :class="s.off" @click="fillBlank(s.code)">{{ s.code }}</button>
          </div>
          <AppButton v-if="isComplete" variant="secondary" size="sm" :disabled="busy" @click="reopen">
            <ArrowUturnLeftIcon class="h-3.5 w-3.5" /> Reopen
          </AppButton>
          <AppButton v-else size="sm" :disabled="!canComplete || busy" @click="markComplete">
            <PencilSquareIcon class="h-4 w-4" /> Sign &amp; mark complete
          </AppButton>
        </template>
      </div>
    </div>

    <p v-if="editable && !isComplete && setupMissing" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
      Signing the sheet needs your <strong>signature PIN</strong> and <strong>signature image</strong>.
      {{ !signing.has_pin ? 'You have not set a PIN yet.' : 'You have not added a signature image yet.' }}
      Set them up under Profile → Digital Signature. You can still print or export a draft meanwhile.
    </p>

    <!-- Rubric guide -->
    <div v-if="showGuide" class="grid gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600 md:grid-cols-3">
      <div v-for="s in SCALE" :key="s.code">
        <p class="font-semibold text-slate-800">{{ s.code }} · {{ s.label }}</p>
        <p class="mt-0.5">{{ s.rubric }}</p>
      </div>
      <p class="md:col-span-3 text-slate-500">Keyboard: focus a cell, press <kbd class="rounded border border-slate-300 bg-white px-1">E</kbd> <kbd class="rounded border border-slate-300 bg-white px-1">V</kbd> <kbd class="rounded border border-slate-300 bg-white px-1">N</kbd> to rate and move right · arrows to navigate · Backspace clears.</p>
    </div>

    <!-- Teachers on this record -->
    <div v-if="board.length > 1 || !isRater" class="rounded-xl border border-slate-200 bg-white p-4">
      <p class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
        <UserGroupIcon class="h-4 w-4" /> Teachers on this record · {{ boardDone }} of {{ board.length }} complete
      </p>
      <ul class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        <li v-for="b in board" :key="b.rater_id" class="flex items-center justify-between gap-2 rounded-lg border border-slate-100 px-3 py-2 text-sm">
          <span class="truncate font-medium text-slate-700">{{ b.name }}</span>
          <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1" :class="STATUS_CHIP[b.status].cls">
            {{ b.status === 'in_progress' ? `${b.rated}/${b.total}` : STATUS_CHIP[b.status].label }}
          </span>
        </li>
      </ul>
    </div>

    <!-- Empty -->
    <div v-if="!students.length" class="rounded-xl border border-dashed border-slate-200 py-12 text-center text-sm text-slate-400">
      No students on this quarter's roster yet — add students in Setup first.
    </div>

    <!-- Rating grid -->
    <div v-else-if="isRater" class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table class="min-w-full border-collapse text-xs">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="sticky left-0 z-10 w-10 border-r border-slate-100 bg-slate-50 px-3 py-2.5 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">#</th>
            <th class="sticky left-10 z-10 min-w-[180px] border-r border-slate-200 bg-slate-50 px-3 py-2.5 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">Scholar</th>
            <th v-for="t in traits" :key="t.code" class="border-r border-slate-100 px-2 py-2.5 text-center" :title="TRAIT_HELP[t.code]">
              <span class="block text-[11px] font-bold text-slate-400">{{ t.code }}</span>
              <span class="block max-w-[104px] text-[11px] font-semibold leading-tight text-slate-600">{{ t.name }}</span>
            </th>
            <th class="w-20 px-2 py-2.5 text-right text-xs font-semibold uppercase tracking-wide text-slate-500" />
          </tr>
        </thead>
        <tbody>
          <tr v-for="(s, r) in students" :key="s.id" class="border-t border-slate-100 hover:bg-slate-50/60">
            <td class="sticky left-0 z-10 bg-white px-3 py-1.5 tabular-nums text-slate-400">{{ r + 1 }}</td>
            <td class="sticky left-10 z-10 border-r border-slate-100 bg-white px-3 py-1.5 font-medium text-slate-800">
              {{ s.name }}
              <span v-if="rowDone(s.id)" class="ml-1 text-emerald-500" title="All 7 traits rated">✓</span>
            </td>
            <td v-for="(t, i) in traits" :key="t.code" class="border-r border-slate-50 p-1 text-center">
              <div v-if="editable" :id="`crc-${r}-${i}`" tabindex="0" role="radiogroup" :aria-label="`${t.name} for ${s.name}`"
                class="inline-flex overflow-hidden rounded-md border border-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                @keydown="onKey($event, s.id, i, r)">
                <button v-for="o in SCALE" :key="o.code" type="button" tabindex="-1" :title="`${o.label} — ${o.rubric}`"
                  class="h-7 min-w-[28px] border-r border-slate-200 px-1 text-[11px] font-semibold transition last:border-r-0"
                  :class="mine[s.id][t.code] === o.code ? o.on : o.off"
                  @click="setRating(s.id, t.code, o.code)">{{ o.code }}</button>
              </div>
              <span v-else class="inline-block min-w-[34px] rounded px-2 py-1 text-[11px] font-semibold ring-1" :class="ratingCls(mine[s.id][t.code])">{{ mine[s.id][t.code] || '·' }}</span>
            </td>
            <td class="px-2 text-right text-[11px]" :class="rowState[s.id] === 'error' ? 'text-red-600' : 'text-slate-400'">
              {{ { dirty: 'unsaved…', saving: 'saving…', saved: 'saved', error: 'failed' }[rowState[s.id]] || '' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <DigitalSignaturePin
      :show="pinModal.show"
      :has-pin="signing.has_pin"
      :signature-uri="signing.signature_uri"
      :loading="pinModal.loading"
      :server-error="pinModal.error"
      confirm-label="Sign & mark complete"
      @confirm="confirmPin"
      @cancel="pinModal.show = false"
    />
  </div>
</template>
