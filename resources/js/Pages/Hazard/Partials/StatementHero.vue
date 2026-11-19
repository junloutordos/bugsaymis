<script setup>
import { computed } from 'vue'
import AppBadge from '@/Components/AppBadge.vue'
import { ClockIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  row:      { type: Object, required: true },
  deadline: { type: String, default: null },
  open:     { type: Boolean, default: false },
})

const fmt = (n) => Number(n).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 1 })
const rate = computed(() => Math.round((props.row.rate ?? 0) * 100))
const risk = computed(() => ({ high: { label: 'High risk', color: 'red' }, low: { label: 'Low risk', color: 'blue' } }[props.row.risk_level] ?? { label: 'Risk level not set', color: 'slate' }))

const daysLeft = computed(() => {
  if (!props.deadline) return null
  const d = Math.ceil((new Date(`${props.deadline}T23:59:59`) - new Date()) / 86400000)
  return d
})
const deadlineText = computed(() => props.deadline
  ? new Date(`${props.deadline}T00:00:00`).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' })
  : null)
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-label="Your hazard pay summary">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Actual exposure</p>
        <p class="mt-1 flex items-baseline gap-2">
          <span class="text-4xl font-semibold tabular-nums text-indigo-700">{{ fmt(row.exposure_days) }}</span>
          <span class="text-sm text-slate-500">of {{ row.working_days }} working days</span>
        </p>
      </div>
      <div class="flex flex-col items-start gap-2 sm:items-end">
        <AppBadge :color="risk.color">{{ risk.label }}</AppBadge>
        <span v-if="open && deadlineText" class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">
          <ClockIcon class="h-3.5 w-3.5" />
          Respond by {{ deadlineText }}<template v-if="daysLeft !== null && daysLeft >= 0"> · {{ daysLeft === 0 ? 'today' : `${daysLeft} day${daysLeft === 1 ? '' : 's'} left` }}</template>
        </span>
      </div>
    </div>

    <dl class="mt-5 grid grid-cols-2 gap-3 border-t border-slate-100 pt-4 sm:grid-cols-4">
      <div>
        <dt class="text-xs text-slate-500">Rate of hazard allowance</dt>
        <dd class="mt-0.5 text-lg font-semibold tabular-nums text-slate-900">{{ rate }}%</dd>
      </div>
      <div>
        <dt class="text-xs text-slate-500">Days not in campus</dt>
        <dd class="mt-0.5 text-lg font-semibold tabular-nums text-slate-900">{{ fmt(row.days_not_in_campus) }}</dd>
      </div>
      <div>
        <dt class="text-xs text-slate-500">Days with gate pass</dt>
        <dd class="mt-0.5 text-lg font-semibold tabular-nums text-slate-900">{{ row.gatepass_days }}</dd>
      </div>
      <div>
        <dt class="text-xs text-slate-500">Incomplete punches</dt>
        <dd class="mt-0.5 text-lg font-semibold tabular-nums text-slate-900">{{ row.incomplete_days }}</dd>
      </div>
    </dl>
  </section>
</template>
