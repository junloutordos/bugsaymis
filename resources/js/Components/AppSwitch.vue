<script setup>
/* An on/off switch for settings that take effect when saved. Keyboard and screen-reader friendly (role=switch). */
defineProps({
  modelValue: { type: Boolean, default: false },
  label: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
})
defineEmits(['update:modelValue'])
</script>

<template>
  <button
    type="button" role="switch" :aria-checked="modelValue" :aria-label="label" :disabled="disabled"
    :class="['relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 motion-reduce:transition-none', modelValue ? 'bg-indigo-600' : 'bg-slate-300']"
    @click="$emit('update:modelValue', !modelValue)"
  >
    <!-- theme-ok: brand colour, same in both themes -->
    <span :class="['inline-block h-5 w-5 rounded-full bg-[#fff] shadow-sm ring-0 transition-transform duration-200 motion-reduce:transition-none', modelValue ? 'translate-x-[22px]' : 'translate-x-0.5']" aria-hidden="true" />
  </button>
</template>
