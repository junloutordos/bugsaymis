<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'

const props = defineProps({ period: Object })
const PER_PAGE = 15

const loading = ref(true)
const data = ref({ overview: { counts: {}, by_grade: [], by_day: [] }, matrix: [], pending: [], empty_assignments: [] })
const view = ref('pending') // pending | matrix
const search = ref('')
const grade = ref('')
const page = ref(1)
const excusing = ref(null) // { student } | { task }
const reason = ref('')
const error = ref('')

const editable = computed(() => ['open', 'closed'].includes(props.period.status))

async function load() {
  loading.value = true
  const { data: d } = await axios.get(route('cid.teacher-evaluations.monitoring', props.period.id))
  data.value = d
  loading.value = false
}
onMounted(load)

const pct = (done, total) => (total ? Math.round((done / total) * 100) : 0)

const pending = computed(() => data.value.pending.filter((s) =>
  (!grade.value || s.grade_level === Number(grade.value)) &&
  (!search.value || `${s.name} ${s.pisay_id} ${s.section ?? ''}`.toLowerCase().includes(search.value.toLowerCase()))))
const matrix = computed(() => data.value.matrix.filter((r) =>
  (!grade.value || r.grade_level === Number(grade.value)) &&
  (!search.value || `${r.teacher} ${r.subject} ${r.section ?? ''}`.toLowerCase().includes(search.value.toLowerCase()))))

const list = computed(() => (view.value === 'pending' ? pending.value : matrix.value))
const totalPages = computed(() => Math.max(1, Math.ceil(list.value.length / PER_PAGE)))
const displayed = computed(() => list.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch([view, search, grade], () => { page.value = 1 })

const grades = computed(() => data.value.overview.by_grade.map((g) => g.grade_level))
const maxDay = computed(() => Math.max(1, ...data.value.overview.by_day.map((d) => d.count)))
const fmtDay = (d) => new Date(d).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

async function confirmExcuse() {
  error.value = ''
  try {
    if (excusing.value.student) {
      await axios.post(route('cid.teacher-evaluations.students.excuse', [props.period.id, excusing.value.student.student_id]), { reason: reason.value })
    } else {
      await axios.post(route('cid.teacher-evaluations.tasks.excuse', [props.period.id, excusing.value.task.task_id]), { reason: reason.value })
    }
    excusing.value = null
    reason.value = ''
    await load()
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not excuse.'
  }
}
</script>

<template>
  <div class="space-y-5">
    <div v-if="data.empty_assignments.length" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
      <p class="font-medium">{{ data.empty_assignments.length }} class(es) have no students to evaluate</p>
      <p class="mt-0.5 text-amber-800">Electives and Science Core follow the teacher's class-record roster. Ask the teacher to complete the roster, then use “Sync students”.</p>
      <ul class="mt-2 space-y-0.5">
        <li v-for="(a, i) in data.empty_assignments" :key="i">{{ a.teacher }} — {{ a.subject }}<span v-if="a.section" class="text-amber-700"> ({{ a.section }})</span></li>
      </ul>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
      <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Completion by grade level</h3>
        <ul class="mt-3 space-y-3">
          <li v-for="g in data.overview.by_grade" :key="g.grade_level">
            <div class="flex justify-between text-sm text-slate-600"><span>Grade {{ g.grade_level }}</span><span>{{ g.done }} / {{ g.total }} · {{ pct(g.done, g.total) }}%</span></div>
            <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: pct(g.done, g.total) + '%' }" /></div>
          </li>
          <li v-if="!data.overview.by_grade.length" class="text-sm text-slate-500">No tasks yet.</li>
        </ul>
      </div>
      <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Submissions per day</h3>
        <div class="mt-3 flex h-24 items-end gap-2">
          <div v-for="d in data.overview.by_day" :key="d.day" class="flex flex-1 flex-col items-center gap-1">
            <div class="w-full rounded-t bg-indigo-500" :style="{ height: Math.max(4, (d.count / maxDay) * 80) + 'px' }" :title="d.count + ' submitted'" />
            <span class="text-[11px] text-slate-400">{{ fmtDay(d.day) }}</span>
          </div>
          <p v-if="!data.overview.by_day.length" class="text-sm text-slate-500">No submissions yet.</p>
        </div>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-3">
      <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 text-sm">
        <button class="rounded-md px-3 py-1.5" :class="view === 'pending' ? 'bg-indigo-600 text-white' : 'text-slate-600'" @click="view = 'pending'">Pending students ({{ data.pending.length }})</button>
        <button class="rounded-md px-3 py-1.5" :class="view === 'matrix' ? 'bg-indigo-600 text-white' : 'text-slate-600'" @click="view = 'matrix'">By teacher</button>
      </div>
      <input v-model="search" placeholder="Search…" class="w-56 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <select v-model="grade" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <option value="">All grades</option>
        <option v-for="g in grades" :key="g" :value="g">Grade {{ g }}</option>
      </select>
    </div>

    <div class="overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
      <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
      <div v-else-if="view === 'pending'" class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Section</th><th class="px-4 py-3">Teachers still to evaluate</th><th class="px-4 py-3" /></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="s in displayed" :key="s.student_id">
            <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ s.name }}</div><div class="text-xs text-slate-400">{{ s.pisay_id }}</div></td>
            <td class="px-4 py-3 text-slate-600">G{{ s.grade_level }} {{ s.section }}</td>
            <td class="px-4 py-3 text-slate-600"><span v-for="t in s.tasks" :key="t.task_id" class="mr-1.5 inline-block rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ t.teacher }} · {{ t.subject }}</span></td>
            <td class="px-4 py-3 text-right"><button v-if="editable" class="text-xs font-medium text-slate-500 underline hover:text-slate-700" @click="excusing = { student: s }">Excuse</button></td>
          </tr>
        </tbody>
      </table></div>
      <div v-else class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Teacher</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Section</th><th class="px-4 py-3">Progress</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in displayed" :key="`${r.teacher_id}-${r.subject_id}-${r.section_id}`">
            <td class="px-4 py-3 font-medium text-slate-800">{{ r.teacher }}</td>
            <td class="px-4 py-3 text-slate-600">{{ r.subject }}</td>
            <td class="px-4 py-3 text-slate-600">G{{ r.grade_level }} {{ r.section }}</td>
            <td class="px-4 py-3">
              <div class="flex items-center gap-3"><div class="h-1.5 w-28 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: pct(r.submitted + r.excused, r.total) + '%' }" /></div>
                <span class="text-xs text-slate-500">{{ r.submitted + r.excused }} / {{ r.total }}</span></div>
            </td>
          </tr>
        </tbody>
      </table></div>
      <p v-if="!loading && !list.length" class="p-6 text-center text-sm text-slate-500">Nothing to show.</p>
    </div>

    <div v-if="totalPages > 1" class="flex items-center justify-end gap-2 text-sm">
      <button :disabled="page === 1" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page--">Previous</button>
      <span class="text-slate-500">Page {{ page }} of {{ totalPages }}</span>
      <button :disabled="page === totalPages" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page++">Next</button>
    </div>

    <div v-if="excusing" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4" @click.self="excusing = null">
      <form class="w-full max-w-sm space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="confirmExcuse">
        <h2 class="text-lg font-semibold text-slate-900">Excuse evaluation</h2>
        <p class="text-sm text-slate-600">Excused evaluations count as done (e.g. absent, withdrawn, exempt).</p>
        <input v-model="reason" required maxlength="255" placeholder="Reason" class="app-input" />
        <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="excusing = null">Cancel</button>
          <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Excuse</button>
        </div>
      </form>
    </div>
  </div>
</template>
