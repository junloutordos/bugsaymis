<script setup>
import { computed } from 'vue'
import { CheckCircleIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

// One 100% pool (Core or Support): big total, status, and a proportional bar with one segment per function.
const props = defineProps({
  title:  { type: String, required: true },
  rows:   { type: Array, default: () => [] },   // functions counted in this pool: { id, label, weight_percent, weight_mode }
  total:  { type: Number, default: 0 },
})

const SHADES = ['bg-indigo-600', 'bg-indigo-500', 'bg-indigo-400', 'bg-indigo-300']

const status = computed(() => {
  if (!props.rows.length) return { key: 'empty', text: 'No functions yet', tone: 'text-slate-500' }
  if (props.total > 100.005) return { key: 'over', text: `${(props.total - 100).toFixed(2)}% over`, tone: 'text-danger-600' }
  if (Math.abs(props.total - 100) <= 0.005) return { key: 'full', text: 'Fully allocated', tone: 'text-success-700' }
  return { key: 'under', text: `${(100 - props.total).toFixed(2)}% unassigned`, tone: 'text-warning-700' }
})

const segments = computed(() => props.rows
  .filter(r => Number(r.weight_percent) > 0)
  .map((r, i) => ({
    id: r.id,
    label: r.label,
    width: Math.min(100, Number(r.weight_percent)),
    cls: r.weight_mode === 'locked' ? 'bg-slate-700' : SHADES[i % SHADES.length],
    title: `${r.label} — ${Number(r.weight_percent).toFixed(2)}%${r.weight_mode === 'locked' ? ' (fixed)' : ''}`,
  })))

const fmt = (n) => Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
</script>

<template>
  <div class="rounded-xl border border-slate-200 bg-white p-4">
    <div class="flex items-start justify-between gap-3">
      <div>
        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ title }}</p>
        <p class="mt-1 flex items-baseline gap-1">
          <span class="font-heading text-2xl font-semibold tabular-nums text-slate-900">{{ fmt(total) }}</span>
          <span class="text-sm text-slate-400">/ 100%</span>
        </p>
      </div>
      <div :class="['flex items-center gap-1.5 text-xs font-medium', status.tone]">
        <CheckCircleIcon v-if="status.key === 'full'" class="w-4 h-4" />
        <ExclamationTriangleIcon v-else-if="status.key === 'over' || status.key === 'under'" class="w-4 h-4" />
        {{ status.text }}
      </div>
    </div>

    <div class="mt-3 flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full bg-slate-100" role="img"
         :aria-label="`${title} weights: ${fmt(total)} of 100 percent`">
      <div v-for="s in segments" :key="s.id" :class="[s.cls, 'h-full transition-all duration-300']"
           :style="{ width: s.width + '%' }" :title="s.title" />
    </div>

    <p class="mt-2 text-xs text-slate-500">
      {{ rows.length }} {{ rows.length === 1 ? 'function' : 'functions' }}
      <template v-if="rows.length > 1 && status.key === 'full'"> · shared automatically unless fixed</template>
    </p>
  </div>
</template>
