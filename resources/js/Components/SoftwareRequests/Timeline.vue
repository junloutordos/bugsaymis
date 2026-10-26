<script setup>
import { formatDate, STATUS_META } from './meta'

defineProps({ events: { type: Array, required: true } })

const label = (e) => {
  if (e.type === 'status_changed') {
    const name = (s) => STATUS_META[s]?.label ?? s
    return `Status changed: ${name(e.meta?.from)} → ${name(e.meta?.to)}`
  }
  return LABELS[e.type] ?? e.type
}

const LABELS = {
  submitted: 'Request submitted', comment: 'Comment', needs_info: 'More information requested',
  approved: 'Approved', declined: 'Declined', deferred: 'Deferred', agent_status: 'Development update',
  released: 'Released', triaged: 'Analysis completed', triage_failed: 'Analysis failed',
}
const DOT = {
  approved: 'bg-green-500', released: 'bg-green-500', declined: 'bg-red-500', needs_info: 'bg-amber-500',
  triage_failed: 'bg-red-400', triaged: 'bg-slate-300', comment: 'bg-indigo-400',
}
</script>

<template>
  <ol class="relative space-y-5 border-l border-slate-200 pl-5">
    <li v-for="e in events" :key="e.id" class="relative">
      <span :class="['absolute -left-[25px] top-1.5 h-2.5 w-2.5 rounded-full ring-4 ring-white', DOT[e.type] ?? 'bg-indigo-600']"></span>
      <p class="text-sm font-medium text-slate-800">{{ label(e) }}</p>
      <p class="text-xs text-slate-500">{{ e.actor }} · {{ formatDate(e.created_at, true) }}</p>
      <p v-if="e.body" class="mt-1.5 whitespace-pre-wrap rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ e.body }}</p>
    </li>
  </ol>
</template>
