<script setup>
import { router } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import IHeatShell from './Partials/IHeatShell.vue'
import { STATUS, index2, categoryColor } from './Partials/labels.js'
import { ArrowDownTrayIcon, DocumentTextIcon, InboxIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  abilities: { type: Object, required: true },
  cycles:    { type: Array, default: () => [] },
  cycle:     { type: Object, default: null },
  divisions: { type: Array, default: () => [] },
  totals:    { type: Object, required: true },
})

const pick = (id) => router.get(route('iheat.reports.index'), { cycle: id }, { preserveScroll: true, replace: true })
const link = (format) => route('iheat.reports.roster', { cycle: props.cycle?.id, format })
const stats = [
  { key: 'approved', label: 'Approved', tone: 'text-slate-900' },
  { key: 'high', label: 'High Risk', tone: 'text-red-700' },
  { key: 'low', label: 'Low Risk', tone: 'text-emerald-700' },
  { key: 'pending', label: 'Not yet final', tone: 'text-amber-700' },
]
</script>

<template>
  <IHeatShell active="reports" :abilities="abilities">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-center gap-2">
        <label class="text-sm font-medium text-slate-700" for="iheat-cycle">Cycle</label>
        <select id="iheat-cycle" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" :value="cycle?.id" @change="pick($event.target.value)">
          <option v-for="c in cycles" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
      </div>
      <div v-if="cycle && divisions.length" class="flex flex-wrap gap-2">
        <a :href="link('pdf')" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2"><DocumentTextIcon class="h-4 w-4" aria-hidden="true" /> Roster (PDF)</a>
        <a :href="link('xlsx')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"><ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" /> Excel</a>
      </div>
    </div>

    <p class="-mt-2 text-[13px] text-slate-500">Totals count approved assessments only. Anything still with the committee is listed as not yet final. Use the PDF link on an approved row for that employee’s final result.</p>

    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
      <div v-for="s in stats" :key="s.key" class="rounded-xl border border-slate-200 bg-white p-4">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ s.label }}</p>
        <p class="mt-1 text-3xl font-semibold tabular-nums" :class="s.tone">{{ totals[s.key] }}</p>
      </div>
    </div>

    <div v-if="!divisions.length" class="rounded-xl border border-slate-200 bg-white p-10 text-center">
      <InboxIcon class="mx-auto h-8 w-8 text-slate-300" aria-hidden="true" />
      <p class="mt-2 text-sm font-medium text-slate-700">Nothing to report yet</p>
      <p class="text-sm text-slate-500">Submitted assessments for {{ cycle?.name ?? 'a cycle' }} appear here.</p>
    </div>

    <section v-for="d in divisions" :key="d.name" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <header class="flex flex-wrap items-baseline justify-between gap-2 border-b border-slate-100 px-5 py-3">
        <h2 class="text-sm font-semibold text-slate-900">{{ d.name }}</h2>
        <p class="text-xs text-slate-500">{{ d.approved }} approved · {{ d.high }} high · {{ d.low }} low · {{ d.pending }} not yet final</p>
      </header>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[40rem] text-sm">
          <thead class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <tr><th class="px-5 py-2">Employee</th><th class="px-2 py-2 text-center">A</th><th class="px-2 py-2 text-center">B</th><th class="px-2 py-2 text-center">C</th><th class="px-2 py-2 text-center">D</th><th class="px-2 py-2 text-center">E</th><th class="px-3 py-2">Index</th><th class="px-3 py-2">Result</th><th class="px-5 py-2"><span class="sr-only">PDF</span></th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in d.rows" :key="r.id">
              <td class="px-5 py-2.5"><p class="font-medium text-slate-900">{{ r.name }}</p><p class="text-xs text-slate-500">{{ r.position }} · {{ r.workstation }}</p></td>
              <td v-for="k in ['a','b','c','d','e']" :key="k" class="px-2 py-2.5 text-center tabular-nums text-slate-700">{{ r[k] }}</td>
              <td class="px-3 py-2.5 font-semibold tabular-nums text-slate-900">{{ index2(r.index) }}</td>
              <td class="px-3 py-2.5"><AppBadge :color="r.category ? categoryColor(r.category) : STATUS[r.status].color">{{ r.category ?? STATUS[r.status].label }}</AppBadge></td>
              <td class="px-5 py-2.5 text-right"><a v-if="r.status === 'approved'" :href="route('iheat.reports.assessment', r.id)" target="_blank" rel="noopener" class="text-xs font-semibold text-indigo-700 hover:underline">PDF</a></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </IHeatShell>
</template>
