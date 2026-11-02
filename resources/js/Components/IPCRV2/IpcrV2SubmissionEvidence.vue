<script setup>
// Read-only Submission Rating evidence for the supervisor rating an IPCR V2 (SWR-2026-0009).
// Shows what the unit head already rated Q/E/T per submitted document, and which IPCR target each
// one is tagged to. The averages are a reference only: they never fill in or change a rating.
import { computed } from 'vue'
import { DocumentCheckIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'

const props = defineProps({
  evidence: { type: Object, default: null },
})

const rows = computed(() => props.evidence?.rows ?? [])
const avg = (v) => (v == null ? '—' : Number(v).toFixed(2))
</script>

<template>
  <section v-if="evidence" data-help="ipcr-submission-evidence" class="mt-6 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-4">
      <div class="flex items-center gap-2">
        <DocumentCheckIcon class="h-5 w-5 text-indigo-600" />
        <div>
          <h2 class="text-sm font-semibold text-slate-800">Submission rating evidence</h2>
          <p class="text-xs text-slate-500">Unit-head ratings of this employee's submitted documents in the rating period. Reference only; it does not change the ratings above.</p>
        </div>
      </div>
      <div v-if="rows.length" class="flex items-center gap-3 text-xs text-slate-600">
        <span>Avg Q <b class="text-slate-800">{{ avg(evidence.averages.quality) }}</b></span>
        <span>Avg E <b class="text-slate-800">{{ avg(evidence.averages.efficiency) }}</b></span>
        <span>Avg T <b class="text-slate-800">{{ avg(evidence.averages.timeliness) }}</b></span>
      </div>
    </header>

    <p v-if="!rows.length" class="px-5 py-6 text-sm text-slate-500">No signed submission ratings fall in this rating period yet.</p>

    <div v-else class="overflow-x-auto">
      <table v-stack-table class="min-w-full text-sm">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Document</th>
            <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Submitted</th>
            <th class="px-3 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">Q</th>
            <th class="px-3 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">E</th>
            <th class="px-3 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">T</th>
            <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Tagged to</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in rows" :key="r.id">
            <td class="px-4 py-2 text-slate-800">
              {{ r.document }}<span v-if="r.subject"> · {{ r.subject }}</span>
              <span class="ml-1 text-xs text-slate-400">Q{{ r.quarter }}</span>
              <p v-if="r.remarks" class="text-xs text-slate-500">{{ r.remarks }}</p>
            </td>
            <td class="whitespace-nowrap px-4 py-2 text-slate-600">{{ r.date }} {{ r.time }}</td>
            <td class="px-3 py-2 text-center font-medium">{{ r.quality }}</td>
            <td class="px-3 py-2 text-center font-medium">{{ r.efficiency }}</td>
            <td class="px-3 py-2 text-center font-medium">{{ r.timeliness }}</td>
            <td class="px-4 py-2">
              <div v-if="r.tags.length" class="flex flex-wrap gap-1">
                <AppBadge v-for="t in r.tags" :key="t.type + t.id" :color="t.type === 'core' ? 'indigo' : 'blue'">{{ t.label }}</AppBadge>
              </div>
              <span v-else class="text-xs text-slate-400">Not tagged</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
