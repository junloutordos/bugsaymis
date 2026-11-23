<script setup>
import { computed } from 'vue'

const props = defineProps({ points: { type: Array, default: () => [] } })

const W = 320
const H = 64
const PAD = 4

const stats = computed(() => {
  if (props.points.length < 2) return null
  const ms = props.points.map(p => p.ms)
  const min = Math.min(...ms)
  const max = Math.max(...ms)
  const span = Math.max(1, max - min)
  const path = props.points
    .map((p, i) => {
      const x = PAD + (i / (props.points.length - 1)) * (W - PAD * 2)
      const y = H - PAD - ((p.ms - min) / span) * (H - PAD * 2)
      return `${i === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`
    })
    .join(' ')
  const sorted = [...ms].sort((a, b) => a - b)
  return { path, min, max, median: sorted[Math.floor(sorted.length / 2)] }
})
</script>

<template>
  <div>
    <p v-if="!stats" class="text-sm text-slate-500 dark:text-slate-400">No response-time data yet.</p>
    <template v-else>
      <svg :viewBox="`0 0 ${W} ${H}`" class="h-16 w-full" role="img" :aria-label="`Response time over the last 24 hours, typically ${stats.median} milliseconds, between ${stats.min} and ${stats.max}`" preserveAspectRatio="none">
        <path :d="stats.path" fill="none" class="stroke-atlas dark:stroke-blue-400" stroke-width="1.75" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
      </svg>
      <p class="mt-1.5 text-xs tabular-nums text-slate-500 dark:text-slate-400">
        Response time, last 24 hours: typically {{ stats.median }} ms, from {{ stats.min }} to {{ stats.max }} ms.
      </p>
    </template>
  </div>
</template>
