<script setup>
import { reactive, watch, computed } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'

const props = defineProps({ packetId: Number, doc: Object, editable: Boolean, overridable: Boolean })

const CYCLE = [null, 'VG', 'E', 'NI']
const cellClass = { VG: 'bg-indigo-50 text-indigo-700', E: 'bg-emerald-50 text-emerald-700', NI: 'bg-amber-50 text-amber-700' }
const people = [
  ...props.doc.males.map((r) => ({ ...r, sex: 'M' })),
  ...props.doc.females.map((r) => ({ ...r, sex: 'F' })),
]

const grid = reactive({})
const sources = reactive({})      // student -> trait -> 'teachers' | 'manual'
const extras = reactive({})       // student -> trait -> raters beyond the 7 printed columns
const byLabel = reactive({})      // student -> trait -> ['Subject — Teacher', …]
const cellMeta = reactive({})     // student -> trait -> [{ slot, by, teacher, override }] — one per teacher cell
const board = computed(() => props.doc.board ?? [])
const minRaters = computed(() => props.doc.min_raters ?? 5)
const boardDone = computed(() => board.value.filter((b) => b.status === 'complete').length)
const chip = {
  complete: ['Complete', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
  in_progress: ['In progress', 'bg-amber-50 text-amber-700 ring-amber-200'],
  not_started: ['Not started', 'bg-slate-100 text-slate-600 ring-slate-200'],
}
const reminder = reactive({ busy: false, note: '' })
async function remindTeachers() {
  reminder.busy = true
  reminder.note = ''
  try {
    const { data } = await axios.post(route('scm.packets.ratings.remind', props.packetId))
    reminder.note = data.sent
      ? `Reminder sent to ${data.sent} teacher${data.sent === 1 ? '' : 's'}.`
      : 'Everyone pending was already reminded today.'
  } catch (e) {
    reminder.note = e.response?.data?.message || 'Could not send the reminder.'
  } finally {
    reminder.busy = false
  }
}
const isTeacher = (sid, code) => sources[sid]?.[code] === 'teachers'
const summaries = reactive({})
const overrides = reactive({})    // student -> { rating, memo_ref, reason } | null — the adviser's overall rating
const state = reactive({})
const timers = {}
const error = reactive({ message: '' })

function load() {
  for (const r of [...props.doc.males, ...props.doc.females]) {
    grid[r.student_id] = Object.fromEntries(props.doc.traits.map((t) => [t.code, [...r.traits[t.code].ratings]]))
    sources[r.student_id] = Object.fromEntries(props.doc.traits.map((t) => [t.code, r.traits[t.code].source ?? 'manual']))
    extras[r.student_id] = Object.fromEntries(props.doc.traits.map((t) => [t.code, r.traits[t.code].extra ?? 0]))
    byLabel[r.student_id] = Object.fromEntries(props.doc.traits.map((t) => [t.code, r.traits[t.code].by ?? []]))
    cellMeta[r.student_id] = Object.fromEntries(props.doc.traits.map((t) => [t.code, r.traits[t.code].cells ?? []]))
    summaries[r.student_id] = { traits: Object.fromEntries(props.doc.traits.map((t) => [t.code, r.traits[t.code].mode])), summary: r.summary }
    overrides[r.student_id] = r.override ?? null
  }
}
load()
watch(() => props.doc, load)

function cycle(sid, trait, i) {
  if (!props.editable || isTeacher(sid, trait)) return
  const cur = grid[sid][trait][i]
  grid[sid][trait][i] = CYCLE[(CYCLE.indexOf(cur) + 1) % CYCLE.length]
  queue(sid)
}
function queue(sid) {
  state[sid] = 'dirty'
  clearTimeout(timers[sid])
  timers[sid] = setTimeout(() => save(sid), 600)
}
async function save(sid) {
  state[sid] = 'saving'
  try {
    const { data } = await axios.put(route('scm.packets.ratings.upsert', props.packetId), {
      student_id: sid,
      // teacher-sourced traits are read-only here — never copy them into the manual grid
      ratings: Object.fromEntries(Object.entries(grid[sid]).filter(([code]) => !isTeacher(sid, code))),
    })
    summaries[sid] = { traits: Object.fromEntries(Object.entries(data.traits).map(([k, v]) => [k, v.mode])), summary: data.summary }
    state[sid] = 'saved'
    error.message = ''
  } catch (e) {
    state[sid] = 'error'
    error.message = e.response?.data?.message || 'A rating could not be saved. Check your connection and retry.'
  }
}
// Header button: only blank cells are filled — ratings the adviser already entered are never overwritten.
async function fillBlankVG() {
  try {
    await axios.post(route('scm.packets.ratings.fill', props.packetId), {
      rating: 'VG', student_ids: people.filter((p) => !Object.values(sources[p.student_id]).every((v) => v === 'teachers')).map((p) => p.student_id), only_blank: true,
    })
    router.reload({ only: ['viewModel', 'tables'], preserveScroll: true })
    error.message = ''
  } catch (e) {
    error.message = e.response?.data?.message || 'Could not fill the empty cells. Try again.'
  }
}
async function fillVG(ids) {
  try {
    await axios.post(route('scm.packets.ratings.fill', props.packetId), { rating: 'VG', student_ids: ids })
    for (const sid of ids) {
      for (const t of props.doc.traits) grid[sid][t.code] = Array(7).fill('VG')
      summaries[sid] = { traits: Object.fromEntries(props.doc.traits.map((t) => [t.code, 'VG'])), summary: { E: 0, VG: 7, NI: 0, mode: overrides[sid]?.rating ?? 'VG' } }
      state[sid] = 'saved'
    }
    error.message = ''
  } catch (e) {
    error.message = e.response?.data?.message || 'Could not fill the ratings. Try again.'
  }
}
// ---- overall-rating override (e.g. a Discipline Office memo for a behavioral case) ----------------
const ovr = reactive({ open: false, sid: null, name: '', rating: 'NI', memo: '', reason: '', busy: false, error: '' })
function openOverride(p) {
  const cur = overrides[p.student_id]
  Object.assign(ovr, { open: true, sid: p.student_id, name: p.name, rating: cur?.rating ?? 'NI', memo: cur?.memo_ref ?? '', reason: cur?.reason ?? '', busy: false, error: '' })
}
async function saveOverride(reset = false) {
  ovr.busy = true
  ovr.error = ''
  try {
    await axios.put(route('scm.packets.ratings.overall', props.packetId), {
      student_id: ovr.sid, rating: reset ? null : ovr.rating, memo_ref: reset ? null : ovr.memo, reason: reset ? null : ovr.reason,
    })
    ovr.open = false
    router.reload({ preserveScroll: true })
  } catch (e) {
    const errs = e.response?.data?.errors
    ovr.error = errs ? Object.values(errs).flat()[0] : e.response?.data?.message || 'Could not save the override.'
  } finally {
    ovr.busy = false
  }
}
// ---- teacher-cell override: change a teacher's rating, or fill a blank on their behalf -------------
const cd = reactive({ open: false, sid: null, name: '', code: '', traitName: '', slot: '', slots: [], teacher: null, label: '', had: false, rating: 'VG', reason: '', busy: false, error: '' })
function openCell(p, t, i) {
  if (!props.overridable) return
  const meta = cellMeta[p.student_id]?.[t.code]?.[i]
  const base = { open: true, sid: p.student_id, name: p.name, code: t.code, traitName: t.name, reason: '', busy: false, error: '' }
  if (meta) {
    Object.assign(cd, base, { slot: meta.slot, slots: [], label: meta.by, teacher: meta.teacher, had: !!meta.override, rating: meta.override?.rating ?? meta.teacher ?? 'VG', reason: meta.override?.reason ?? '' })
    return
  }
  const taken = new Set((cellMeta[p.student_id]?.[t.code] ?? []).map((c) => c.slot))
  const slots = board.value.filter((b) => !taken.has(b.slot))
  if (!slots.length) return
  Object.assign(cd, base, { slot: slots[0].slot, slots, label: '', teacher: null, had: false, rating: 'VG' })
}
async function saveCell(remove = false) {
  cd.busy = true
  cd.error = ''
  try {
    await axios.put(route('scm.packets.ratings.cell', props.packetId), {
      student_id: cd.sid, trait: cd.code, slot: cd.slot, rating: remove ? null : cd.rating, reason: remove ? null : cd.reason,
    })
    cd.open = false
    router.reload({ preserveScroll: true })
  } catch (e) {
    const errs = e.response?.data?.errors
    cd.error = errs ? Object.values(errs).flat()[0] : e.response?.data?.message || 'Could not save the change.'
  } finally {
    cd.busy = false
  }
}
const cellTitle = (sid, code, i) => {
  const m = cellMeta[sid]?.[code]?.[i]
  if (!m) return isTeacher(sid, code) && props.overridable ? 'No rating from a teacher — click to fill one in' : ''
  const o = m.override
  return o ? `${m.by} — teacher: ${m.teacher ?? 'no rating'}; adviser set ${o.rating}: ${o.reason}` : (m.by || '')
}
const stateLabel = { dirty: 'unsaved…', saving: 'saving…', saved: 'saved ✓', error: 'failed — click a cell to retry' }
</script>

<template>
  <section class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-sm font-semibold text-slate-700">Character rating <span class="font-normal text-slate-500">— click a cell to cycle · → VG → E → NI → blank</span></h2>
      <button v-if="editable" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50"
        @click="fillBlankVG">Fill empty cells with VG</button>
    </div>
    <div v-if="board.length" class="rounded-xl border border-slate-200 bg-white p-4">
      <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">
        Subject-teacher ratings · {{ boardDone }} of {{ board.length }} teachers complete
        <span class="ml-1 font-normal normal-case text-slate-400">(mode needs at least {{ minRaters }} teachers per trait)</span>
      </p>
      <div v-if="editable && boardDone < board.length" class="mb-3 flex flex-wrap items-center gap-3">
        <button class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50"
          :disabled="reminder.busy" @click="remindTeachers">Remind teachers who haven't completed</button>
        <span v-if="reminder.note" class="text-xs text-slate-500">{{ reminder.note }}</span>
      </div>
      <ul class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
        <li v-for="b in board" :key="`${b.record_id}-${b.rater_id}`" class="flex items-center justify-between gap-2 rounded-lg border border-slate-100 px-3 py-2">
          <span class="min-w-0">
            <span class="block truncate text-sm font-medium text-slate-800">{{ b.subject }}</span>
            <span class="block truncate text-xs text-slate-500">{{ b.rater }}</span>
          </span>
          <span class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1" :class="chip[b.status][1]">
            {{ b.status === 'in_progress' ? `${b.rated}/${b.total}` : chip[b.status][0] }}
          </span>
        </li>
      </ul>
    </div>
    <p v-if="error.message" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ error.message }}</p>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table class="min-w-full text-xs">
        <thead class="border-b border-slate-200 bg-slate-50">
          <tr>
            <th class="sticky left-0 z-10 min-w-[11rem] bg-slate-50 px-3 py-2 text-left font-semibold uppercase tracking-wide text-slate-500">Name</th>
            <th v-for="t in doc.traits" :key="t.code" colspan="8" class="border-l border-slate-200 px-2 py-2 text-center font-semibold text-slate-600" :title="t.name">{{ t.code }} · {{ t.name }}</th>
            <th class="border-l border-slate-200 px-2 py-2 text-center font-semibold text-slate-600" colspan="4">Summary</th>
            <th class="w-24 px-2 py-2" />
          </tr>
        </thead>
        <tbody>
          <template v-for="(p, idx) in people" :key="p.student_id">
            <tr v-if="idx === 0 || people[idx - 1].sex !== p.sex" class="bg-slate-100">
              <td :colspan="1 + 8 * 7 + 4 + 1" class="px-3 py-1 text-[11px] font-semibold uppercase tracking-wide text-slate-600">{{ p.sex === 'M' ? 'Male' : 'Female' }}</td>
            </tr>
            <tr class="border-t border-slate-100">
              <td class="sticky left-0 z-10 bg-white px-3 py-1.5 font-medium text-slate-800">{{ p.name }}</td>
              <template v-for="t in doc.traits" :key="t.code">
                <td v-for="i in 7" :key="i" class="p-0.5 text-center" :class="i === 1 ? 'border-l border-slate-200' : ''">
                  <button class="h-6 w-6 rounded text-[11px] font-semibold"
                    :class="[cellClass[grid[p.student_id][t.code][i - 1]] || 'text-slate-300',
                      isTeacher(p.student_id, t.code)
                        ? (cellMeta[p.student_id][t.code][i - 1]?.override ? 'ring-2 ring-amber-400' : 'ring-1 ring-slate-200') + (overridable ? ' cursor-pointer hover:ring-indigo-400' : ' cursor-default')
                        : '']"
                    :title="isTeacher(p.student_id, t.code) ? cellTitle(p.student_id, t.code, i - 1) : ''"
                    :disabled="isTeacher(p.student_id, t.code) ? !overridable : !editable"
                    @click="isTeacher(p.student_id, t.code) ? openCell(p, t, i - 1) : cycle(p.student_id, t.code, i - 1)">{{ grid[p.student_id][t.code][i - 1] || '·' }}<span v-if="cellMeta[p.student_id][t.code][i - 1]?.override" class="text-amber-600">*</span></button>
                </td>
                <td class="px-1 text-center font-semibold text-slate-700">
                  {{ summaries[p.student_id].traits[t.code] || '' }}
                  <span v-if="extras[p.student_id][t.code]" class="block text-[9px] font-normal text-slate-400" :title="`${extras[p.student_id][t.code]} more teacher(s) counted in the mode`">+{{ extras[p.student_id][t.code] }}</span>
                </td>
              </template>
              <td class="border-l border-slate-200 px-1 text-center">{{ summaries[p.student_id].summary.E }}</td>
              <td class="px-1 text-center">{{ summaries[p.student_id].summary.VG }}</td>
              <td class="px-1 text-center">{{ summaries[p.student_id].summary.NI }}</td>
              <td class="px-2 text-center font-semibold text-slate-800 whitespace-nowrap">
                <span :title="overrides[p.student_id] ? `Set by the adviser per ${overrides[p.student_id].memo_ref}: ${overrides[p.student_id].reason}` : ''">
                  {{ summaries[p.student_id].summary.mode || '' }}<span v-if="overrides[p.student_id]" class="text-amber-600">*</span>
                </span>
                <button v-if="overridable" type="button" class="ml-1 text-[10px] font-normal text-indigo-600 hover:underline" @click="openOverride(p)">
                  {{ overrides[p.student_id] ? 'edit' : 'override' }}
                </button>
              </td>
              <td class="px-2 text-right">
                <span v-if="state[p.student_id]" class="mr-2" :class="state[p.student_id] === 'error' ? 'text-red-600' : 'text-slate-400'">{{ stateLabel[state[p.student_id]] }}</span>
                <button v-if="editable && !Object.values(sources[p.student_id]).every((v) => v === 'teachers')" class="text-indigo-700 hover:underline" @click="fillVG([p.student_id])">All VG</button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    <p class="text-xs text-slate-500">E = Excellent · VG = Very Good · NI = Needs Improvement. The overall rating is the most frequent rating (ties resolve E, then VG, then NI).
      Cells outlined in grey come from the subject teachers' Character Rating in the class record (hover for who). The adviser can change one, or fill a blank on a teacher's behalf, with a reason; the teacher's own rating is never altered and a changed cell is outlined in amber with an asterisk. Manual cells are only used for traits no teacher has rated.</p>

    <div v-if="ovr.open" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="ovr.open = false">
      <div class="w-full max-w-md space-y-3 rounded-xl bg-white p-5 shadow-xl">
        <h3 class="text-sm font-semibold text-slate-800">Override overall rating — {{ ovr.name }}</h3>
        <p class="text-xs text-slate-500">Use only when the overall rating must differ from the computed one, for example per a Discipline Office memo. It is recorded, shown on the packet with an asterisk, and listed under Adjustments.</p>
        <div>
          <label class="mb-1 block text-xs font-medium text-slate-600">Overall rating</label>
          <div class="flex gap-4 text-sm">
            <label v-for="r in ['E', 'VG', 'NI']" :key="r" class="flex items-center gap-1.5"><input v-model="ovr.rating" type="radio" :value="r" /> {{ r }}</label>
          </div>
        </div>
        <div>
          <label class="mb-1 block text-xs font-medium text-slate-600">Memo number <span class="text-red-500">*</span></label>
          <input v-model="ovr.memo" type="text" maxlength="150" placeholder="e.g. DO Memo No. 2026-014"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
        <div>
          <label class="mb-1 block text-xs font-medium text-slate-600">Reason <span class="text-red-500">*</span></label>
          <textarea v-model="ovr.reason" rows="3" maxlength="500"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
        </div>
        <p v-if="ovr.error" class="text-xs text-red-600">{{ ovr.error }}</p>
        <div class="flex items-center justify-between pt-1">
          <button v-if="overrides[ovr.sid]" type="button" class="text-sm text-red-600 hover:underline" :disabled="ovr.busy" @click="saveOverride(true)">Remove override</button>
          <span v-else></span>
          <div class="flex gap-2">
            <button type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="ovr.open = false">Cancel</button>
            <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
              :disabled="ovr.busy || !ovr.memo.trim() || !ovr.reason.trim()" @click="saveOverride(false)">Save override</button>
          </div>
        </div>
      </div>
    </div>
    <div v-if="cd.open" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="cd.open = false">
      <div class="w-full max-w-md space-y-3 rounded-xl bg-white p-5 shadow-xl">
        <h3 class="text-sm font-semibold text-slate-800">{{ cd.slots.length ? 'Fill a teacher rating' : 'Change a teacher rating' }} — {{ cd.name }}</h3>
        <p class="text-xs text-slate-500">Trait {{ cd.code }} · {{ cd.traitName }}. The teacher's own rating is not changed; yours replaces it in this packet, is marked with an asterisk, and is listed under Adjustments.</p>
        <div v-if="cd.slots.length">
          <label class="mb-1 block text-xs font-medium text-slate-600">On behalf of</label>
          <select v-model="cd.slot" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option v-for="b in cd.slots" :key="b.slot" :value="b.slot">{{ b.subject }} — {{ b.rater }}</option>
          </select>
        </div>
        <p v-else class="text-sm text-slate-700">{{ cd.label }} <span class="text-slate-500">· teacher's rating: <strong>{{ cd.teacher ?? 'none' }}</strong></span></p>
        <div>
          <label class="mb-1 block text-xs font-medium text-slate-600">Rating</label>
          <div class="flex gap-4 text-sm">
            <label v-for="r in ['E', 'VG', 'NI']" :key="r" class="flex items-center gap-1.5"><input v-model="cd.rating" type="radio" :value="r" /> {{ r }}</label>
          </div>
        </div>
        <div>
          <label class="mb-1 block text-xs font-medium text-slate-600">Reason <span class="text-red-500">*</span></label>
          <textarea v-model="cd.reason" rows="3" maxlength="500"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
        </div>
        <p v-if="cd.error" class="text-xs text-red-600">{{ cd.error }}</p>
        <div class="flex items-center justify-between pt-1">
          <button v-if="cd.had" type="button" class="text-sm text-red-600 hover:underline" :disabled="cd.busy" @click="saveCell(true)">Remove change</button>
          <span v-else></span>
          <div class="flex gap-2">
            <button type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="cd.open = false">Cancel</button>
            <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"
              :disabled="cd.busy || !cd.reason.trim()" @click="saveCell(false)">Save</button>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
