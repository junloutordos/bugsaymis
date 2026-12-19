<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import IHeatShell from './Partials/IHeatShell.vue'
import HowItWorks from './Partials/HowItWorks.vue'
import { STATUS, dateText, index2, categoryColor } from './Partials/labels.js'
import { MagnifyingGlassIcon, InboxIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  abilities: { type: Object, required: true },
  cycle:     { type: Object, default: null },
  cycles:    { type: Array, default: () => [] },
  filters:   { type: Object, default: () => ({}) },
  counts:    { type: Object, default: () => ({}) },
  rows:      { type: Array, default: () => [] },
})

const q = ref(props.filters.q ?? '')
const mineOnly = ref(false)
const needsMe = computed(() => props.rows.filter((r) => r.needs_me).length)
const shown = computed(() => (mineOnly.value ? props.rows.filter((r) => r.needs_me) : props.rows))

function go(extra = {}) {
  router.get(route('iheat.review.index'), { cycle: props.cycle?.id, status: props.filters.status, q: q.value || undefined, ...extra }, { preserveScroll: true, preserveState: true, replace: true })
}
const setStatus = (s) => { mineOnly.value = false; go({ status: s || undefined }) }
const chips = computed(() => [
  { key: null, label: 'All', n: props.counts.all ?? 0 },
  { key: 'submitted', label: 'Submitted', n: props.counts.submitted ?? 0 },
  { key: 'under_review', label: 'Under review', n: props.counts.under_review ?? 0 },
  { key: 'returned', label: 'Returned', n: props.counts.returned ?? 0 },
  { key: 'approved', label: 'Approved', n: props.counts.approved ?? 0 },
  { key: 'declined', label: 'Declined', n: props.counts.declined ?? 0 },
])
const result = (r) => (r.final_index ?? r.declared_index)
</script>

<template>
  <IHeatShell active="review" :abilities="abilities">
    <HowItWorks variant="committee" />

    <div class="flex flex-wrap items-center gap-2" role="toolbar" aria-label="Filter assessments">
      <button v-for="c in chips" :key="String(c.key)" type="button"
        class="rounded-full border px-3 py-1 text-[12.5px] font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        :class="!mineOnly && (filters.status ?? null) === c.key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'"
        @click="setStatus(c.key)">{{ c.label }} · {{ c.n }}</button>
      <button type="button" class="rounded-full border px-3 py-1 text-[12.5px] font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        :class="mineOnly ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-amber-200 bg-amber-50 text-amber-800 hover:border-amber-300'" @click="mineOnly = !mineOnly">Needs my review · {{ needsMe }}</button>

      <div class="ml-auto flex items-center gap-2">
        <select v-if="cycles.length > 1" class="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" :value="cycle?.id" aria-label="Cycle" @change="go({ cycle: $event.target.value })">
          <option v-for="c in cycles" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
        <form class="relative" @submit.prevent="go()">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-2.5 top-2 h-4 w-4 text-slate-400" aria-hidden="true" />
          <input v-model="q" type="search" placeholder="Search employee" aria-label="Search employee" class="w-44 rounded-lg border border-slate-200 bg-white py-1.5 pl-8 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </form>
      </div>
    </div>

    <div v-if="!shown.length" class="rounded-xl border border-slate-200 bg-white p-10 text-center">
      <InboxIcon class="mx-auto h-8 w-8 text-slate-300" aria-hidden="true" />
      <p class="mt-2 text-sm font-medium text-slate-700">{{ cycle ? 'No assessments to show' : 'No cycle yet' }}</p>
      <p class="text-sm text-slate-500">{{ cycle ? 'Submitted self-assessments appear here for review.' : 'HR opens a cycle from the Rubric & Cycles tab.' }}</p>
    </div>

    <!-- Desktop table -->
    <div v-else class="hidden overflow-hidden rounded-xl border border-slate-200 bg-white md:block">
      <table class="w-full text-sm">
        <thead class="border-b border-slate-200 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Employee</th><th class="px-4 py-3">Workstation</th><th class="px-4 py-3">Index</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">Submitted</th><th class="px-4 py-3"><span class="sr-only">Open</span></th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in shown" :key="r.id" class="hover:bg-slate-50/60">
            <td class="px-4 py-3"><p class="font-semibold text-slate-900">{{ r.employee }}</p><p class="text-xs text-slate-500">{{ r.position }}<template v-if="r.division"> · {{ r.division }}</template></p></td>
            <td class="px-4 py-3 text-slate-700">{{ r.workstation }}</td>
            <td class="px-4 py-3"><b class="tabular-nums text-slate-900">{{ index2(result(r)) }}</b> <AppBadge v-if="r.category" :color="categoryColor(r.category)">{{ r.category }}</AppBadge></td>
            <td class="px-4 py-3"><AppBadge :color="STATUS[r.status].color">{{ STATUS[r.status].label }}</AppBadge><span v-if="r.needs_me" class="ml-2 whitespace-nowrap text-xs font-medium text-amber-700">Needs you</span></td>
            <td class="px-4 py-3 text-xs text-slate-500">{{ r.submitted_at ? dateText(r.submitted_at) : '—' }}</td>
            <td class="px-4 py-3 text-right"><Link :href="route('iheat.review.show', r.id)" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">Open</Link></td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Phone cards -->
    <ul v-if="shown.length" class="space-y-3 md:hidden">
      <li v-for="r in shown" :key="r.id">
        <Link :href="route('iheat.review.show', r.id)" class="block rounded-xl border border-slate-200 bg-white p-4 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0"><p class="truncate font-semibold text-slate-900">{{ r.employee }}</p><p class="truncate text-xs text-slate-500">{{ r.position }} · {{ r.workstation }}</p></div>
            <AppBadge :color="STATUS[r.status].color">{{ STATUS[r.status].label }}</AppBadge>
          </div>
          <div class="mt-2 flex items-center justify-between text-sm"><span><b class="tabular-nums">{{ index2(result(r)) }}</b> <AppBadge v-if="r.category" :color="categoryColor(r.category)">{{ r.category }}</AppBadge></span><span v-if="r.needs_me" class="text-xs font-medium text-amber-700">Needs you</span></div>
        </Link>
      </li>
    </ul>
  </IHeatShell>
</template>
