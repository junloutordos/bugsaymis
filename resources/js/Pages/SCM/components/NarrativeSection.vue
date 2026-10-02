<script setup>
import { computed, reactive } from 'vue'
import NarrativeEditor from './NarrativeEditor.vue'

const props = defineProps({
  tab: String, doc: Object, packetId: Number, editable: Boolean, narratives: Object, context: Object,
})

const DEFS = {
  low_grade: [
    { key: 'observable_academic', label: 'Observable signs — academic', rows: 2 },
    { key: 'observable_behavioral', label: 'Observable signs — behavioral', rows: 2 },
    { key: 'observable_attendance', label: 'Observable signs — attendance', rows: 2 },
    { key: 'reasons', label: 'Underlying reasons as expressed by the student', rows: 3 },
    { key: 'actions_student', label: 'Actions taken — student', rows: 2 },
    { key: 'actions_teacher', label: 'Actions taken — subject teacher', rows: 2 },
    { key: 'actions_adviser', label: 'Actions taken — adviser', rows: 2 },
    { key: 'actions_life_coach', label: 'Actions taken — life coach designate', rows: 2 },
    { key: 'actions_dorm_manager', label: 'Actions taken — dorm manager', rows: 2 },
  ],
  smct_gwa: [
    { key: 'problem', label: 'Problem', rows: 3 },
    { key: 'actions_adviser', label: 'Actions taken by the adviser within the quarter', rows: 3 },
    { key: 'actions_teacher', label: 'Actions taken by the subject teacher within the quarter', rows: 3 },
  ],
  anecdotal: [
    { key: 'narrative', label: 'Narrative', rows: 6 },
    { key: 'status', label: 'Status', rows: 1 },
  ],
}
const INSERT_TARGET = { low_grade: 'actions_adviser', smct_gwa: 'actions_adviser', anecdotal: 'narrative' }

const cards = computed(() => {
  if (props.tab === 'low_grade_report') {
    return props.doc.entries.map((e) => ({
      id: `${e.student_id}|${e.subject_key}`, title: `${e.name} — ${e.subject}`, studentId: e.student_id,
      kind: 'low_grade', subjectKey: e.subject_key, needs: e.needs_narrative,
    }))
  }
  const kind = props.tab === 'smct_gwa_summary' ? 'smct_gwa' : 'anecdotal'
  return props.doc.rows.map((r) => ({
    id: `${r.student_id}|${kind}`, title: r.name, studentId: r.student_id, kind, subjectKey: '', needs: r.needs_narrative,
  }))
})

const editors = reactive({})
const initial = (c) => props.narratives?.[`${c.studentId}|${c.kind}|${c.subjectKey}`] ?? {}
const ctx = (c) => props.context?.[c.studentId] ?? { discipline: 0, clinic: 0, guidance: [] }
const day = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
function insertReferral(c, g) {
  editors[c.id]?.append(INSERT_TARGET[c.kind], `Referred to the Guidance Counselor on ${day(g.date)} (${g.status}).`)
}
</script>

<template>
  <section class="space-y-4">
    <h2 class="text-sm font-semibold text-slate-700">
      Narratives <span class="font-normal text-slate-500">— {{ cards.length ? 'write what the committee should read next to each student' : 'nobody needs a narrative this quarter' }}</span>
    </h2>

    <article v-for="c in cards" :key="c.id" class="rounded-xl border border-slate-200 bg-white p-4">
      <header class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
          <span class="h-2 w-2 rounded-full" :class="c.needs ? 'bg-red-500' : 'bg-emerald-500'" :title="c.needs ? 'Needs a narrative' : 'Narrative written'" />
          <h3 class="font-medium text-slate-900">{{ c.title }}</h3>
        </div>
        <div class="flex flex-wrap gap-2 text-xs text-slate-500">
          <span v-if="ctx(c).discipline" class="rounded-full bg-slate-100 px-2 py-0.5">{{ ctx(c).discipline }} discipline case(s)</span>
          <span v-if="ctx(c).clinic" class="rounded-full bg-slate-100 px-2 py-0.5">{{ ctx(c).clinic }} clinic visit(s)</span>
        </div>
      </header>

      <div v-if="editable && ctx(c).guidance?.length" class="mb-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
        <div class="mb-1 font-semibold uppercase tracking-wide text-slate-500">Guidance referrals this quarter (dates and status only)</div>
        <div v-for="g in ctx(c).guidance" :key="g.id" class="flex items-center justify-between gap-2 py-0.5">
          <span>{{ day(g.date) }} · {{ g.type === 'referred' ? 'Referred' : 'Walk-in' }} · {{ g.status }}<template v-if="g.session_report"> · session report on file</template></span>
          <button class="font-medium text-indigo-700 hover:underline" @click="insertReferral(c, g)">Insert in narrative</button>
        </div>
      </div>

      <NarrativeEditor :ref="(el) => (editors[c.id] = el)" :packet-id="packetId" :kind="c.kind" :student-id="c.studentId"
        :subject-key="c.subjectKey" :fields="DEFS[c.kind]" :initial="initial(c)" :editable="editable" />
    </article>
  </section>
</template>
