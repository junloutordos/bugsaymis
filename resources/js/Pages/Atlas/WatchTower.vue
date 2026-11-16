<script setup>
import { computed, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTabs from '@/Components/AppTabs.vue'
import CoverageCard from '@/Components/Mfa/CoverageCard.vue'
import WatchtowerMfaTab from '@/Components/Mfa/WatchtowerMfaTab.vue'
import ActiveUsersCard from '@/Components/Atlas/ActiveUsersCard.vue'
import AtlasGoUsersCard from '@/Components/Atlas/AtlasGoUsersCard.vue'
import WatchStatTile from '@/Components/Atlas/WatchStatTile.vue'
import WatchMeter from '@/Components/Atlas/WatchMeter.vue'
import { timeAgo } from '@/Utils/watchtowerTime'
import {
  ClockIcon,
  ExclamationTriangleIcon,
  CircleStackIcon,
  QueueListIcon,
  ServerStackIcon,
  CpuChipIcon,
  ChartBarIcon,
  ArrowTopRightOnSquareIcon,
  CheckCircleIcon,
  BoltIcon,
  SignalIcon,
  ShieldCheckIcon,
} from '@heroicons/vue/24/outline'
import {
  Chart as ChartJS,
  LineElement,
  PointElement,
  CategoryScale,
  LinearScale,
  Tooltip,
  Legend,
} from 'chart.js'
import { Line } from 'vue-chartjs'
import { BRAND, gradientFill } from '@/Utils/chartTheme'
import { useCountUp } from '@/Composables/useCountUp.js'

ChartJS.register(LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend)

const props = defineProps({
  enabled: { type: Boolean, default: false },
  windowHours: { type: Number, default: 24 },
  slowRequests: { type: Array, default: () => [] },
  exceptions: { type: Array, default: () => [] },
  slowQueries: { type: Array, default: () => [] },
  queueThroughput: { type: Object, default: () => ({}) },
  infra: { type: Object, default: () => ({}) },
  mfa: { type: Object, default: null },
})

const tab = ref('overview')
const mfaOpened = ref(false)
const tabs = computed(() => [
  { key: 'overview', label: 'Overview', icon: ChartBarIcon },
  { key: 'mfa', label: 'Two-step sign-in', icon: ShieldCheckIcon, count: props.mfa?.notEnrolled || null, countTone: 'amber' },
])
function openTab(key) { tab.value = key; if (key === 'mfa') mfaOpened.value = true }

function formatTime(unixSeconds) {
  return new Date(unixSeconds * 1000).toLocaleString('en-PH', {
    year: 'numeric', month: 'short', day: 'numeric',
    hour: 'numeric', minute: '2-digit', second: '2-digit',
  })
}

const ago = (unixSeconds) => timeAgo(new Date(unixSeconds * 1000).toISOString())

const SHOW_ROWS = 8
const showAllRequests = ref(false)
const showAllQueries = ref(false)
const visibleRequests = computed(() => showAllRequests.value ? props.slowRequests : props.slowRequests.slice(0, SHOW_ROWS))
const visibleQueries = computed(() => showAllQueries.value ? props.slowQueries : props.slowQueries.slice(0, SHOW_ROWS))
const maxRequestMs = computed(() => Math.max(1, ...props.slowRequests.map(r => r.duration_ms)))
const maxQueryMs = computed(() => Math.max(1, ...props.slowQueries.map(q => q.duration_ms)))

const barColor = (ms) => ms >= 2000 ? 'bg-red-500' : ms >= 1000 ? 'bg-amber-500' : 'bg-indigo-400'

function durationBadge(ms) {
  if (ms >= 2000) return 'red'
  if (ms >= 1000) return 'amber'
  return 'slate'
}

function hourLabel(unixSeconds) {
  return new Date(unixSeconds * 1000).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}

function toChartData(points, label, color = BRAND) {
  const list = points ?? []
  return {
    labels: list.map((p) => hourLabel(p.timestamp)),
    datasets: [{
      label,
      data: list.map((p) => p.value),
      borderColor: color,
      backgroundColor: gradientFill(color),
      fill: true,
    }],
  }
}

const chartOptions = {
  plugins: { legend: { display: false } },
  scales: {
    x: { ticks: { maxTicksLimit: 6, font: { size: 9 } } },
    y: { ticks: { font: { size: 9 } } },
  },
}

function latest(points) {
  const list = points ?? []
  return list.length ? list[list.length - 1].value : null
}

const { values: queueValues } = useCountUp(() =>
  ['queued', 'processing', 'processed', 'released', 'failed'].map(k => props.queueThroughput[k] ?? 0))

const alb = computed(() => props.infra?.alb ?? null)
const ecsWeb = computed(() => props.infra?.ecsWeb ?? null)
const ecsWorker = computed(() => props.infra?.ecsWorker ?? null)
const rds = computed(() => props.infra?.rds ?? null)
const traces = computed(() => props.infra?.traces ?? null)

const failedJobs = computed(() => props.queueThroughput.failed ?? 0)
const errors5xx = computed(() => latest(alb.value?.errors5xx) ?? 0)
const p99 = computed(() => latest(alb.value?.latencyP99))

</script>

<template>
  <Head title="Atlas WatchTower" />
  <AdminLayout title="Atlas WatchTower">
    <div class="space-y-6">
      <AppPageHeader hero class="dash-section" style="--stagger: 0" title="Atlas WatchTower" :subtitle="`App telemetry — last ${windowHours} hours. Powered by Laravel Pulse.`">
        <template #actions>
          <AppBadge :color="enabled ? 'green' : 'slate'">
            {{ enabled ? 'Recording' : 'Disabled' }}
          </AppBadge>
        </template>
      </AppPageHeader>

      <div v-if="!enabled" class="rounded-lg border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">
        Atlas WatchTower is currently disabled (<code>PULSE_ENABLED=false</code>). No new telemetry is being recorded.
      </div>

      <AppTabs v-if="mfa" :tabs="tabs" :model-value="tab" variant="pills" @update:model-value="openTab" />

      <div v-show="tab === 'overview'" class="space-y-6">
      <!-- Health strip -->
      <div class="dash-section grid grid-cols-2 gap-3 lg:grid-cols-4" style="--stagger: 1">
        <WatchStatTile
          label="Exceptions" :icon="ExclamationTriangleIcon" :value="exceptions.length"
          :caption="`last ${windowHours} h`" :tone="exceptions.length ? 'warn' : 'good'"
        />
        <WatchStatTile
          label="Failed jobs" :icon="QueueListIcon" :value="failedJobs"
          :caption="`last ${windowHours} h`" :tone="failedJobs ? 'bad' : 'good'"
        />
        <WatchStatTile
          label="5xx errors" :icon="SignalIcon" :value="alb ? errors5xx : '—'"
          caption="last hour" :tone="errors5xx ? 'bad' : 'good'"
        />
        <WatchStatTile
          label="p99 latency" :icon="BoltIcon" :value="p99 != null ? `${p99}s` : '—'"
          caption="load balancer" :tone="p99 >= 2 ? 'warn' : 'neutral'"
        />
      </div>

      <CoverageCard v-if="mfa" class="dash-section" style="--stagger: 2" :mfa="mfa" @open="openTab('mfa')" />

      <!-- Active users -->
      <ActiveUsersCard class="dash-section" style="--stagger: 2" />

      <!-- AtlasGo mobile app: students and parents -->
      <AtlasGoUsersCard class="dash-section" style="--stagger: 3" />

      <!-- Queue throughput -->
      <AppCard class="dash-section" style="--stagger: 4">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><QueueListIcon class="h-4 w-4" /> Queue Throughput · {{ windowHours }} h</div>
        </template>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
          <div
            v-for="(key, i) in ['queued', 'processing', 'processed', 'released', 'failed']" :key="key"
            class="rounded-lg px-4 py-3 ring-1"
            :class="key === 'failed' && (queueThroughput.failed ?? 0) > 0 ? 'bg-red-50 ring-red-100' : 'bg-slate-50 ring-slate-200/70'"
          >
            <div class="text-2xl font-semibold tabular-nums" :class="key === 'failed' && (queueThroughput.failed ?? 0) > 0 ? 'text-red-700' : 'text-slate-800'">
              {{ (queueValues[i] ?? queueThroughput[key] ?? 0).toLocaleString('en-PH') }}
            </div>
            <div class="text-xs capitalize text-slate-500">{{ key }}</div>
          </div>
        </div>
      </AppCard>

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

      <!-- Slow Requests -->
      <AppCard class="dash-section" style="--stagger: 7">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><ClockIcon class="h-4 w-4" /> Slow Requests</div>
        </template>
        <div v-if="!slowRequests.length" class="flex items-center justify-center gap-2 py-6 text-sm text-emerald-700">
          <CheckCircleIcon class="h-5 w-5" /> No slow requests recorded.
        </div>
        <template v-else>
          <div class="overflow-x-auto">
            <table v-stack-table class="w-full text-sm">
              <thead>
                <tr class="border-b border-slate-100 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                  <th class="py-2 pr-3">Method</th>
                  <th class="py-2 pr-4">Path</th>
                  <th class="py-2 pr-4">Duration</th>
                  <th class="py-2 text-right">When</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in visibleRequests" :key="i" class="border-b border-slate-50 last:border-0">
                  <td class="py-2.5 pr-3"><span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-medium text-slate-600">{{ r.method }}</span></td>
                  <td class="max-w-xs truncate py-2.5 pr-4 font-mono text-xs text-slate-700" :title="r.path">{{ r.path }}</td>
                  <td class="py-2.5 pr-4">
                    <div class="flex items-center gap-2">
                      <div class="h-1.5 w-20 overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full rounded-full" :class="barColor(r.duration_ms)" :style="{ width: (r.duration_ms / maxRequestMs * 100) + '%' }" />
                      </div>
                      <AppBadge :color="durationBadge(r.duration_ms)">{{ r.duration_ms.toLocaleString('en-PH') }} ms</AppBadge>
                    </div>
                  </td>
                  <td class="whitespace-nowrap py-2.5 text-right text-xs tabular-nums text-slate-500" :title="formatTime(r.timestamp)">{{ ago(r.timestamp) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <button
            v-if="slowRequests.length > SHOW_ROWS"
            @click="showAllRequests = !showAllRequests"
            class="mt-3 text-xs font-medium text-indigo-600 hover:text-indigo-700"
          >{{ showAllRequests ? 'Show fewer' : `Show all ${slowRequests.length}` }}</button>
        </template>
      </AppCard>

      <!-- Slow Queries -->
      <AppCard class="dash-section" style="--stagger: 8">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><CircleStackIcon class="h-4 w-4" /> Slow Queries</div>
        </template>
        <div v-if="!slowQueries.length" class="flex items-center justify-center gap-2 py-6 text-sm text-emerald-700">
          <CheckCircleIcon class="h-5 w-5" /> No slow queries recorded.
        </div>
        <template v-else>
          <div class="overflow-x-auto">
            <table v-stack-table class="w-full text-sm">
              <thead>
                <tr class="border-b border-slate-100 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                  <th class="py-2 pr-4">SQL</th>
                  <th class="py-2 pr-4">Duration</th>
                  <th class="py-2 text-right">When</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(q, i) in visibleQueries" :key="i" class="border-b border-slate-50 last:border-0">
                  <td class="max-w-md truncate py-2.5 pr-4 font-mono text-xs text-slate-700" :title="q.sql">{{ q.sql }}</td>
                  <td class="py-2.5 pr-4">
                    <div class="flex items-center gap-2">
                      <div class="h-1.5 w-20 overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full rounded-full" :class="barColor(q.duration_ms)" :style="{ width: (q.duration_ms / maxQueryMs * 100) + '%' }" />
                      </div>
                      <AppBadge :color="durationBadge(q.duration_ms)">{{ q.duration_ms.toLocaleString('en-PH') }} ms</AppBadge>
                    </div>
                  </td>
                  <td class="whitespace-nowrap py-2.5 text-right text-xs tabular-nums text-slate-500" :title="formatTime(q.timestamp)">{{ ago(q.timestamp) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <button
            v-if="slowQueries.length > SHOW_ROWS"
            @click="showAllQueries = !showAllQueries"
            class="mt-3 text-xs font-medium text-indigo-600 hover:text-indigo-700"
          >{{ showAllQueries ? 'Show fewer' : `Show all ${slowQueries.length}` }}</button>
        </template>
      </AppCard>

      <!-- Exceptions -->
      <AppCard class="dash-section" style="--stagger: 9">
        <template #header>
          <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider"><ExclamationTriangleIcon class="h-4 w-4" /> Exceptions</div>
        </template>
        <div v-if="!exceptions.length" class="flex items-center justify-center gap-2 py-6 text-sm text-emerald-700">
          <CheckCircleIcon class="h-5 w-5" /> All clear — no exceptions in the last {{ windowHours }} hours.
        </div>
        <div v-else class="overflow-x-auto">
          <table v-stack-table class="w-full text-sm">
            <thead>
              <tr class="border-b border-slate-100 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                <th class="py-2 pr-4">Class</th>
                <th class="py-2 pr-4">Location</th>
                <th class="py-2 text-right">Last seen</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(e, i) in exceptions" :key="i" class="border-b border-slate-50 last:border-0">
                <td class="py-2.5 pr-4 font-mono text-xs text-red-700">{{ e.class }}</td>
                <td class="max-w-xs truncate py-2.5 pr-4 font-mono text-xs text-slate-600" :title="e.location">{{ e.location }}</td>
                <td class="whitespace-nowrap py-2.5 text-right text-xs tabular-nums text-slate-500" :title="formatTime(e.timestamp)">{{ ago(e.timestamp) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </AppCard>
      </div>

      <WatchtowerMfaTab v-if="mfa && mfaOpened" v-show="tab === 'mfa'" />
    </div>
  </AdminLayout>
</template>
