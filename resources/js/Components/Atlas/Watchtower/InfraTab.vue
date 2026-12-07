<script setup>
import { computed } from 'vue'
import AppCard from '@/Components/AppCard.vue'
import WatchMeter from '@/Components/Atlas/WatchMeter.vue'
import { ArrowTopRightOnSquareIcon, ChartBarIcon, CircleStackIcon, CpuChipIcon, ServerStackIcon } from '@heroicons/vue/24/outline'
import { Chart as ChartJS, LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend } from 'chart.js'
import { Line } from 'vue-chartjs'
import { BRAND, gradientFill } from '@/Utils/chartTheme'

ChartJS.register(LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend)

const props = defineProps({ infra: { type: Object, default: () => ({}) } })

function hourLabel(unixSeconds) {
  return new Date(unixSeconds * 1000).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}
function toChartData(points, label, color = BRAND) {
  const list = points ?? []
  return {
    labels: list.map((p) => hourLabel(p.timestamp)),
    datasets: [{ label, data: list.map((p) => p.value), borderColor: color, backgroundColor: gradientFill(color), fill: true }],
  }
}
const chartOptions = {
  plugins: { legend: { display: false } },
  scales: { x: { ticks: { maxTicksLimit: 6, font: { size: 9 } } }, y: { ticks: { font: { size: 9 } } } },
}
function latest(points) {
  const list = points ?? []
  return list.length ? list[list.length - 1].value : null
}

const alb = computed(() => props.infra?.alb ?? null)
const ecsWeb = computed(() => props.infra?.ecsWeb ?? null)
const ecsWorker = computed(() => props.infra?.ecsWorker ?? null)
const rds = computed(() => props.infra?.rds ?? null)
const traces = computed(() => props.infra?.traces ?? null)
const errors5xx = computed(() => latest(alb.value?.errors5xx) ?? 0)
</script>

<template>
  <div class="space-y-6">

      <div class="flex items-center justify-between pt-2">
        <h2 class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Infrastructure (AWS)</h2>
        <a
          href="https://ap-southeast-1.console.aws.amazon.com/cloudwatch/home?region=ap-southeast-1#dashboards:name=AtlasWatchTower"
          target="_blank" rel="noopener"
          class="flex items-center gap-1 text-xs text-indigo-600 hover:text-indigo-700"
        >
          Full CloudWatch dashboard <ArrowTopRightOnSquareIcon class="h-3 w-3" />
        </a>
      </div>

      <!-- Traces (X-Ray) -->
      <AppCard class="dash-section" style="--stagger: 5">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><ChartBarIcon class="h-4 w-4" /> Traces · last {{ traces?.windowMinutes ?? 60 }} min</div>
        </template>
        <div v-if="!traces" class="py-4 text-center text-sm text-slate-400">No trace data available.</div>
        <div v-else class="grid grid-cols-3 gap-3">
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-2xl font-semibold tabular-nums text-slate-800">{{ traces.total.toLocaleString('en-PH') }}</div>
            <div class="text-xs text-slate-500">Total traces</div>
          </div>
          <div class="rounded-lg px-4 py-3 ring-1" :class="traces.errors > 0 ? 'bg-red-50 ring-red-100' : 'bg-slate-50 ring-slate-200/70'">
            <div class="text-2xl font-semibold tabular-nums" :class="traces.errors > 0 ? 'text-red-700' : 'text-slate-800'">{{ traces.errors }}</div>
            <div class="text-xs text-slate-500">Errors / faults</div>
          </div>
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-2xl font-semibold tabular-nums text-slate-800">{{ traces.avgDurationMs }}<span class="text-sm font-normal text-slate-400"> ms</span></div>
            <div class="text-xs text-slate-500">Avg duration</div>
          </div>
        </div>
        <a
          href="https://ap-southeast-1.console.aws.amazon.com/xray/home?region=ap-southeast-1#/service-map"
          target="_blank" rel="noopener"
          class="mt-3 inline-flex items-center gap-1 text-xs text-indigo-600 hover:text-indigo-700"
        >
          View X-Ray service map <ArrowTopRightOnSquareIcon class="h-3 w-3" />
        </a>
      </AppCard>

      <!-- ALB -->
      <AppCard v-if="alb" class="dash-section" style="--stagger: 6">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><ServerStackIcon class="h-4 w-4" /> Load Balancer · 24 h</div>
        </template>
        <div class="mb-4 grid grid-cols-3 gap-3">
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-xl font-semibold tabular-nums text-slate-800">{{ latest(alb.requests) ?? '—' }}</div>
            <div class="text-xs text-slate-500">Requests (last hr)</div>
          </div>
          <div class="rounded-lg px-4 py-3 ring-1" :class="errors5xx > 0 ? 'bg-red-50 ring-red-100' : 'bg-slate-50 ring-slate-200/70'">
            <div class="text-xl font-semibold tabular-nums" :class="errors5xx > 0 ? 'text-red-700' : 'text-slate-800'">{{ latest(alb.errors5xx) ?? '—' }}</div>
            <div class="text-xs text-slate-500">5xx (last hr)</div>
          </div>
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-xl font-semibold tabular-nums text-slate-800">{{ latest(alb.latencyP99) ?? '—' }}<span class="text-sm font-normal text-slate-400"> s</span></div>
            <div class="text-xs text-slate-500">p99 latency</div>
          </div>
        </div>
        <div class="h-40">
          <Line :data="toChartData(alb.requests, 'Requests')" :options="chartOptions" />
        </div>
      </AppCard>

      <div class="dash-section grid grid-cols-1 gap-6 lg:grid-cols-2" style="--stagger: 6">
        <!-- ECS Web -->
        <AppCard v-if="ecsWeb">
          <template #header>
            <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><CpuChipIcon class="h-4 w-4" /> ECS Web · 24 h</div>
          </template>
          <div class="mb-4 space-y-3">
            <WatchMeter label="CPU" :value="latest(ecsWeb.cpu)" />
            <WatchMeter label="Memory" :value="latest(ecsWeb.memory)" />
          </div>
          <div class="h-32">
            <Line :data="toChartData(ecsWeb.cpu, 'CPU %')" :options="chartOptions" />
          </div>
        </AppCard>

        <!-- ECS Worker -->
        <AppCard v-if="ecsWorker">
          <template #header>
            <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><CpuChipIcon class="h-4 w-4" /> ECS Worker · 24 h</div>
          </template>
          <div class="mb-4 space-y-3">
            <WatchMeter label="CPU" :value="latest(ecsWorker.cpu)" />
            <WatchMeter label="Memory" :value="latest(ecsWorker.memory)" />
          </div>
          <div class="h-32">
            <Line :data="toChartData(ecsWorker.cpu, 'CPU %')" :options="chartOptions" />
          </div>
        </AppCard>
      </div>

      <!-- RDS -->
      <AppCard v-if="rds" class="dash-section" style="--stagger: 6">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><CircleStackIcon class="h-4 w-4" /> RDS · 24 h</div>
        </template>
        <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <WatchMeter label="CPU" :value="latest(rds.cpu)" />
          </div>
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-xl font-semibold tabular-nums text-slate-800">{{ latest(rds.connections) ?? '—' }}</div>
            <div class="text-xs text-slate-500">Connections</div>
          </div>
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-xl font-semibold tabular-nums text-slate-800">{{ latest(rds.freeableMemoryMb) ?? '—' }}<span class="text-sm font-normal text-slate-400"> MB</span></div>
            <div class="text-xs text-slate-500">Freeable memory</div>
          </div>
          <div class="rounded-lg bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <div class="text-xl font-semibold tabular-nums text-slate-800">{{ latest(rds.freeStorageGb) ?? '—' }}<span class="text-sm font-normal text-slate-400"> GB</span></div>
            <div class="text-xs text-slate-500">Free storage</div>
          </div>
        </div>
        <div class="h-32">
          <Line :data="toChartData(rds.cpu, 'CPU %')" :options="chartOptions" />
        </div>
      </AppCard>

      <div v-if="!alb && !ecsWeb && !ecsWorker && !rds && !traces" class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-6 text-center text-sm text-slate-500">
        Infrastructure metrics are unavailable right now — check the
        <a href="https://ap-southeast-1.console.aws.amazon.com/cloudwatch/home?region=ap-southeast-1#dashboards:name=AtlasWatchTower" target="_blank" rel="noopener" class="text-indigo-600 hover:underline">CloudWatch dashboard</a>
        directly.
      </div>
  </div>
</template>
