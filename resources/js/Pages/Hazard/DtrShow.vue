<script setup>
import { ref, computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import HazardShell from './Partials/HazardShell.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { ChevronLeftIcon, ChevronRightIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ employee: Object, month: String, days: Array, summary: Object })

const monthValue = ref(props.month)
const go = (m) => router.get(route('hazard.dtr.show', { user: props.employee.id }), { month: m }, { preserveScroll: true })
function shift (delta) {
  const [y, m] = props.month.split('-').map(Number)
  const d = new Date(y, m - 1 + delta, 1)
  go(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`)
}

const monthLabel = computed(() => {
  const [y, m] = props.month.split('-').map(Number)
  return new Date(y, m - 1, 1).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
})
const dateLabel = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })

const STATUS = {
  present:  ['Present', 'green'],
  half_day: ['Half day', 'amber'],
  absent:   ['Absent', 'red'],
  on_leave: ['Leave', 'blue'],
  holiday:  ['Holiday', 'slate'],
  wfh:      ['WFH', 'purple'],
  on_official_business: ['Official business', 'indigo'],
  on_study_leave: ['Study leave', 'indigo'],
}
const statusOf = (s) => STATUS[s] ?? [String(s ?? '—'), 'slate']
const isRest = (d) => d.day_type?.startsWith('rest_day')

const tiles = computed(() => [
  ['Present', props.summary.present], ['Half day', props.summary.half_day], ['Absent', props.summary.absent],
  ['Leave', props.summary.on_leave], ['WFH', props.summary.wfh], ['Hours', Number(props.summary.total_hours).toFixed(2)],
  ['Late (min)', props.summary.total_late], ['Undertime (min)', props.summary.total_ut],
])
const mins = (v) => (Number(v) > 0 ? Math.round(Number(v)) : '—')
</script>

<template>
  <HazardShell :title="employee.name" :subtitle="`${employee.position ?? 'No position'}${employee.badge_id ? ' · Badge ' + employee.badge_id : ''}`" active="dtr">
    <template #actions>
      <Link :href="route('hazard.dtr.index', { month })" class="text-sm font-medium text-indigo-600 hover:text-indigo-800">All employees</Link>
      <button type="button" class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50" aria-label="Previous month" @click="shift(-1)"><ChevronLeftIcon class="h-4 w-4" /></button>
      <input v-model="monthValue" type="month" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400" aria-label="Month" @change="monthValue && go(monthValue)" />
      <button type="button" class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50" aria-label="Next month" @click="shift(1)"><ChevronRightIcon class="h-4 w-4" /></button>
    </template>

    <div class="flex items-center gap-2 text-xs text-slate-500">
      <LockClosedIcon class="h-3.5 w-3.5" /> Read-only view · {{ monthLabel }}. Corrections are made by HR in DTR Records.
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-8">
      <div v-for="[label, value] in tiles" :key="label" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5">
        <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ label }}</p>
        <p class="mt-0.5 text-lg font-semibold tabular-nums text-slate-900">{{ value }}</p>
      </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead>
            <tr class="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
              <th class="px-4 py-2.5 text-left">Date</th>
              <th class="px-3 py-2.5 text-left">Status</th>
              <th class="px-3 py-2.5 text-left">Official time</th>
              <th class="px-3 py-2.5 text-center">AM in</th>
              <th class="px-3 py-2.5 text-center">AM out</th>
              <th class="px-3 py-2.5 text-center">PM in</th>
              <th class="px-3 py-2.5 text-center">PM out</th>
              <th class="px-3 py-2.5 text-left">Gate pass (actual)</th>
              <th class="px-3 py-2.5 text-right">Hours</th>
              <th class="px-3 py-2.5 text-right">Late</th>
              <th class="px-3 py-2.5 text-right">Under</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="d in days" :key="d.date" :class="isRest(d) ? 'bg-slate-50/60 text-slate-400' : ''">
              <td class="whitespace-nowrap px-4 py-2 font-medium" :class="isRest(d) ? '' : 'text-slate-800'">{{ dateLabel(d.date) }}</td>
              <td class="px-3 py-2">
                <AppBadge :color="statusOf(d.status)[1]">{{ statusOf(d.status)[0] }}</AppBadge>
                <span v-if="d.detail" class="ml-1.5 text-xs text-slate-500">{{ d.detail }}</span>
                <span v-if="d.penned_pending" class="ml-1.5 text-xs text-amber-700">penned entry pending</span>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-xs text-slate-500">{{ d.official_time ?? '—' }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-center tabular-nums">{{ d.time_in_am ?? '—' }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-center tabular-nums">{{ d.time_out_am ?? '—' }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-center tabular-nums">{{ d.time_in_pm ?? '—' }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-center tabular-nums">{{ d.time_out_pm ?? '—' }}</td>
              <td class="px-3 py-2 text-xs tabular-nums">
                <template v-if="d.gatepasses.length"><p v-for="g in d.gatepasses" :key="g" class="whitespace-nowrap">{{ g }}</p></template>
                <span v-else class="text-slate-300">—</span>
              </td>
              <td class="px-3 py-2 text-right tabular-nums">{{ d.hours_worked ? d.hours_worked.toFixed(2) : '—' }}</td>
              <td class="px-3 py-2 text-right tabular-nums" :class="d.late_minutes > 0 ? 'text-amber-700' : ''">{{ mins(d.late_minutes) }}</td>
              <td class="px-3 py-2 text-right tabular-nums" :class="d.undertime_minutes > 0 ? 'text-amber-700' : ''">{{ mins(d.undertime_minutes) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <EmptyState v-if="!days.length" title="No DTR records for this month" />
    </div>
  </HazardShell>
</template>
