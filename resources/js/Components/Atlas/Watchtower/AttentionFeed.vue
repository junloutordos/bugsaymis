<script setup>
import { CheckCircleIcon, ExclamationTriangleIcon, InformationCircleIcon, XCircleIcon } from '@heroicons/vue/24/outline'
import AppCard from '@/Components/AppCard.vue'

defineProps({ items: { type: Array, default: () => [] } })

const ICON = { danger: XCircleIcon, warning: ExclamationTriangleIcon, info: InformationCircleIcon }
const CHIP = { danger: 'bg-red-50 text-red-600', warning: 'bg-amber-50 text-amber-600', info: 'bg-indigo-50 text-indigo-600' }
</script>

<template>
  <AppCard title="Needs attention" subtitle="Live problems and insights, most urgent first">
    <div v-if="!items.length" class="flex items-center justify-center gap-2 py-6 text-sm text-emerald-700">
      <CheckCircleIcon class="h-5 w-5" /> All clear — nothing needs attention right now.
    </div>
    <ul v-else class="divide-y divide-slate-100">
      <li v-for="item in items" :key="item.id" class="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
        <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg" :class="CHIP[item.tone]">
          <component :is="ICON[item.tone]" class="h-4 w-4" />
        </span>
        <div class="min-w-0">
          <p class="text-sm font-medium text-slate-900">{{ item.title }}</p>
          <p class="text-xs text-slate-500">{{ item.detail }}</p>
        </div>
      </li>
    </ul>
  </AppCard>
</template>
