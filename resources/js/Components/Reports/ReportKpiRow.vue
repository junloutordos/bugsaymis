<script setup>
import { formatReportValue } from '@/Utils/reportFormat'

defineProps({ items: { type: Array, default: () => [] } })
</script>

<template>
  <div v-if="items.length" class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
    <div v-for="kpi in items" :key="kpi.label" class="rounded-2xl bg-white px-4 py-3 shadow-sm ring-1 ring-slate-200/70">
      <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ kpi.label }}</p>
      <p class="mt-1 font-heading text-2xl font-semibold text-slate-900">{{ formatReportValue(kpi.value, kpi.format) }}</p>
    </div>
  </div>
</template>
