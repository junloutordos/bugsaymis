<script setup>
defineProps({ modelValue: { type: Number, required: true } })
defineEmits(['update:modelValue'])
const OPTIONS = [7, 30, 90]
</script>

<template>
  <div class="inline-flex rounded-lg bg-slate-100/80 p-0.5 ring-1 ring-inset ring-slate-200/60" role="group" aria-label="Date range">
    <button
      v-for="d in OPTIONS" :key="d" type="button"
      class="rounded-md px-3 py-1.5 text-xs font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :class="modelValue === d ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200/80' : 'text-slate-500 hover:text-slate-800'"
      :aria-pressed="modelValue === d"
      @click="$emit('update:modelValue', d)"
    >{{ d }} days</button>
  </div>
</template>
