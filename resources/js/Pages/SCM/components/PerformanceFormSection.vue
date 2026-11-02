<script setup>
import { reactive, ref, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { PlusIcon, PrinterIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ doc: Object, packetId: Number, editable: Boolean })

const MAX_ROWS = 6
const input = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-50 disabled:text-slate-600'

const keyOf = (f) => `${f.student_id}|${f.subject_key}`
const rows = reactive(Object.fromEntries(props.doc.forms.map((f) => [
  keyOf(f), f.interventions.map((i) => ({ date: i.date ?? '', intervention: i.intervention, remarks: i.remarks })),
])))
const state = reactive({})            // key -> dirty | saving | saved | error
const timers = {}

const grade = (v, dp = 2) => (v === null || v === undefined ? '—' : (Math.floor(Math.round(v * 10 ** dp * 1e6) / 1e6) / 10 ** dp).toFixed(dp))

async function save(f) {
  const k = keyOf(f)
  state[k] = 'saving'
  try {
    await axios.put(route('scm.packets.form-interventions.upsert', props.packetId), {
      student_id: f.student_id, subject_key: f.subject_key,
      rows: rows[k].map((r) => ({ date: r.date || null, intervention: r.intervention, remarks: r.remarks })),
    })
    state[k] = 'saved'
  } catch (e) {
    state[k] = 'error'
  }
}
function changed(f) {
  if (!props.editable) return
  const k = keyOf(f)
  clearTimeout(timers[k])
  state[k] = 'dirty'
  timers[k] = setTimeout(() => save(f), 800)
}
function addRow(f) {
  if (rows[keyOf(f)].length < MAX_ROWS) rows[keyOf(f)].push({ date: '', intervention: '', remarks: '' })
}
function removeRow(f, i) {
  rows[keyOf(f)].splice(i, 1)
  changed(f)
}
onBeforeUnmount(() => {
  for (const f of props.doc.forms) if (state[keyOf(f)] === 'dirty') { clearTimeout(timers[keyOf(f)]); save(f) }
})

const pdf = (f) => route('scm.packets.forms.pdf', { packet: props.packetId, student_id: f.student_id, subject_key: f.subject_key })
</script>

<template>
  <section class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-sm font-semibold text-slate-700">
        PSHS-00-F-CID-12 <span class="font-normal text-slate-500">— {{ doc.none ? 'no student has a low grade this quarter' : 'one form per student and subject with a low grade' }}</span>
      </h2>
      <a v-if="!doc.none" :href="route('scm.packets.forms.pdf', packetId)" target="_blank"
        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
        <PrinterIcon class="h-4 w-4" /> Print all forms
      </a>
    </div>

    <article v-for="f in doc.forms" :key="keyOf(f)" class="rounded-xl border border-slate-200 bg-white p-4">
      <header class="mb-3 flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 class="font-medium text-slate-900">{{ f.name }} — {{ f.subject }}</h3>
          <p class="mt-0.5 text-xs text-slate-500">Teacher: {{ f.teacher || '—' }}</p>
          <p class="text-xs text-slate-500">
            <template v-if="f.unit_head">Noted by: {{ f.unit_head }} <span class="text-slate-400">· {{ f.unit_head_role }}</span></template>
            <template v-else>No unit head is set up for this teacher's unit (Faculty Loading → Academic Units).</template>
          </p>
        </div>
        <a :href="pdf(f)" target="_blank" class="inline-flex items-center gap-1.5 text-sm font-medium text-indigo-700 hover:underline">
          <PrinterIcon class="h-4 w-4" /> Print form
        </a>
      </header>

      <div class="max-sm:overflow-x-auto"><table class="w-full text-sm">
        <thead>
          <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <th class="py-1 pr-3">Component</th><th class="py-1 pr-3">Raw score</th><th class="py-1 text-right">Percentage equivalent</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="c in f.components" :key="c.label" class="border-t border-slate-100">
            <td class="py-1 pr-3">{{ c.label }}</td><td class="py-1 pr-3">{{ c.raw }}</td><td class="py-1 text-right">{{ c.percent.toFixed(2) }}%</td>
          </tr>
          <tr class="border-t border-slate-200 font-medium">
            <td class="py-1 pr-3" colspan="2">Total</td><td class="py-1 text-right">{{ f.total === null ? '—' : f.total.toFixed(2) + '%' }}</td>
          </tr>
        </tbody>
      </table></div>
      <dl class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm text-slate-600">
        <div>Tentative <dd class="inline font-medium text-slate-900">{{ grade(f.tentative, 3) }}</dd></div>
        <div>Previous <dd class="inline font-medium text-slate-900">{{ grade(f.previous) }}</dd></div>
        <div>Final <dd class="inline font-semibold text-slate-900">{{ grade(f.final) }}</dd></div>
      </dl>

      <div class="mt-4">
        <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">B. Teacher's intervention</div>
        <div v-if="!rows[keyOf(f)].length && !editable" class="text-sm text-slate-500">None recorded.</div>
        <div v-for="(r, i) in rows[keyOf(f)]" :key="i" class="mb-2 grid gap-2 sm:grid-cols-[9rem_1fr_1fr_auto]">
          <input v-model="r.date" type="date" :disabled="!editable" :class="input" @input="changed(f)" />
          <input v-model="r.intervention" type="text" maxlength="1000" placeholder="Intervention made" :disabled="!editable" :class="input" @input="changed(f)" />
          <input v-model="r.remarks" type="text" maxlength="500" placeholder="Remarks" :disabled="!editable" :class="input" @input="changed(f)" />
          <button v-if="editable" class="text-slate-400 hover:text-red-600" title="Remove" @click="removeRow(f, i)"><TrashIcon class="h-4 w-4" /></button>
        </div>
        <div v-if="editable" class="flex items-center justify-between text-xs">
          <button v-if="rows[keyOf(f)].length < MAX_ROWS" class="inline-flex items-center gap-1 font-medium text-indigo-700 hover:underline" @click="addRow(f)">
            <PlusIcon class="h-3.5 w-3.5" /> Add intervention
          </button>
          <span v-else class="text-slate-400">The form has room for {{ MAX_ROWS }} interventions.</span>
          <span v-if="state[keyOf(f)] === 'dirty'" class="text-slate-400">Unsaved changes…</span>
          <span v-else-if="state[keyOf(f)] === 'saving'" class="text-slate-500">Saving…</span>
          <span v-else-if="state[keyOf(f)] === 'saved'" class="text-emerald-600">Saved ✓</span>
          <span v-else-if="state[keyOf(f)] === 'error'" class="text-red-600">Could not save. <button class="font-medium underline" @click="save(f)">Retry</button></span>
        </div>
      </div>

      <div class="mt-4">
        <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">C. Anecdotal reports and observations</div>
        <p v-if="f.anecdotal" class="whitespace-pre-line text-sm text-slate-700">{{ f.anecdotal }}</p>
        <p v-else class="text-sm text-slate-500">Nothing yet. This is filled from the observations and reasons written in the Report on Low Grade tab.</p>
      </div>
    </article>
  </section>
</template>
