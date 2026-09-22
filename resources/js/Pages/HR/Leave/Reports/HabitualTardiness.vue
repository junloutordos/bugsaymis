<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { TH, TH_END, TD } from '@/Composables/useTableClasses'
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  rows:    { type: Array, default: () => [] },
  year:    Number,
  years:   Array,
  filters: Object,
})

const year = ref(props.filters?.year ?? props.year)
const isLoading = ref(false)

const applyFilters = () => {
  isLoading.value = true
  router.get(route('hr.reports.leave-credits.habitual-tardiness'), { year: year.value }, {
    preserveState: true, replace: true, onFinish: () => { isLoading.value = false },
  })
}

const monthName = (m) => new Date(2000, m - 1, 1).toLocaleDateString('en-PH', { month: 'short' })
const triggerLabel = { semester: '2+ months, same semester', consecutive: '2 consecutive months' }
</script>

<template>
  <Head title="Habitual Tardiness Watchlist" />
  <AdminLayout title="Habitual Tardiness Watchlist">
    <div class="space-y-6">
      <AppPageHeader
        title="Habitual Tardiness Watchlist"
        subtitle="Employees who hit 10+ late days in a month, repeated per CSC MC 23 s.1998 — for HR review; no automated action is taken."
      />

      <AppFilterBar>
        <div class="flex items-center gap-2">
          <label class="text-sm text-slate-500 font-medium">Year:</label>
          <select v-model="year" @change="applyFilters"
                  class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
          </select>
        </div>
      </AppFilterBar>

      <AppCard :padded="false">
        <AppTable :is-empty="rows.length === 0" :skeleton-cols="4" :card="false">
          <template #head>
            <tr>
              <th :class="TH">Employee</th>
              <th :class="TH">Trigger</th>
              <th :class="TH">Qualifying Months</th>
              <th :class="TH_END">Days Late</th>
            </tr>
          </template>

          <tr v-for="r in rows" :key="r.user.id" class="hover:bg-amber-50/40">
            <td :class="TD">
              <p class="font-medium text-slate-800">{{ r.user.name }}</p>
              <p class="text-xs text-slate-400">{{ r.user.emp_category }}</p>
            </td>
            <td :class="TD">
              <AppBadge color="amber"><ExclamationTriangleIcon class="h-3.5 w-3.5 inline" /> {{ triggerLabel[r.trigger] }}</AppBadge>
            </td>
            <td :class="TD">
              <span v-for="m in r.months" :key="m.month" class="inline-block mr-2 text-xs">
                {{ monthName(m.month) }} ({{ m.days_late }}d)
              </span>
            </td>
            <td :class="[TD, 'text-right font-mono']">{{ r.months.reduce((s, m) => s + m.days_late, 0) }}</td>
          </tr>

          <template #empty>
            <EmptyState title="No one on the watchlist for this year" description="No employee has met the CSC MC 23 threshold in two qualifying months." />
          </template>
        </AppTable>
      </AppCard>

      <p class="text-xs text-slate-400">
        CSC Memorandum Circular No. 23, s. 1998 — an employee is habitually tardy at 10 or more late days in a month, repeated in
        at least two months within the same semester (Jan–Jun or Jul–Dec) or in two consecutive months.
      </p>
    </div>
  </AdminLayout>
</template>
