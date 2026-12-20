<script setup>
defineOptions({ inheritAttrs: false })
defineProps({
  modelValue: { default: '' },
  label:      { type: String,  default: null },
  error:      { type: String,  default: null },
  required:   { type: Boolean, default: false },
  disabled:   { type: Boolean, default: false },
  placeholder:{ type: String,  default: 'Select…' },
  showBlank:  { type: Boolean, default: true },
})
defineEmits(['update:modelValue'])

const selectId = `app-select-${Math.random().toString(36).slice(2, 10)}`
const errorId = `${selectId}-error`
</script>

<template>
  <div>
    <label v-if="label" :for="selectId" class="block text-xs font-medium text-slate-600 mb-1.5">
      {{ label }} <span v-if="required" class="text-danger-600">*</span>
    </label>
    <select
      v-bind="$attrs"
      :id="selectId"
      :value="modelValue"
      :disabled="disabled"
      :required="required"
      :aria-invalid="error ? 'true' : null"
      :aria-describedby="error ? errorId : null"
      @change="$emit('update:modelValue', $event.target.value)"
      class="w-full rounded-lg border px-3 py-2 text-sm text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 transition-colors"
      :class="error
        ? 'border-danger-500 bg-danger-50/40 focus:border-danger-500 focus:ring-danger-500/25'
        : disabled
          ? 'border-slate-200 bg-slate-50 cursor-not-allowed text-slate-400'
          : 'border-slate-200 bg-white hover:border-slate-300 focus:border-indigo-500 focus:ring-indigo-500/25'"
    >
      <option v-if="showBlank" value="">{{ placeholder }}</option>
      <slot />
    </select>
    <p v-if="error" :id="errorId" class="mt-1 text-xs text-danger-600">{{ error }}</p>
  </div>
</template>
