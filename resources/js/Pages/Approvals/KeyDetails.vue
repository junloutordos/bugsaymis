<script setup>
// The facts an approver decides on, as compact "label value" lines. The first line (usually the dates) is emphasised.
import { eventWhenClass } from './inboxFormat.js'

defineProps({
  details: { type: Array, default: () => [] },
  when:    { type: Object, default: null },   // "Today" / "In 3 days" chip beside the first line
})
</script>

<template>
  <p v-if="!details.length" class="text-xs text-slate-400">—</p>
  <dl v-else class="space-y-0.5 text-xs">
    <div v-for="(d, i) in details" :key="d.label" class="flex gap-1.5">
      <dt class="shrink-0 text-slate-400">{{ d.label }}</dt>
      <dd :class="['min-w-0 break-words', i === 0 ? 'font-semibold text-slate-900' : 'text-slate-700']">
        {{ d.value }}
        <span v-if="i === 0 && when" :class="['ml-1 inline-block whitespace-nowrap rounded-full px-1.5 py-px text-[10px] font-semibold', eventWhenClass(when)]">{{ when.label }}</span>
      </dd>
    </div>
  </dl>
</template>
