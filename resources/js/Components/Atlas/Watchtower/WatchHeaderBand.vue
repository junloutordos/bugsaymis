<script setup>
/**
 * Command-center status band: overall health, live users, month-to-date spend, open alerts, freshness.
 * A navy band on an otherwise light page (the app has no dark theme).
 */
import { computed, ref, onMounted, onBeforeUnmount } from 'vue'
import { ArrowPathIcon, BellAlertIcon, CurrencyDollarIcon, SignalIcon, UsersIcon } from '@heroicons/vue/24/outline'
import { usd } from '@/Utils/watchtowerFormat'
import { timeAgo } from '@/Utils/watchtowerTime'

const props = defineProps({
  health: { type: Object, default: null },        // { status: ok|warning|danger }
  liveUsers: { type: Number, default: null },
  spend: { type: Object, default: null },         // null when the viewer lacks cost access
  alertCount: { type: Number, default: 0 },
  updatedAt: { type: Date, default: null },
  loading: { type: Boolean, default: false },
  recording: { type: Boolean, default: true },
})
defineEmits(['refresh'])

const now = ref(Date.now())
let tick = null
onMounted(() => { tick = setInterval(() => { now.value = Date.now() }, 5000) })
onBeforeUnmount(() => clearInterval(tick))

const STATUS = {
  ok:      { label: 'All systems normal', dot: 'bg-emerald-400' },
  warning: { label: 'Needs a look',       dot: 'bg-amber-400' },
  danger:  { label: 'Action needed',      dot: 'bg-red-400' },
}
const status = computed(() => STATUS[props.health?.status] ?? { label: 'Checking…', dot: 'bg-slate-400' })
const updated = computed(() => (props.updatedAt ? timeAgo(props.updatedAt.toISOString(), now.value) : '—'))
</script>

<template>
  <section class="rounded-2xl bg-indigo-600 px-5 py-5 text-white shadow-sm sm:px-6" style="background-image: radial-gradient(rgba(255,255,255,0.16) 1.2px, transparent 1.2px); background-size: 18px 18px;">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <span class="relative flex h-3 w-3">
          <span class="absolute inline-flex h-full w-full rounded-full opacity-60" :class="[status.dot, health?.status && health.status !== 'ok' ? 'animate-ping' : '']" />
          <span class="relative inline-flex h-3 w-3 rounded-full ring-2 ring-white/60" :class="status.dot" />
        </span>
        <div>
          <p class="font-heading text-lg font-semibold leading-tight">{{ status.label }}</p>
          <p class="text-xs text-indigo-100">
            {{ recording ? 'Recording telemetry' : 'Telemetry recording is off' }} · updated {{ updated }}
          </p>
        </div>
      </div>
      <button
        type="button" :disabled="loading"
        class="inline-flex items-center gap-1.5 rounded-lg bg-white/10 px-3 py-1.5 text-xs font-medium text-white ring-1 ring-inset ring-white/20 transition hover:bg-white/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-white disabled:opacity-60"
        @click="$emit('refresh')"
      >
        <ArrowPathIcon class="h-4 w-4" :class="loading ? 'animate-spin' : ''" /> Refresh
      </button>
    </div>

    <dl class="mt-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="rounded-xl bg-white/10 px-4 py-3 ring-1 ring-inset ring-white/20">
        <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-indigo-100"><SignalIcon class="h-3.5 w-3.5" /> Health</dt>
        <dd class="mt-1 text-lg font-semibold">{{ health ? (health.status === 'ok' ? 'Healthy' : health.status === 'warning' ? 'Warning' : 'Degraded') : '—' }}</dd>
      </div>
      <div class="rounded-xl bg-white/10 px-4 py-3 ring-1 ring-inset ring-white/20">
        <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-indigo-100"><UsersIcon class="h-3.5 w-3.5" /> Online now</dt>
        <dd class="mt-1 text-lg font-semibold tabular-nums">{{ liveUsers ?? '—' }}</dd>
      </div>
      <div class="rounded-xl bg-white/10 px-4 py-3 ring-1 ring-inset ring-white/20">
        <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-indigo-100"><CurrencyDollarIcon class="h-3.5 w-3.5" /> AWS this month</dt>
        <dd class="mt-1 text-lg font-semibold tabular-nums">{{ spend ? (spend.hasData ? usd(spend.monthToDate) : 'Collecting…') : 'Restricted' }}</dd>
      </div>
      <div class="rounded-xl bg-white/10 px-4 py-3 ring-1 ring-inset ring-white/20">
        <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-indigo-100"><BellAlertIcon class="h-3.5 w-3.5" /> Open alerts</dt>
        <dd class="mt-1 text-lg font-semibold tabular-nums">{{ alertCount }}</dd>
      </div>
    </dl>
  </section>
</template>
