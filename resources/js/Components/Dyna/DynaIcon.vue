<script setup>
/**
 * Dyna's icon: the Atlas constellation on the Atlas blue. `chip` is a blue circle (panel header, empty state);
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
  <!-- The mark is positioned inside the circle (percentages of the circle itself), so the icon looks the same wherever it sits, even inside a wide button. -->
  <!-- theme-ok: brand colour, same in both themes -->
  <span v-if="variant === 'chip'" class="relative inline-block shrink-0 rounded-full bg-gradient-to-b from-[#0088f0] to-[#00a6fa] shadow-[inset_0_1px_0_rgba(255,255,255,0.25),0_1px_2px_rgba(0,104,214,0.35)]" aria-hidden="true">
    <DynaMark class="absolute left-[17%] top-[17%] h-[66%] w-[66%]" variant="white" :state="state" :level="level" />
  </span>
  <DynaMark v-else variant="mono" :state="state" :level="level" aria-hidden="true" />
</template>
