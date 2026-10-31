<script setup>
/**
 * StatCard — compact KPI tile used across the Committee screens.
 * tone: indigo | green | amber | red | slate
 */
defineProps({
  label: { type: String, required: true },
  value: { type: [String, Number], default: '—' },
  hint:  { type: String, default: null },
  icon:  { type: [Object, Function], default: null },
  tone:  { type: String, default: 'indigo' },
})

const TONES = {
  indigo: { ring: 'bg-indigo-50 text-indigo-600', bar: 'from-indigo-500 to-indigo-300' },
  green:  { ring: 'bg-success-50 text-success-700', bar: 'from-success-500 to-success-100' },
  amber:  { ring: 'bg-warning-50 text-warning-700', bar: 'from-warning-500 to-warning-100' },
  red:    { ring: 'bg-danger-50 text-danger-600', bar: 'from-danger-500 to-danger-100' },
  slate:  { ring: 'bg-slate-100 text-slate-600', bar: 'from-slate-400 to-slate-200' },
}
</script>

<template>
  <div class="relative overflow-hidden rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
    <span :class="['absolute inset-y-0 left-0 w-1 bg-gradient-to-b', (TONES[tone] ?? TONES.indigo).bar]" aria-hidden="true"></span>
    <div class="flex items-start justify-between gap-3 pl-1.5">
      <div class="min-w-0">
        <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ label }}</p>
        <p class="mt-1 font-heading text-2xl font-semibold leading-none tabular-nums text-slate-900">{{ value }}</p>
        <p v-if="hint" class="mt-1.5 truncate text-xs text-slate-500">{{ hint }}</p>
      </div>
      <span v-if="icon" :class="['flex h-9 w-9 shrink-0 items-center justify-center rounded-lg', (TONES[tone] ?? TONES.indigo).ring]">
        <component :is="icon" class="h-5 w-5" />
      </span>
    </div>
  </div>
</template>
