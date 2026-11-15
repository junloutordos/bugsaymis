<script setup>
/**
 * Dyna's icon: the Atlas constellation on the Atlas blue. `chip` is a rounded blue square (panel header, empty state);
 * `mono` is the bare constellation in the surrounding text colour (toolbar buttons, sidebar). `state` animates it
 * (idle|listening|thinking|speaking|off), so the same icon can show Dyna working.
 */
import DynaMark from './DynaMark.vue'

defineProps({
  variant: { type: String, default: 'mono' },
  state: { type: String, default: 'idle' },
  level: { type: Number, default: 0 },
})
</script>

<template>
  <span v-if="variant === 'chip'" class="inline-flex shrink-0 items-center justify-center rounded-lg bg-gradient-to-b from-[#0088f0] to-[#00a6fa] p-[16%]" aria-hidden="true">
    <DynaMark class="h-full w-full" variant="white" :state="state" :level="level" />
  </span>
  <DynaMark v-else variant="mono" :state="state" :level="level" aria-hidden="true" />
</template>
