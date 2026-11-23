<script setup>
import IncidentCard from './IncidentCard.vue'

defineProps({
  incidents: { type: Array, required: true },
  componentNames: { type: Object, default: () => ({}) },
})
</script>

<template>
  <details v-if="incidents.length" class="group mt-6">
    <summary class="cursor-pointer select-none rounded text-sm font-semibold text-atlas outline-none hover:underline focus-visible:ring-2 focus-visible:ring-atlas dark:text-blue-400">
      Older incidents ({{ incidents.length }})
    </summary>
    <div class="mt-4 space-y-4">
      <IncidentCard v-for="i in incidents" :key="i.id" :incident="i" :component-names="componentNames" />
    </div>
  </details>
</template>
