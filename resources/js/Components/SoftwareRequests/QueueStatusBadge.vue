<script setup>
import { computed } from 'vue'
import { QUEUE_STATUS_META } from './meta'

const props = defineProps({ status: { type: String, required: true } })
const meta = computed(() => QUEUE_STATUS_META[props.status] ?? { label: props.status, badge: 'bg-slate-50 text-slate-600 ring-slate-200', dot: 'bg-slate-400' })
</script>

<template>
  <span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="meta.badge">
    <span class="h-1.5 w-1.5 rounded-full" :class="meta.dot" aria-hidden="true" />
    {{ meta.label }}
  </span>
</template>
