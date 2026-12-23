<script setup>
// A header cell that holds several sorts needs a button for each.
import { ChevronUpIcon, ChevronDownIcon } from '@heroicons/vue/20/solid'

defineProps({ label: String, field: String, sort: String, dir: String })
defineEmits(['sort'])
</script>

<template>
  <button type="button" class="inline-flex items-center gap-0.5 rounded uppercase tracking-wider focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
    :class="sort === field ? 'text-indigo-700' : 'hover:text-slate-900'"
    :aria-label="`Sort by ${label}${sort === field ? (dir === 'asc' ? ', ascending' : ', descending') : ''}`"
    @click="$emit('sort', field)">
    {{ label }}
    <component :is="dir === 'asc' ? ChevronUpIcon : ChevronDownIcon" v-if="sort === field" class="h-3 w-3" aria-hidden="true" />
  </button>
</template>
