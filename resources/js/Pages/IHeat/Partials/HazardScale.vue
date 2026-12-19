<script setup>
// One hazard type in component B: a 1–5 scale with the description of the chosen level shown underneath.
const props = defineProps({
  name:       { type: String, required: true },
  label:      { type: String, required: true },
  levels:     { type: Object, required: true }, // { 1: text, … 5: text }
  modelValue: { type: Number, default: null },
  disabled:   { type: Boolean, default: false },
})
defineEmits(['update:modelValue'])

const NAMES = { 1: 'Minimal', 2: 'Low', 3: 'Moderate', 4: 'High', 5: 'Very High' }
</script>

<template>
  <fieldset class="border-t border-slate-100 py-4 first:border-t-0 first:pt-0">
    <legend class="flex w-full items-center justify-between text-sm font-semibold text-slate-900">
      {{ label }}
      <span v-if="modelValue" class="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold text-indigo-700">{{ modelValue }} · {{ NAMES[modelValue] }}</span>
      <span v-else class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-700">Choose a level</span>
    </legend>
    <div class="mt-2 grid grid-cols-5 gap-1.5">
      <label v-for="n in 5" :key="n" class="flex cursor-pointer">
        <input type="radio" class="peer sr-only" :name="name" :value="n" :checked="modelValue === n" :disabled="disabled" @change="$emit('update:modelValue', n)">
        <span class="block w-full rounded-lg border-[1.5px] border-slate-200 bg-white px-1 py-2 text-center text-xs font-semibold text-slate-600 transition-colors hover:border-slate-300 peer-checked:border-indigo-600 peer-checked:bg-indigo-600 peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-500 peer-focus-visible:ring-offset-1">
          {{ n }}
          <span class="block text-[10.5px] font-medium opacity-80">{{ NAMES[n] }}</span>
        </span>
      </label>
    </div>
    <p class="mt-2 rounded-lg bg-slate-50 px-3 py-2 text-[12.5px] leading-relaxed text-slate-600">
      {{ modelValue ? levels[modelValue] : 'Select a level to read what it means. If this hazard is not in your work place at all, choose 1.' }}
    </p>
  </fieldset>
</template>
