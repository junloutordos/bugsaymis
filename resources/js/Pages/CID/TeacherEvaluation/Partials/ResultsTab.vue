<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import ResultDrawer from './ResultDrawer.vue'

const props = defineProps({ period: Object })
const PER_PAGE = 15

const rows = ref([])
const loading = ref(true)
const search = ref('')
const unit = ref('')
const page = ref(1)
const selected = ref(null)

async function load() {
  loading.value = true
  const { data } = await axios.get(route('cid.teacher-evaluations.results', props.period.id))
  rows.value = data.results
  loading.value = false
}
onMounted(load)
defineExpose({ load })

const units = computed(() => [...new Set(rows.value.map((r) => r.unit).filter(Boolean))].sort())
const filtered = computed(() => rows.value.filter((r) =>
  (!unit.value || r.unit === unit.value) &&
  (!search.value || `${r.teacher} ${r.subject}`.toLowerCase().includes(search.value.toLowerCase()))))
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch([search, unit], () => { page.value = 1 })

const fmt = (n) => Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
</script>

<template>
  <div class="space-y-4">
    <p v-if="period.status !== 'finalized'" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
      Results are computed when the period is finalized. Close the evaluation, then choose “Finalize results”.
    </p>
    <template v-else>
      <div class="flex flex-wrap gap-3">
        <input v-model="search" placeholder="Search teacher or subject…" class="w-64 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <select v-model="unit" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="">All units</option>
          <option v-for="u in units" :key="u" :value="u">{{ u }}</option>
        </select>
      </div>

      <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
        <table v-else class="w-full text-sm">
          <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <tr><th class="px-4 py-3">Teacher</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Grade</th><th class="px-4 py-3">Respondents</th><th class="px-4 py-3 text-right">GWA</th><th class="px-4 py-3">Remarks</th><th class="px-4 py-3">Status</th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in displayed" :key="r.id" class="cursor-pointer hover:bg-slate-50" @click="selected = r.id">
              <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ r.teacher }}</div><div class="text-xs text-slate-400">{{ r.unit }}</div></td>
              <td class="px-4 py-3 text-slate-600">{{ r.subject }}</td>
              <td class="px-4 py-3 text-slate-600">{{ r.grade_level }}</td>
              <td class="px-4 py-3 text-slate-600">{{ r.respondents }} / {{ r.enrolled }}
                <span v-if="r.small" class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700" title="Comments are hidden from the teacher below the minimum respondents">small class</span></td>
              <td class="px-4 py-3 text-right font-semibold" :class="r.low ? 'text-rose-600' : 'text-slate-900'">{{ fmt(r.gwa) }}</td>
              <td class="px-4 py-3 text-xs capitalize text-slate-600">{{ r.remarks_status }}</td>
              <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="r.released ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">{{ r.released ? `Released v${r.release_version}` : 'Not released' }}</span></td>
            </tr>
          </tbody>
        </table>
        <p v-if="!loading && !filtered.length" class="p-6 text-center text-sm text-slate-500">No results.</p>
      </div>

      <div v-if="totalPages > 1" class="flex items-center justify-end gap-2 text-sm">
        <button :disabled="page === 1" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page--">Previous</button>
        <span class="text-slate-500">Page {{ page }} of {{ totalPages }}</span>
        <button :disabled="page === totalPages" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page++">Next</button>
      </div>
    </template>
    <ResultDrawer v-if="selected" :period-id="period.id" :result-id="selected" @close="selected = null" @changed="load" />
  </div>
</template>
