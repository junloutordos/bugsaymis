<script setup>
import { computed, ref } from 'vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { CheckCircleIcon, CircleStackIcon, ClockIcon, ExclamationTriangleIcon, QueueListIcon } from '@heroicons/vue/24/outline'
import { timeAgo } from '@/Utils/watchtowerTime'
import { useCountUp } from '@/Composables/useCountUp.js'

const props = defineProps({
  windowHours: { type: Number, default: 24 },
  slowRequests: { type: Array, default: () => [] },
  exceptions: { type: Array, default: () => [] },
  slowQueries: { type: Array, default: () => [] },
  queueThroughput: { type: Object, default: () => ({}) },
})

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

const { values: queueValues } = useCountUp(() =>
  ['queued', 'processing', 'processed', 'released', 'failed'].map(k => props.queueThroughput[k] ?? 0))
</script>

<template>
  <div class="space-y-6">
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
  </div>
</template>
