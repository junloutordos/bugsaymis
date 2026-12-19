<script setup>
// One selectable answer (components A, C and D): a radio styled as a card.
defineProps({
  name:        { type: String, required: true },
  score:       { type: Number, required: true },
  label:       { type: String, required: true },
  description: { type: String, default: '' },
  examples:    { type: String, default: '' },
  modelValue:  { type: Number, default: null },
  disabled:    { type: Boolean, default: false },
  exampleLabel:{ type: String, default: 'Examples' },
})
defineEmits(['update:modelValue'])
</script>

<template>
  <label
    class="mt-2.5 block cursor-pointer rounded-xl border-[1.5px] px-4 py-3.5 transition-colors focus-within:ring-2 focus-within:ring-indigo-500"
    :class="[modelValue === score ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200 bg-white hover:border-slate-300', disabled ? 'cursor-default opacity-80' : '']"
  >
    <input type="radio" class="sr-only" :name="name" :value="score" :checked="modelValue === score" :disabled="disabled" @change="$emit('update:modelValue', score)">
    <span class="flex items-start gap-3">
      <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-md text-xs font-bold" :class="modelValue === score ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600'">{{ score }}</span>
      <span class="min-w-0">
        <span class="block text-sm font-semibold text-slate-900">{{ label }}</span>
        <span v-if="description" class="mt-0.5 block text-[13px] leading-relaxed text-slate-600">{{ description }}</span>
        <span v-if="examples" class="mt-1.5 block text-xs text-slate-500"><span class="font-medium">{{ exampleLabel }}:</span> {{ examples }}</span>
      </span>
    </span>
  </label>
</template>
