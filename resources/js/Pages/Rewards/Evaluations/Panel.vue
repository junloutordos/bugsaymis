<script setup>
import { reactive } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nominations: Array })

const forms = reactive({})
function formFor(nomination) {
  if (!forms[nomination.id]) {
    const criterion_scores = nomination.award_type.criteria.map(c => ({
      criterion_id: c.id,
      score: nomination.my_scores[c.id]?.score ?? '',
      remarks: nomination.my_scores[c.id]?.remarks ?? '',
    }))
    forms[nomination.id] = useForm({ criterion_scores })
  }
  return forms[nomination.id]
}

function submit(nomination) {
  formFor(nomination).post(route('rewards.evaluations.store', nomination.id), { preserveScroll: true })
}
</script>

<template>
  <Head title="PRAISE Evaluations" />
  <AdminLayout title="PRAISE Evaluation Panel">
    <div class="max-w-4xl mx-auto space-y-6">
      <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 mb-2 tracking-tight">Evaluation Panel</h1>

      <div v-for="n in nominations" :key="n.id" class="bg-white rounded-xl ring-1 ring-slate-200/70 p-5 shadow-sm">
        <div class="flex items-center justify-between mb-3">
          <div>
            <div class="font-medium text-slate-800">{{ n.nominee?.name || 'Team nomination' }} — {{ n.award_type.name }}</div>
            <div class="text-xs text-slate-500" v-if="!n.composition_progress">{{ n.raters_complete }}/{{ n.award_type.min_evaluators }} raters complete</div>
            <div class="text-xs text-slate-500 flex gap-3" v-else>
              <span v-for="(p, role) in n.composition_progress" :key="role">{{ role.replace(/_/g, ' ') }}: {{ p.complete }}/{{ p.required }}</span>
            </div>
          </div>
        </div>

        <div v-for="c in n.award_type.criteria" :key="c.id" class="mb-3">
          <label class="text-sm text-slate-700">{{ c.weight }}% — {{ c.label }} <span class="text-xs text-slate-400">(avg: {{ n.criterion_averages[c.id] ?? '—' }})</span></label>
          <div class="flex gap-2 mt-1">
            <input type="number" min="0" max="100" v-model.number="formFor(n).criterion_scores.find(cs => cs.criterion_id === c.id).score" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-24" />
            <input v-model="formFor(n).criterion_scores.find(cs => cs.criterion_id === c.id).remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1" />
          </div>
        </div>

        <button @click="submit(n)" :disabled="formFor(n).processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium mt-2">
          Submit My Scores
        </button>
      </div>

      <p v-if="!nominations.length" class="text-sm text-slate-500">No nominations awaiting evaluation.</p>
    </div>
  </AdminLayout>
</template>
