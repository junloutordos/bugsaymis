<script setup>
import { ref, computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import HazardShell from './Partials/HazardShell.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { LockClosedIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ month: String, rows: Array })

const monthValue = ref(props.month)
const search = ref('')
const category = ref('')

function applyMonth () {
  if (monthValue.value) router.get(route('hazard.dtr.index'), { month: monthValue.value }, { preserveScroll: true })
}

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.rows.filter((r) =>
    (!category.value || r.category === category.value)
    && (!q || `${r.name} ${r.position ?? ''} ${r.badge_id ?? ''}`.toLowerCase().includes(q))
  )
})

const n = (v) => (v === null || v === undefined ? '—' : Number(v))
const num = (r, key) => (r.summary ? Number(r.summary[key] ?? 0) : null)
</script>

<template>
  <HazardShell title="DTR Records" subtitle="Daily time records of the hazard roster — read only." active="dtr">
    <div class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
      <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
      <p>You are viewing DTRs for review only. Corrections, regeneration and penned-entry approval are done by HR in DTR Records. Each time you open an employee's DTR it is recorded in the audit log.</p>
    </div>

    <AppFilterBar :result-label="`${filtered.length} of ${rows.length} employee(s)`">
      <div>
        <label class="app-label">Month</label>
        <input v-model="monthValue" type="month" @change="applyMonth" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400" />
      </div>
      <div>
        <label class="app-label">Category</label>
        <select v-model="category" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400">
          <option value="">All</option>
          <option>Non-Teaching</option>
          <option>Teaching</option>
        </select>
      </div>
      <div class="min-w-[14rem]">
        <label class="app-label">Search</label>
        <div class="relative">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="search" type="search" placeholder="Name, position or badge" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-8 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400" />
        </div>
      </div>
    </AppFilterBar>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
              <th class="px-4 py-2.5 text-left">Employee</th>
              <th class="px-3 py-2.5 text-center">Present</th>
              <th class="px-3 py-2.5 text-center">Half day</th>
              <th class="px-3 py-2.5 text-center">Absent</th>
              <th class="px-3 py-2.5 text-center">Leave</th>
              <th class="px-3 py-2.5 text-center">WFH</th>
              <th class="px-3 py-2.5 text-center">Late days</th>
              <th class="px-3 py-2.5 text-right">Hours</th>
              <th class="px-3 py-2.5 text-right">Late (min)</th>
              <th class="px-3 py-2.5 text-right">Undertime (min)</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in filtered" :key="r.user_id" class="hover:bg-slate-50">
              <td class="px-4 py-2.5">
                <Link :href="route('hazard.dtr.show', { user: r.user_id, month })" class="font-medium text-slate-900 hover:text-indigo-700 hover:underline">{{ r.name }}</Link>
                <p class="text-xs text-slate-500">{{ r.position }}<span v-if="r.badge_id"> · Badge {{ r.badge_id }}</span></p>
              </td>
              <template v-if="r.summary">
                <td class="px-3 py-2.5 text-center tabular-nums">{{ num(r, 'present_count') }}</td>
                <td class="px-3 py-2.5 text-center tabular-nums">{{ num(r, 'half_day_count') }}</td>
                <td class="px-3 py-2.5 text-center tabular-nums" :class="num(r, 'absent_count') ? 'font-medium text-red-600' : 'text-slate-400'">{{ num(r, 'absent_count') }}</td>
                <td class="px-3 py-2.5 text-center tabular-nums">{{ num(r, 'on_leave_count') }}</td>
                <td class="px-3 py-2.5 text-center tabular-nums">{{ num(r, 'wfh_count') }}</td>
                <td class="px-3 py-2.5 text-center tabular-nums">{{ num(r, 'late_days') }}</td>
                <td class="px-3 py-2.5 text-right tabular-nums">{{ Number(r.summary.total_hours).toFixed(2) }}</td>
                <td class="px-3 py-2.5 text-right tabular-nums">{{ n(r.summary.total_late) }}</td>
                <td class="px-3 py-2.5 text-right tabular-nums">{{ n(r.summary.total_ut) }}</td>
              </template>
              <td v-else colspan="9" class="px-3 py-2.5 text-center text-xs text-slate-400">No DTR records this month</td>
            </tr>
          </tbody>
        </table>
      </div>
      <EmptyState v-if="!filtered.length" title="No employees match" subtitle="Try a different search or category." />
    </div>
  </HazardShell>
</template>
