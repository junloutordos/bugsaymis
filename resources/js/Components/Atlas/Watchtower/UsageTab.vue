<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { computed, ref } from 'vue'
import { ArrowDownTrayIcon, ClockIcon, CubeIcon, ArrowsRightLeftIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { Line } from 'vue-chartjs'
import { Chart as ChartJS, LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Filler } from 'chart.js'
import AppCard from '@/Components/AppCard.vue'
import WatchStatTile from '@/Components/Atlas/WatchStatTile.vue'
import RangeSelector from './RangeSelector.vue'
import PeakHeatmap from './PeakHeatmap.vue'
import TopUsersTable from './TopUsersTable.vue'
import { BRAND, gradientFill, seriesColor } from '@/Utils/chartTheme'
import { hourLabel, num } from '@/Utils/watchtowerFormat'
import { useWatchData } from '@/Composables/useWatchData'

ChartJS.register(LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Filler)

const days = ref(30)
const { data, loading, error } = useWatchData(() => route('atlas.watchtower.usage'), () => ({ days: days.value }))
const exportUrl = computed(() => route('atlas.watchtower.usage.export', { days: days.value }))

const totalRequests = computed(() => (data.value?.roleMix ?? []).reduce((a, r) => a + r.requests, 0))
// Request-weighted 5xx rate across the listed modules.
const errorRate = computed(() => {
  const mods = data.value?.topModules ?? []
  const total = mods.reduce((a, m) => a + m.requests, 0)
  return total ? +(mods.reduce((a, m) => a + m.errorPct * m.requests, 0) / total).toFixed(1) : 0
})
const maxModule = computed(() => Math.max(1, ...(data.value?.topModules ?? []).map((m) => m.requests)))
const busiest = computed(() => data.value?.busiest ?? null)

const curve = computed(() => ({
  labels: (data.value?.hourly ?? []).map((_, h) => hourLabel(h)),
  datasets: [{ data: data.value?.hourly ?? [], borderColor: BRAND, backgroundColor: gradientFill(BRAND), fill: true, pointRadius: 0, borderWidth: 2, tension: 0.35 }],
}))
const curveOptions = {
  plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => `${num(c.parsed.y)} requests` } } },
  scales: { x: { ticks: { maxTicksLimit: 8, font: { size: 9 } } }, y: { ticks: { font: { size: 9 } } } },
}
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <RangeSelector v-model="days" />
      <a :href="exportUrl" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
        <ArrowDownTrayIcon class="h-4 w-4" /> Export CSV
      </a>
    </div>

    <p v-if="error" class="rounded-lg border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-700">{{ error }}</p>
    <SkeletonRows v-else-if="loading && !data" :rows="4" variant="cards" height="h-28" cols="grid-cols-2 lg:grid-cols-4" label="Loading usage data" />

    <AppCard v-else-if="data && !data.hasData">
      <p class="py-8 text-center text-sm text-slate-500">Collecting usage data — figures appear after the first full hour of activity.</p>
    </AppCard>

    <template v-else-if="data">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <WatchStatTile compact label="Busiest window" :icon="ClockIcon" :value="busiest ? `${busiest.weekday} ${hourLabel(busiest.startHour)}–${hourLabel(busiest.endHour)}` : '—'" caption="two-hour peak (Manila time)" />
        <WatchStatTile label="Requests" :icon="ArrowsRightLeftIcon" :value="num(totalRequests)" :caption="`last ${days} days`" />
        <WatchStatTile compact label="Top module" :icon="CubeIcon" :value="data.topModules[0]?.module_name ?? '—'" :caption="data.topModules[0] ? `${num(data.topModules[0].requests)} requests` : ''" />
        <WatchStatTile label="Error rate" :icon="ExclamationTriangleIcon" :value="`${errorRate}%`" caption="share of requests with a 5xx" :tone="errorRate >= 1 ? 'warn' : 'good'" />
      </div>

      <AppCard title="Peak times" subtitle="Requests by weekday and hour (Manila time)">
        <PeakHeatmap :heatmap="data.heatmap" />
      </AppCard>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <AppCard title="Busiest modules" :subtitle="`Last ${days} days`" class="lg:col-span-3">
          <ul class="space-y-3">
            <li v-for="m in data.topModules" :key="m.module_key">
              <div class="flex items-baseline justify-between gap-2 text-sm">
                <span class="truncate text-slate-700">{{ m.module_name }}</span>
                <span class="shrink-0 tabular-nums text-slate-900"><span class="font-semibold">{{ num(m.requests) }}</span> <span class="text-xs text-slate-400">· {{ m.users }} users · {{ m.avgMs }} ms</span></span>
              </div>
              <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-indigo-500" :style="{ width: (m.requests / maxModule * 100) + '%' }" /></div>
            </li>
          </ul>
        </AppCard>

        <AppCard title="Who uses Atlas" subtitle="Share of requests by role" class="lg:col-span-2">
          <ul class="space-y-3">
            <li v-for="(r, i) in data.roleMix.slice(0, 8)" :key="r.role">
              <div class="flex items-baseline justify-between gap-2 text-sm">
                <span class="flex min-w-0 items-center gap-2"><span class="h-2.5 w-2.5 shrink-0 rounded-sm" :style="{ background: seriesColor(i) }" /><span class="truncate text-slate-700">{{ r.role }}</span></span>
                <span class="shrink-0 font-semibold tabular-nums text-slate-900">{{ r.sharePct }}%</span>
              </div>
              <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full" :style="{ width: r.sharePct + '%', background: seriesColor(i) }" /></div>
            </li>
          </ul>
        </AppCard>
      </div>

      <AppCard title="Activity through the day" subtitle="Total requests by hour (Manila time)">
        <div class="h-44"><Line :data="curve" :options="curveOptions" /></div>
      </AppCard>

      <AppCard title="Most active users" subtitle="Staff are listed by name; students and parents are combined into one row">
        <TopUsersTable :users="data.topUsers" />
      </AppCard>
    </template>
  </div>
</template>
