<script setup>
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'
import UnitFollowUpPanel from './Partials/UnitFollowUpPanel.vue'

const props = defineProps({ periods: Array, selected: Object, data: Object, unit_mean: Number, followups: Object })
const panel = ref(null)
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const choose = (e) => e.target.value && router.get(route('unit-evaluations.show', e.target.value))
</script>

<template>
  <Head title="Unit Evaluation Results" />
  <AdminLayout title="Unit Evaluation Results">
    <div class="mx-auto max-w-6xl space-y-6">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Unit Evaluation Results</h1>
          <p class="mt-1 text-sm text-slate-500">Released student evaluations of the teachers in your academic unit.</p>
        </div>
        <select class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" :value="selected?.id ?? ''" @change="choose">
          <option value="" disabled>Choose a period…</option>
          <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <p v-if="!selected" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">Choose an evaluation period to see your unit's released results.</p>

      <template v-else>
        <div class="flex items-center justify-between rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
          <div><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Unit mean</div><div class="text-2xl font-semibold text-slate-900">{{ fmt(unit_mean) }}</div></div>
          <div class="flex flex-wrap gap-2">
            <a :href="route('unit-evaluations.consolidated', selected.id)" target="_blank" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50"><ArrowDownTrayIcon class="h-4 w-4" /> Unit summary PDF</a>
            <a :href="route('unit-evaluations.consolidated', selected.id) + '?comments=1'" target="_blank" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50"><ArrowDownTrayIcon class="h-4 w-4" /> Unit summary + comments</a>
          </div>
        </div>

        <div v-for="u in data.units" :key="u.name" class="overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
          <div class="bg-slate-50 px-4 py-2.5 text-sm font-semibold text-slate-800">{{ u.name }}</div>
          <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
            <thead class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-2">Teacher</th><th class="px-4 py-2">Subject</th><th class="px-4 py-2">Grade</th><th class="px-4 py-2">Respondents</th><th class="px-4 py-2 text-right">GWA</th><th class="px-4 py-2">Follow-up</th><th class="px-4 py-2" /></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="r in u.rows" :key="r.result_id">
                <td class="px-4 py-2.5 font-medium text-slate-800">{{ r.teacher }}</td><td class="px-4 py-2.5 text-slate-600">{{ r.subject }}</td>
                <td class="px-4 py-2.5 text-slate-600">{{ r.grade_level }}</td><td class="px-4 py-2.5 text-slate-600">{{ r.respondents }}</td>
                <td class="px-4 py-2.5 text-right font-semibold" :class="r.low ? 'text-rose-600' : 'text-slate-900'">{{ fmt(r.gwa) }}</td>
                <td class="px-4 py-2.5 text-xs text-slate-600">
                  <span v-if="followups?.[r.teacher_id]" class="mr-2">{{ (followups[r.teacher_id].conference_status ?? '—').replace('_', ' ') }} · plan {{ (followups[r.teacher_id].plan_status ?? '—').replace('_', ' ') }}</span>
                  <button class="font-medium text-indigo-600 hover:underline" @click="panel = { id: r.teacher_id, name: r.teacher }">Open</button>
                </td>
                <td class="px-4 py-2.5 text-right"><a :href="route('unit-evaluations.result', [selected.id, r.result_id])" target="_blank" class="text-xs font-medium text-indigo-600 hover:underline">Result sheet</a></td>
              </tr>
            </tbody>
          </table></div>
        </div>
        <p v-if="!data.units.length" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">No results for your unit have been released for this period.</p>
      </template>
      <UnitFollowUpPanel v-if="panel" :period-id="selected.id" :teacher-id="panel.id" :name="panel.name" @close="panel = null" />
    </div>
  </AdminLayout>
</template>
