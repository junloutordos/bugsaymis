<script setup>
import { computed } from 'vue'
import { typeClasses } from './slipUi'

const props = defineProps({
  type: { type: String, required: true },
  label: { type: String, required: true },
})

const cls = computed(() => typeClasses(props.type))
</script>

<template>
  <span :class="['inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset whitespace-nowrap', cls]">{{ label }}</span>
</template>
