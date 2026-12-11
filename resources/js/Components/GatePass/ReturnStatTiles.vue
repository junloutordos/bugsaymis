<script setup>
import { computed } from 'vue'
import { DocumentTextIcon, UserGroupIcon, ClockIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ stats: { type: Object, required: true } })

const tiles = computed(() => [
  { label: 'Unreturned passes', value: props.stats.passes, icon: DocumentTextIcon, tone: props.stats.passes ? 'text-amber-600 bg-amber-50' : 'text-indigo-600 bg-indigo-50' },
  { label: 'Employees', value: props.stats.employees, icon: UserGroupIcon, tone: 'text-indigo-600 bg-indigo-50' },
  { label: 'Over 7 working days', value: props.stats.over_seven, icon: ClockIcon, tone: props.stats.over_seven ? 'text-rose-600 bg-rose-50' : 'text-indigo-600 bg-indigo-50' },
  { label: 'Return rate', value: props.stats.return_rate === null ? '—' : `${props.stats.return_rate}%`, icon: CheckCircleIcon, tone: 'text-indigo-600 bg-indigo-50' },
])
</script>

<template>
  <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
    <div v-for="t in tiles" :key="t.label" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70 sm:p-5">
      <div class="flex items-start justify-between gap-2">
        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t.label }}</dt>
        <span :class="['hidden rounded-lg p-1.5 sm:block', t.tone]"><component :is="t.icon" class="h-4 w-4" aria-hidden="true" /></span>
      </div>
      <dd class="mt-2 font-heading text-2xl font-semibold tabular-nums text-slate-900 sm:text-3xl">{{ t.value }}</dd>
    </div>
  </dl>
</template>
