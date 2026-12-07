<script setup>
/**
 * One headline number for the WatchTower strip. `tone` colours the icon chip
 * and value only when something is actually wrong (warn / bad).
 */
import { computed } from 'vue'

const props = defineProps({
  label:   { type: String, required: true },
  value:   { type: [String, Number], default: '—' },
  caption: { type: String, default: '' },
  icon:    { type: [Object, Function], default: null },
  tone:    { type: String, default: 'neutral' }, // neutral | good | warn | bad
  compact: { type: Boolean, default: false },    // smaller value text for long values (names, ranges)
})

const chip = computed(() => ({
  neutral: 'bg-indigo-50 text-indigo-600',
  good:    'bg-emerald-50 text-emerald-600',
  warn:    'bg-amber-50 text-amber-600',
  bad:     'bg-red-50 text-red-600',
}[props.tone] ?? 'bg-indigo-50 text-indigo-600'))

const valueColor = computed(() => ({
  warn: 'text-amber-700',
  bad:  'text-red-700',
}[props.tone] ?? 'text-slate-900'))
</script>

<template>
  <div class="flex items-center gap-3.5 rounded-xl bg-white px-4 py-3.5 shadow-sm ring-1 ring-slate-200/70">
    <span v-if="icon" class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg" :class="chip">
      <component :is="icon" class="h-5 w-5" />
    </span>
    <div class="min-w-0">
      <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ label }}</p>
      <p class="font-semibold tabular-nums leading-tight" :class="[valueColor, compact ? 'text-lg' : 'text-2xl']">{{ value }}</p>
      <p v-if="caption" class="truncate text-[11px] text-slate-400">{{ caption }}</p>
    </div>
  </div>
</template>
