<script setup>
// Which computation a period page shows: the actual figures, or the advance one made before month end.
defineProps({ basis: { type: String, default: 'actual' } })
const emit = defineEmits(['change'])
const options = [{ key: 'actual', label: 'Actual' }, { key: 'advance', label: 'Advance' }]
</script>

<template>
  <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5" role="group" aria-label="Computation">
    <button v-for="o in options" :key="o.key" type="button" :aria-pressed="basis === o.key"
      class="rounded-md px-3 py-1.5 text-sm font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :class="basis === o.key ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:text-slate-900'"
      @click="basis !== o.key && emit('change', o.key)">
      {{ o.label }}
    </button>
  </div>
</template>
