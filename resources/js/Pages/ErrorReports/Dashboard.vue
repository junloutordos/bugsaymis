<template>
  <Head title="Error Reports Dashboard" />
  <AdminLayout title="Error Reports Dashboard">
    <div class="space-y-6">

      <AppPageHeader title="Error Reports Dashboard" subtitle="Trends, workload, and hotspots across all reported bugs" />

      <!-- Date range filter -->
      <AppFilterBar>
        <input v-model="dateFrom" type="date" :disabled="isAllTime"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent disabled:bg-slate-50 disabled:text-slate-400" />
        <span class="text-xs text-slate-400">to</span>
        <input v-model="dateTo" type="date" :disabled="isAllTime"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent disabled:bg-slate-50 disabled:text-slate-400" />

        <template #actions>
          <AppButton size="sm" variant="secondary" @click="viewAllTime">All Time</AppButton>
          <AppButton size="sm" @click="applyRange">Apply</AppButton>
          <a :href="printSummaryUrl" target="_blank" rel="noopener"
            class="text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            Print Summary
          </a>
          <a :href="route('error-reports.index')" class="text-xs font-medium text-indigo-600 hover:underline">
            View All Reports →
          </a>
        </template>
      </AppFilterBar>

      <!-- Stat cards -->
      <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-slate-800">{{ stats.summary.total }}</p>
            <p class="text-xs text-slate-500">Total</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-danger-600">{{ stats.summary.open }}</p>
            <p class="text-xs text-slate-500">Open</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-warning-600">{{ stats.summary.in_progress }}</p>
            <p class="text-xs text-slate-500">In Progress</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-success-600">{{ stats.summary.resolved }}</p>
            <p class="text-xs text-slate-500">Resolved</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-danger-700">{{ stats.summary.critical_or_high_open }}</p>
            <p class="text-xs text-slate-500">Critical/High Open</p>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3">
            <p class="text-2xl font-bold text-slate-800">{{ stats.summary.avg_resolution_hours ?? '—' }}<span v-if="stats.summary.avg_resolution_hours" class="text-sm font-normal text-slate-400">h</span></p>
            <p class="text-xs text-slate-500">Avg. Resolution Time</p>
          </div>
        </AppCard>
      </div>

      <!-- Trend + breakdowns -->
      <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <AppCard class="lg:col-span-2">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Reports Filed Over Time</p>
          <div class="h-64"><Line :data="trendData" :options="lineOptions" /></div>
        </AppCard>
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">By Status</p>
          <div class="h-40"><Doughnut :data="statusData" :options="doughnutOptions" /></div>
        </AppCard>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">By Priority</p>
          <div class="h-56"><Bar :data="priorityData" :options="barOptions" /></div>
        </AppCard>
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Top Reported Pages</p>
          <ul class="space-y-2">
            <li v-for="p in stats.top_pages" :key="p.page_url" class="flex items-center justify-between text-sm">
              <span class="text-slate-600 truncate max-w-[70%]" :title="p.page_url">{{ p.page_url }}</span>
              <span class="font-semibold text-slate-800">{{ p.count }}</span>
            </li>
            <li v-if="!stats.top_pages.length" class="text-sm text-slate-400">No page data yet.</li>
          </ul>
        </AppCard>
      </div>

      <!-- Workload + recent unresolved -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Workload by MIS Member</p>
          <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs text-slate-400">
                <th class="pb-2">Name</th>
                <th class="pb-2 text-right">Assigned</th>
                <th class="pb-2 text-right">Resolved</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="w in stats.workload" :key="w.name" class="border-t border-slate-100">
                <td class="py-2 text-slate-700">{{ w.name }}</td>
                <td class="py-2 text-right">{{ w.assigned_count }}</td>
                <td class="py-2 text-right">{{ w.resolved_count }}</td>
              </tr>
            </tbody>
          </table></div>
        </AppCard>
        <AppCard>
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-3">Recent Unresolved (Critical/High)</p>
          <ul class="space-y-2">
            <li v-for="r in stats.recent_unresolved" :key="r.id">
              <Link :href="`${route('error-reports.index')}?search=${r.report_no}`" class="flex items-center justify-between text-sm hover:bg-slate-50 rounded-lg px-2 py-1.5 -mx-2">
                <span class="truncate max-w-[70%]">
                  <span class="font-mono text-xs text-slate-400 mr-1.5">{{ r.report_no }}</span>{{ r.title }}
                </span>
                <AppBadge :color="r.priority === 'critical' ? 'red' : 'amber'">{{ r.priority.toUpperCase() }}</AppBadge>
              </Link>
            </li>
            <li v-if="!stats.recent_unresolved.length" class="text-sm text-slate-400">Nothing critical or high pending — nice.</li>
          </ul>
        </AppCard>
      </div>

    </div>
  </AdminLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import {
  Chart as ChartJS,
  Title, Tooltip, Legend,
  ArcElement, CategoryScale, LinearScale,
  PointElement, LineElement, BarElement, Filler,
} from 'chart.js'
import { Line, Bar, Doughnut } from 'vue-chartjs'
import { BRAND, STATUS, CHART_COLORS, gradientFill } from '@/Utils/chartTheme'

ChartJS.register(Title, Tooltip, Legend, ArcElement, CategoryScale, LinearScale, PointElement, LineElement, BarElement, Filler)

const props = defineProps({
  stats:   { type: Object, required: true },
  filters: { type: Object, default: () => ({}) },
})

const isAllTime = computed(() => props.filters.range === 'all')
const dateFrom  = ref(props.filters.date_from ?? '')
const dateTo    = ref(props.filters.date_to ?? '')

function applyRange() {
  router.get(route('error-reports.dashboard'), { range: 'custom', date_from: dateFrom.value, date_to: dateTo.value }, { preserveState: true })
}

function viewAllTime() {
  router.get(route('error-reports.dashboard'), { range: 'all' }, { preserveState: true })
}

const printSummaryUrl = computed(() => {
  const params = new URLSearchParams()
  if (isAllTime.value) {
    params.set('range', 'all')
  } else {
    params.set('date_from', dateFrom.value)
    params.set('date_to', dateTo.value)
  }
  return `${route('error-reports.print.summary')}?${params.toString()}`
})

const trendData = computed(() => ({
  labels: props.stats.trend.map(t => t.date),
  datasets: [{
    label: 'Reports Filed',
    data: props.stats.trend.map(t => t.count),
    borderColor: BRAND,
    backgroundColor: gradientFill(BRAND),
    fill: true,
  }],
}))
const lineOptions = { scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }

const statusData = computed(() => ({
  labels: ['Open', 'In Progress', 'Resolved'],
  datasets: [{
    data: [props.stats.by_status.open, props.stats.by_status.in_progress, props.stats.by_status.resolved],
    backgroundColor: [STATUS.danger, STATUS.warning, STATUS.success],
  }],
}))
const doughnutOptions = { plugins: { legend: { position: 'bottom' } } }

const priorityData = computed(() => ({
  labels: ['Low', 'Medium', 'High', 'Critical'],
  datasets: [{
    label: 'Reports',
    data: [
      props.stats.by_priority.low, props.stats.by_priority.medium,
      props.stats.by_priority.high, props.stats.by_priority.critical,
    ],
    backgroundColor: CHART_COLORS[0],
  }],
}))
const barOptions = { scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }, plugins: { legend: { display: false } } }
</script>
