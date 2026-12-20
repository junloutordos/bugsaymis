<script setup>
const props = defineProps({
  color: { type: String, default: 'slate' }, // slate | indigo | green | amber | red | orange | blue | purple
})

const colorMap = {
  slate:  'bg-slate-100 text-slate-600 ring-slate-300/50',
  indigo: 'bg-indigo-50 text-indigo-700 ring-indigo-600/15',
  blue:   'bg-blue-50 text-blue-700 ring-blue-600/15',
  green:  'bg-success-50 text-success-700 ring-success-600/15',
  amber:  'bg-warning-50 text-warning-700 ring-warning-600/20',
  orange: 'bg-orange-50 text-orange-700 ring-orange-600/15',
  red:    'bg-danger-50 text-danger-600 ring-danger-600/15',
  purple: 'bg-purple-50 text-purple-700 ring-purple-600/15',
}

const cls = colorMap[props.color] ?? colorMap.slate
</script>

<template>
  <span :class="['inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium leading-none ring-1 ring-inset', cls]">
    <slot />
  </span>
</template>
