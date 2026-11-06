<script setup>
// Calendar-style tile for a gate pass date. Amber when it is today, rose when the date has passed,
// indigo otherwise, so an approver can scan a list for the urgent ones.
import { computed } from 'vue'

const props = defineProps({
  tile: { type: Object, default: null },   // { month: 'NOV', day: '13', weekday: 'Fri' }
  when: { type: Object, default: null },   // { key: today|tomorrow|upcoming|past, label }
  size: { type: String, default: 'md' },   // md | lg
})

const band = computed(() => ({ today: 'bg-amber-500', past: 'bg-rose-500' }[props.when?.key] ?? 'bg-indigo-600'))
const sizing = computed(() => props.size === 'lg'
  ? { box: 'h-[4.75rem] w-16', month: 'py-0.5 text-[11px]', day: 'text-2xl', weekday: 'text-[11px]' }
  : { box: 'h-14 w-12', month: 'py-px text-[10px]', day: 'text-lg', weekday: 'text-[10px]' })
</script>

<template>
  <div :class="['flex shrink-0 flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm', sizing.box]" aria-hidden="true">
    <template v-if="tile">
      <div :class="['text-center font-semibold uppercase tracking-wider text-white', band, sizing.month]">{{ tile.month }}</div>
      <div class="flex flex-1 flex-col items-center justify-center">
        <span :class="['font-bold leading-none text-slate-900', sizing.day]">{{ tile.day }}</span>
        <span :class="['mt-0.5 leading-none text-slate-400', sizing.weekday]">{{ tile.weekday }}</span>
      </div>
    </template>
    <div v-else class="flex flex-1 items-center justify-center text-xs font-medium text-slate-400">No date</div>
  </div>
</template>
