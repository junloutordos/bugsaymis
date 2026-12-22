<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { computed, ref } from 'vue'
import { ArrowDownTrayIcon, ArrowTrendingUpIcon, BanknotesIcon, CalendarDaysIcon } from '@heroicons/vue/24/outline'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, BarElement, CategoryScale, LinearScale, Tooltip, Legend } from 'chart.js'
import AppBadge from '@/Components/AppBadge.vue'
import AppCard from '@/Components/AppCard.vue'
import WatchMeter from '@/Components/Atlas/WatchMeter.vue'
import WatchStatTile from '@/Components/Atlas/WatchStatTile.vue'
import RangeSelector from './RangeSelector.vue'
import ModuleCostTable from './ModuleCostTable.vue'
import { seriesColor, OTHER } from '@/Utils/chartTheme'
import { usd, signedPct, shortDate, dateTime } from '@/Utils/watchtowerFormat'
import { useWatchData } from '@/Composables/useWatchData'

ChartJS.register(BarElement, CategoryScale, LinearScale, Tooltip, Legend)

const days = ref(30)
const { data, loading, error } = useWatchData(() => route('atlas.watchtower.cost'), () => ({ days: days.value }))

const summary = computed(() => data.value?.summary ?? null)
const services = computed(() => data.value?.byService ?? [])
const stale = computed(() => summary.value?.asOf && Date.now() - new Date(summary.value.asOf).getTime() > 36 * 3600 * 1000)
// Same palette slots as the chart: the first five services keep a hue, everything after is grey.
const colorFor = (s, i) => (s.service === 'Other' || i >= 5 ? OTHER : seriesColor(i))
const exportUrl = computed(() => route('atlas.watchtower.cost.export', { days: days.value }))

// Stacked daily trend: top 5 services by spend + everything else folded into "Other".
const chart = computed(() => {
  const trend = data.value?.trend ?? []
  const totals = {}
  trend.forEach((d) => Object.entries(d.services).forEach(([s, v]) => { totals[s] = (totals[s] || 0) + v }))
  const top = Object.entries(totals).sort((a, b) => b[1] - a[1]).slice(0, 5).map(([s]) => s)
  const datasets = top.map((s, i) => ({ label: s, data: trend.map((d) => d.services[s] ?? 0), backgroundColor: seriesColor(i), stack: 'cost' }))
  datasets.push({
    label: 'Other',
    data: trend.map((d) => Object.entries(d.services).filter(([s]) => !top.includes(s)).reduce((a, [, v]) => a + v, 0)),
    backgroundColor: OTHER, stack: 'cost',
  })
  return { labels: trend.map((d) => shortDate(d.date)), datasets }
})
const chartOptions = {
  plugins: { legend: { position: 'bottom', labels: { boxWidth: 10, boxHeight: 10, font: { size: 10 } } }, tooltip: { callbacks: { label: (c) => `${c.dataset.label}: ${usd(c.parsed.y)}` } } },
  scales: { x: { stacked: true, ticks: { maxTicksLimit: 8, font: { size: 9 } } }, y: { stacked: true, ticks: { callback: (v) => '$' + v, font: { size: 9 } } } },
}
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <RangeSelector v-model="days" />
      <div class="flex items-center gap-3">
        <span v-if="summary?.asOf" class="text-xs" :class="stale ? 'text-amber-700' : 'text-slate-500'">
          Data as of {{ dateTime(summary.asOf) }}<template v-if="stale"> — sync looks overdue</template>
        </span>
        <a :href="exportUrl" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
          <ArrowDownTrayIcon class="h-4 w-4" /> Export CSV
        </a>
      </div>
    </div>

    <p v-if="error" class="rounded-lg border border-red-100 bg-red-50 px-4 py-3 text-sm text-red-700">{{ error }}</p>
    <SkeletonRows v-else-if="loading && !data" :rows="4" variant="cards" height="h-28" cols="grid-cols-2 lg:grid-cols-4" label="Loading cost data" />

    <AppCard v-else-if="summary && !summary.hasData">
      <p class="py-8 text-center text-sm text-slate-500">Collecting data — AWS cost syncs once a day at 03:30. Figures appear after the first sync.</p>
    </AppCard>

    <template v-else-if="summary">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <WatchStatTile label="Month to date" :icon="BanknotesIcon" :value="usd(summary.monthToDate)" caption="billed so far" />
        <WatchStatTile label="Month-end forecast" :icon="CalendarDaysIcon" :value="summary.forecast ? usd(summary.forecast.amount) : '—'" :caption="summary.forecast?.source === 'aws' ? 'AWS forecast' : 'projected from daily average'" />
        <WatchStatTile label="Vs last month" :icon="ArrowTrendingUpIcon" :value="signedPct(summary.monthOverMonthPct)" :caption="`vs ${usd(summary.lastMonth)}`" :tone="summary.monthOverMonthPct > 25 ? 'warn' : 'neutral'" />
        <div class="flex items-center rounded-xl bg-white px-4 py-3.5 shadow-sm ring-1 ring-slate-200/70">
          <div v-if="summary.budget" class="w-full">
            <WatchMeter label="Monthly budget used" :value="summary.budget.burnPct" />
            <p class="mt-1.5 text-[11px] text-slate-400">of {{ usd(summary.budget.limit, 0) }}</p>
          </div>
          <p v-else class="text-xs text-slate-400">No monthly budget set. Add the <code>watchtower.monthly_budget_usd</code> system setting to see budget burn.</p>
        </div>
      </div>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <AppCard :title="`Daily cost · last ${days} days`" subtitle="Top services, stacked" class="lg:col-span-3">
          <div class="h-[24rem]"><Bar :data="chart" :options="chartOptions" /></div>
        </AppCard>

        <AppCard title="By service" :subtitle="`Last ${days} days`" class="lg:col-span-2">
          <ul class="space-y-3">
            <li v-for="(s, i) in services" :key="s.service">
              <div class="flex items-baseline justify-between gap-2 text-sm">
                <span class="flex min-w-0 items-center gap-2"><span class="h-2.5 w-2.5 shrink-0 rounded-sm" :style="{ background: colorFor(s, i) }" /><span class="truncate text-slate-700">{{ s.service }}</span></span>
                <span class="shrink-0 font-semibold tabular-nums text-slate-900">{{ usd(s.amount) }}</span>
              </div>
              <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full" :style="{ width: s.sharePct + '%', background: colorFor(s, i) }" /></div>
            </li>
          </ul>
        </AppCard>
      </div>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <AppCard title="Biggest movers" subtitle="Last 7 days vs the 7 before">
          <p v-if="!data.movers.length" class="py-4 text-center text-sm text-slate-500">No notable changes.</p>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="m in data.movers" :key="m.service" class="flex items-center justify-between gap-3 py-2.5 text-sm">
              <span class="truncate text-slate-700">{{ m.service }}</span>
              <span class="shrink-0 tabular-nums" :class="m.deltaUsd > 0 ? 'text-amber-700' : 'text-emerald-700'">
                {{ m.deltaUsd > 0 ? '+' : '' }}{{ usd(m.deltaUsd) }} <span class="text-xs text-slate-400">({{ signedPct(m.deltaPct) }})</span>
              </span>
            </li>
          </ul>
        </AppCard>

        <AppCard title="Anomalies" subtitle="3-day average vs prior 14 days">
          <p v-if="!data.anomalies.length" class="py-4 text-center text-sm text-emerald-700">No unusual spend.</p>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="a in data.anomalies" :key="a.service" class="flex items-center justify-between gap-3 py-2.5 text-sm">
              <span class="truncate text-slate-700">{{ a.service }}</span>
              <AppBadge color="amber">{{ usd(a.avg3d) }}/day vs {{ usd(a.avg14d) }}/day</AppBadge>
            </li>
          </ul>
        </AppCard>
      </div>

      <ModuleCostTable :modules="data.modules" />
    </template>
  </div>
</template>
