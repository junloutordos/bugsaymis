<script setup>
const props = defineProps({
  modelValue: { type: Number, default: null },
  label: { type: String, required: true },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

// Keys 1–5 score the focused group, so a rater can tab through rows without the mouse.
const onKey = (event) => {
  if (!props.disabled && /^[1-5]$/.test(event.key)) {
    event.preventDefault()
    emit('update:modelValue', Number(event.key))
  }
}
</script>

<template>
  <div role="radiogroup" :aria-label="label" class="inline-flex gap-1" @keydown="onKey">
    <button
      v-for="n in 5" :key="n" type="button" role="radio" :aria-checked="modelValue === n" :disabled="disabled"
      class="h-9 w-9 rounded-lg border text-sm font-semibold tabular-nums transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-40"
      :class="modelValue === n ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-indigo-400'"
      @click="emit('update:modelValue', n)"
    >{{ n }}</button>
  </div>
</template>
