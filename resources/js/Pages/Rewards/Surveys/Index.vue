<script setup>
import { Head, useForm, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({ nomination: Object, criteria: Array, school_year_resolved: Boolean })

const addForms = {}
function addForm(criterionId) {
  if (!addForms[criterionId]) {
    addForms[criterionId] = useForm({ respondent_type: 'user', student_id: '', user_id: '', rater_source: '' })
  }
  return addForms[criterionId]
}

function addRespondent(criterionId) {
  addForm(criterionId).post(route('rewards.surveys.respondents.store', [props.nomination.id, criterionId]), {
    preserveScroll: true,
    onSuccess: () => { addForm(criterionId).reset() },
  })
}

function addSuggested(criterionId, studentId, raterSource) {
  useForm({ respondent_type: 'student', student_id: studentId, rater_source: raterSource }).post(
    route('rewards.surveys.respondents.store', [props.nomination.id, criterionId]),
    { preserveScroll: true }
  )
}

async function removeRespondent(rosterId) {
  if (!(await confirmDelete('This person will be removed from the survey roster.', { title: 'Remove respondent?', confirmText: 'Remove' }))) return
  router.delete(route('rewards.survey-rosters.destroy', rosterId), { preserveScroll: true })
}
</script>

<template>
  <Head title="Survey Rosters" />
  <AdminLayout title="PRAISE Survey Rosters">
    <div class="max-w-3xl mx-auto space-y-6">
      <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Survey Rosters — {{ nomination.award_type.name }}</h1>

      <div v-for="entry in criteria" :key="entry.criterion.id" class="bg-white rounded-xl ring-1 ring-slate-200/70 p-5 shadow-sm">
        <div class="flex items-center justify-between mb-3">
          <h2 class="font-heading text-sm font-semibold text-slate-900">{{ entry.criterion.label }}</h2>
          <span class="text-xs text-slate-500">{{ entry.progress.responded }}/{{ entry.progress.total }} responded</span>
        </div>

        <div v-if="entry.suggested_student_ids.length" class="mb-4 bg-slate-50 rounded p-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Suggested roster ({{ entry.suggested_student_ids.length }} students)</p>
          <button
            v-for="sid in entry.suggested_student_ids.filter(id => !entry.roster.some(r => r.student_id === id))"
            :key="sid"
            type="button"
            @click="addSuggested(entry.criterion.id, sid, entry.suggested_rater_source)"
            class="text-xs bg-white border border-slate-200 rounded px-2 py-1 mr-1 mb-1 hover:bg-indigo-50"
          >
            + Student #{{ sid }}
          </button>
        </div>

        <ul class="text-sm text-slate-600 space-y-1 mb-3">
          <li v-for="row in entry.roster" :key="row.id" class="flex items-center justify-between">
            <span>
              <span v-if="row.respondent_type === 'student'">Student #{{ row.student_id }}</span>
              <span v-else>{{ row.user?.name }}<template v-if="row.rater_source"> ({{ row.rater_source.replace('_', ' ') }})</template></span>
            </span>
            <button type="button" @click="removeRespondent(row.id)" class="text-slate-400 hover:text-red-600 text-xs">Remove</button>
          </li>
        </ul>

        <div class="flex gap-2 border-t border-slate-100 pt-3">
          <input v-model.number="addForm(entry.criterion.id).user_id" type="number" placeholder="User ID" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-28" />
          <input v-model="addForm(entry.criterion.id).rater_source" placeholder="rater_source (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-40" />
          <button type="button" @click="addRespondent(entry.criterion.id)" class="bg-indigo-600 hover:bg-indigo-700 text-white px-3 py-2 rounded-lg text-sm font-medium">Add User</button>
        </div>
      </div>

      <p v-if="!criteria.length" class="text-sm text-slate-500">This award type has no survey-collected criteria.</p>
    </div>
  </AdminLayout>
</template>
