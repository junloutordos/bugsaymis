<script setup>
import { formatDateTime, relativeDay } from '@/Composables/useCommitteeUi'

/**
 * Vertical activity rail. items: [{ id, title, subtitle, at, tone, detail }]
 * tone: indigo | green | amber | red | slate
 */
defineProps({
  items: { type: Array, default: () => [] },
  emptyText: { type: String, default: 'Nothing recorded yet.' },
})

const DOT = {
  indigo: 'bg-indigo-500',
  green: 'bg-success-500',
  amber: 'bg-warning-500',
  red: 'bg-danger-500',
  slate: 'bg-slate-400',
}
</script>

<template>
  <p v-if="!items.length" class="py-6 text-center text-sm italic text-slate-400">{{ emptyText }}</p>
  <ol v-else class="relative ml-2 space-y-5 border-l border-slate-200">
    <li v-for="item in items" :key="item.id" class="relative ml-5">
      <span :class="['absolute -left-[26px] top-1 h-3 w-3 rounded-full border-2 border-white ring-1 ring-slate-200', DOT[item.tone] ?? DOT.slate]" aria-hidden="true"></span>
      <div class="flex flex-wrap items-baseline justify-between gap-x-3">
        <p class="text-sm font-medium text-slate-800">{{ item.title }}</p>
        <p v-if="item.at" class="text-xs tabular-nums text-slate-400" :title="formatDateTime(item.at)">
          {{ relativeDay(item.at) }} · {{ formatDateTime(item.at) }}
        </p>
      </div>
      <p v-if="item.subtitle" class="text-xs text-slate-500">{{ item.subtitle }}</p>
      <p v-if="item.detail" class="mt-1 inline-block rounded-lg bg-slate-50 px-2 py-1 text-xs text-slate-500">{{ item.detail }}</p>
    </li>
  </ol>
</template>
