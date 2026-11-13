<script setup>
import { ref, reactive, computed } from 'vue'
import HazardShell from './Partials/HazardShell.vue'
import RiskLevelModal from './Partials/RiskLevelModal.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { MagnifyingGlassIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ rows: Array, can_manage: Boolean })

const search = ref('')
const level = ref('')

const label = (l) => ({ low: 'Low', high: 'High', for_certification: 'For Certification' }[l] ?? 'Not Certified')
const color = (l) => ({ low: 'green', high: 'red', for_certification: 'amber' }[l] ?? 'orange')
const fmt = (v) => (v ? new Date(`${v}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—')

const counts = computed(() => {
  const c = { low: 0, high: 0, for_certification: 0, none: 0 }
  props.rows.forEach((r) => { c[r.risk_level ?? 'none']++ })
  return c
})

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.rows.filter((r) =>
    (!level.value || (r.risk_level ?? 'none') === level.value)
    && (!q || `${r.name} ${r.position ?? ''}`.toLowerCase().includes(q))
  )
})

const modal = reactive({ show: false, row: null })
const open = (row) => { modal.row = row; modal.show = true }
</script>

<template>
  <HazardShell title="Risk Levels" subtitle="DOST-approved hazard risk level of each Plantilla employee, with certification history." active="risk">
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
      <button v-for="[key, text] in [['low', 'Low'], ['high', 'High'], ['for_certification', 'For certification'], ['none', 'Not certified']]" :key="key" type="button"
        class="rounded-xl border bg-white px-4 py-3 text-left transition-colors hover:border-indigo-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        :class="level === key ? 'border-indigo-500 ring-1 ring-indigo-500' : 'border-slate-200'"
        @click="level = level === key ? '' : key">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ text }}</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums" :class="key === 'none' && counts.none ? 'text-orange-600' : 'text-slate-900'">{{ counts[key] }}</p>
      </button>
    </div>

    <AppFilterBar :result-label="`${filtered.length} of ${rows.length} employee(s)`">
      <div class="min-w-[16rem]">
        <label class="app-label">Search</label>
        <div class="relative">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="search" type="search" placeholder="Name or position" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-8 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400" />
        </div>
      </div>
    </AppFilterBar>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
              <th class="px-4 py-2.5 text-left">Employee</th>
              <th class="px-3 py-2.5 text-left">Category</th>
              <th class="px-3 py-2.5 text-left">Risk level</th>
              <th class="px-3 py-2.5 text-left">Effective</th>
              <th class="px-3 py-2.5 text-left">Certificate / SO</th>
              <th class="px-3 py-2.5"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in filtered" :key="r.user_id" class="hover:bg-slate-50">
              <td class="px-4 py-2.5">
                <p class="font-medium text-slate-900">{{ r.name }}</p>
                <p class="text-xs text-slate-500">{{ r.position }}</p>
              </td>
              <td class="px-3 py-2.5 text-slate-600">{{ r.category }}</td>
              <td class="px-3 py-2.5"><AppBadge :color="color(r.risk_level)">{{ label(r.risk_level) }}</AppBadge></td>
              <td class="px-3 py-2.5 tabular-nums text-slate-600">{{ fmt(r.effective_date) }}</td>
              <td class="px-3 py-2.5 text-slate-600">{{ r.certificate_reference ?? '—' }}</td>
              <td class="px-3 py-2.5 text-right">
                <button type="button" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-800" @click="open(r)">
                  <PencilSquareIcon v-if="can_manage" class="h-3.5 w-3.5" />
                  {{ can_manage ? 'Update' : 'History' }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <EmptyState v-if="!filtered.length" title="No employees match" subtitle="Try a different search or filter." />
    </div>

    <RiskLevelModal :show="modal.show" :row="modal.row" :can-manage="can_manage" @close="modal.show = false" />
  </HazardShell>
</template>
