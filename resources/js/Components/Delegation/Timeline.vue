<script setup>
import { fmtDateTime } from '@/Utils/delegation'

defineProps({ events: { type: Array, default: () => [] } })

const tone = (e) => ({ approved: 'bg-indigo-600', accepted: 'bg-indigo-600', filed: 'bg-indigo-600', declined: 'bg-red-500', rejected: 'bg-red-500', revoked: 'bg-red-500', returned: 'bg-amber-500' }[e] ?? 'bg-slate-300')
</script>

<template>
  <ol class="relative space-y-5 border-l border-slate-200 pl-6">
    <li v-for="(e, i) in events" :key="i" class="relative">
      <span class="absolute -left-[29px] top-1 h-2.5 w-2.5 rounded-full ring-4 ring-white" :class="tone(e.event)" />
      <p class="text-sm font-medium text-slate-900">{{ e.label }}</p>
      <p class="text-xs text-slate-500">{{ e.actor }} · {{ fmtDateTime(e.at) }}</p>
      <p v-if="e.note" class="mt-1 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ e.note }}</p>
    </li>
    <li v-if="!events.length" class="text-sm text-slate-500">No activity yet.</li>
  </ol>
</template>
