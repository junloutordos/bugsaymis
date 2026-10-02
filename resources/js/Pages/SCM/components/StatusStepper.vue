<script setup>
const props = defineProps({ status: String })
const steps = [
  { key: 'draft', label: 'Draft' },
  { key: 'submitted', label: 'Submitted' },
  { key: 'checked', label: 'Checked' },
  { key: 'locked', label: 'Locked' },
]
const index = () => steps.findIndex((s) => s.key === props.status)
</script>

<template>
  <ol class="flex items-center gap-2 text-xs font-medium">
    <li v-for="(s, i) in steps" :key="s.key" class="flex items-center gap-2">
      <span class="flex h-6 w-6 items-center justify-center rounded-full border text-[11px]"
        :class="i < index() ? 'border-emerald-500 bg-emerald-500 text-white' : i === index() ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 text-slate-400'">
        {{ i < index() ? '✓' : i + 1 }}
      </span>
      <span :class="i === index() ? 'text-slate-900' : 'text-slate-500'">{{ s.label }}</span>
      <span v-if="i < steps.length - 1" class="h-px w-6 bg-slate-300" />
    </li>
  </ol>
</template>
