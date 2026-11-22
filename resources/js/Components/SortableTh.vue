<script setup>
import { ChevronUpIcon, ChevronDownIcon } from '@heroicons/vue/20/solid'
import { TH } from '@/Composables/useTableClasses'

defineProps({
  label: String,
  field: String,
  sort: { type: String, default: '' },
  dir: { type: String, default: 'asc' },
})
defineEmits(['sort'])
</script>

<template>
  <th :class="TH" :aria-sort="sort === field ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'">
    <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 rounded" @click="$emit('sort', field)">
      {{ label }}
      <span class="flex flex-col -space-y-1.5" aria-hidden="true">
        <ChevronUpIcon class="h-3 w-3" :class="sort === field && dir === 'asc' ? 'text-indigo-600' : 'text-slate-300'" />
        <ChevronDownIcon class="h-3 w-3" :class="sort === field && dir === 'desc' ? 'text-indigo-600' : 'text-slate-300'" />
      </span>
    </button>
  </th>
</template>
