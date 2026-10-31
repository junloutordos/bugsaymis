<script setup>
import { computed } from 'vue'

const props = defineProps({
  status: { type: String, required: true }, // pending | acknowledged | concurred
})

const META = {
  pending:      { label: 'Pending',      cls: 'bg-warning-50 text-warning-700 ring-warning-200/70', dot: 'bg-warning-500' },
  acknowledged: { label: 'Acknowledged', cls: 'bg-blue-50 text-blue-700 ring-blue-200/70',          dot: 'bg-blue-500' },
  concurred:    { label: 'Concurred',    cls: 'bg-success-50 text-success-700 ring-success-200/70', dot: 'bg-success-500' },
}
const meta = computed(() => META[props.status] ?? { label: props.status, cls: 'bg-slate-100 text-slate-600 ring-slate-200', dot: 'bg-slate-400' })
</script>

<template>
  <span :class="['inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-inset leading-none', meta.cls]">
    <span :class="['h-1.5 w-1.5 rounded-full', meta.dot]" />
    {{ meta.label }}
  </span>
</template>
