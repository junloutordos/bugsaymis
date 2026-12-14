<script setup>
import AppBadge from '@/Components/AppBadge.vue'
import { day, statusColor } from './format'

defineProps({ request: { type: Object, required: true } })
</script>

<template>
  <div class="flex flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white sm:flex-row">
    <div class="min-w-0 flex-1 p-5">
      <p class="text-xs text-slate-500">Request number</p>
      <p class="mb-2 text-3xl font-bold tracking-tight text-slate-900 tabular-nums">{{ request.number }}</p>
      <p class="text-sm font-semibold text-slate-800">{{ request.documents.join(', ') }}</p>
      <p class="text-xs text-slate-500">Filed {{ day(request.submitted_at) }} by {{ request.requester_name }}</p>
    </div>
    <div class="flex flex-col items-start justify-center gap-1 border-t-2 border-dashed border-slate-300 bg-indigo-50 p-5 sm:w-52 sm:border-l-2 sm:border-t-0">
      <p class="text-xs text-slate-500">{{ request.released_at ? 'Released' : 'Expected by' }}</p>
      <p class="text-2xl font-bold text-indigo-600">{{ request.released_at ? day(request.released_at) : request.due_date ? day(request.due_date) : 'Once received' }}</p>
      <AppBadge :color="statusColor[request.status]">{{ request.status_label }}</AppBadge>
    </div>
  </div>
</template>
