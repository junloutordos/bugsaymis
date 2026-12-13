<script setup>
import AppCard from '@/Components/AppCard.vue'
import { timeAgo } from './format'

defineProps({ feed: { type: Array, default: () => [] } })
</script>

<template>
  <AppCard title="Live feed" subtitle="Staff, newest first" padding="none">
    <p v-if="!feed.length" class="px-5 py-6 text-center text-sm text-slate-500">No staff activity right now.</p>
    <ul v-else class="max-h-80 divide-y divide-slate-100 overflow-y-auto">
      <li v-for="(row, i) in feed" :key="`${row.id}-${i}`" class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
        <span class="min-w-0">
          <span class="font-medium text-slate-900">{{ row.name }}</span>
          <span class="block truncate text-xs text-slate-500"><span class="capitalize">{{ row.device }}</span> · {{ row.place }} · {{ row.module ?? '—' }}</span>
        </span>
        <span class="shrink-0 text-xs text-slate-400">{{ timeAgo(row.at) }}</span>
      </li>
    </ul>
  </AppCard>
</template>
