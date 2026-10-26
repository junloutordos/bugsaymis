<script setup>
// Percentage bar with warn/danger thresholds (amber 70%, red 90%).
import { computed } from 'vue'

const props = defineProps({
  label: { type: String, required: true },
  value: { type: Number, default: null },
})

const pct = computed(() => Math.min(100, Math.max(0, props.value ?? 0)))
const bar = computed(() => (pct.value >= 90 ? 'bg-red-500' : pct.value >= 70 ? 'bg-amber-500' : 'bg-indigo-500'))
</script>

<template>
  <div>
    <div class="mb-1.5 flex items-baseline justify-between">
      <span class="text-xs text-slate-500">{{ label }}</span>
      <span class="text-sm font-semibold tabular-nums text-slate-800">{{ value ?? '—' }}<span v-if="value !== null" class="text-xs font-normal text-slate-400">%</span></span>
    </div>
    <div class="h-1.5 overflow-hidden rounded-full bg-slate-100">
      <div class="h-full rounded-full transition-all duration-500" :class="bar" :style="{ width: pct + '%' }" />
    </div>
  </div>
</template>
