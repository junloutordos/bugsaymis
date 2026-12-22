<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { computed } from 'vue'
import { BoltIcon, ExclamationTriangleIcon, QueueListIcon, SignalIcon } from '@heroicons/vue/24/outline'
import { Line } from 'vue-chartjs'
import { Chart as ChartJS, LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Filler } from 'chart.js'
import AppCard from '@/Components/AppCard.vue'
import WatchMeter from '@/Components/Atlas/WatchMeter.vue'
import WatchStatTile from '@/Components/Atlas/WatchStatTile.vue'
import ActiveUsersCard from '@/Components/Atlas/ActiveUsersCard.vue'
import AttentionFeed from './AttentionFeed.vue'
import { BRAND, gradientFill } from '@/Utils/chartTheme'
import { usd, signedPct, shortDate } from '@/Utils/watchtowerFormat'
import { useWatchData } from '@/Composables/useWatchData'

ChartJS.register(LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Filler)

const props = defineProps({
  command: { type: Object, default: null },
  can: { type: Object, default: () => ({}) },
  windowHours: { type: Number, default: 24 },
})

const health = computed(() => props.command?.health ?? {})

// Spend sparkline (cost viewers only): last 30 days from the cached cost endpoint.
const cost = props.can.cost ? useWatchData(() => route('atlas.watchtower.cost'), () => ({ days: 30 })) : null
const spark = computed(() => {
  const trend = cost?.data.value?.trend ?? []
  return {
    labels: trend.map((d) => shortDate(d.date)),
    datasets: [{ data: trend.map((d) => d.total), borderColor: BRAND, backgroundColor: gradientFill(BRAND), fill: true, pointRadius: 0, borderWidth: 2, tension: 0.3 }],
  }
})
const sparkOptions = {
  plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => usd(c.parsed.y) } } },
  scales: { x: { display: false }, y: { display: false } },
}
const summary = computed(() => cost?.data.value?.summary ?? null)
</script>

<template>
  <div class="space-y-6">
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <WatchStatTile label="Exceptions" :icon="ExclamationTriangleIcon" :value="health.exceptions ?? '—'" :caption="`last ${windowHours} h`" :tone="health.exceptions ? 'warn' : 'good'" />
      <WatchStatTile label="Failed jobs" :icon="QueueListIcon" :value="health.failedJobs ?? '—'" :caption="`last ${windowHours} h`" :tone="health.failedJobs ? 'bad' : 'good'" />
      <WatchStatTile label="5xx errors" :icon="SignalIcon" :value="health.errors5xx ?? '—'" caption="last hour" :tone="health.errors5xx ? 'bad' : 'good'" />
      <WatchStatTile label="p99 latency" :icon="BoltIcon" :value="health.p99 != null ? `${health.p99}s` : '—'" caption="load balancer" :tone="health.p99 >= 2 ? 'warn' : 'neutral'" />
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
      <AttentionFeed :items="command?.attention ?? []" class="lg:col-span-3" />

      <AppCard v-if="can.cost" title="AWS spend" subtitle="Last 30 days · USD" class="lg:col-span-2">
        <SkeletonRows v-if="!summary" :rows="3" height="h-8" />
        <div v-else-if="!summary.hasData" class="py-8 text-center text-sm text-slate-500">Collecting data — the first sync runs daily at 03:30.</div>
        <template v-else>
          <div class="flex items-end justify-between gap-3">
            <div>
              <p class="text-3xl font-semibold tabular-nums text-slate-900">{{ usd(summary.monthToDate) }}</p>
              <p class="text-xs text-slate-500">month to date</p>
            </div>
            <div class="text-right">
              <p class="text-sm font-semibold tabular-nums text-slate-800">{{ summary.forecast ? usd(summary.forecast.amount) : '—' }}</p>
              <p class="text-xs text-slate-500">{{ summary.forecast?.source === 'aws' ? 'AWS forecast' : 'projected' }} · {{ signedPct(summary.monthOverMonthPct) }} vs last month</p>
            </div>
          </div>
          <div class="mt-4 h-24"><Line :data="spark" :options="sparkOptions" /></div>
          <div v-if="summary.budget" class="mt-4"><WatchMeter label="Monthly budget used" :value="summary.budget.burnPct" /></div>
        </template>
      </AppCard>
    </div>

    <ActiveUsersCard />
  </div>
</template>
