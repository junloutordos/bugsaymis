<script setup>
defineOptions({ inheritAttrs: false })
defineProps({
  modelValue: { default: '' },
  label:      { type: String,  default: null },
  error:      { type: String,  default: null },
  required:   { type: Boolean, default: false },
  rows:       { type: Number,  default: 3 },
  placeholder:{ type: String,  default: null },
  disabled:   { type: Boolean, default: false },
})
defineEmits(['update:modelValue'])

const textareaId = `app-textarea-${Math.random().toString(36).slice(2, 10)}`
const errorId = `${textareaId}-error`
</script>

<template>
  <div>
    <label v-if="label" :for="textareaId" class="block text-xs font-medium text-slate-600 mb-1.5">
      {{ label }} <span v-if="required" class="text-danger-600">*</span>
    </label>
    <textarea
      v-bind="$attrs"
      :id="textareaId"
      :value="modelValue"
      :rows="rows"
      :placeholder="placeholder"
      :disabled="disabled"
      :required="required"
      :aria-invalid="error ? 'true' : null"
      :aria-describedby="error ? errorId : null"
      @input="$emit('update:modelValue', $event.target.value)"
      class="w-full rounded-lg border px-3 py-2 text-sm text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 resize-y transition-colors"
      :class="error
        ? 'border-danger-500 bg-danger-50/40 focus:border-danger-500 focus:ring-danger-500/25'
        : disabled
          ? 'border-slate-200 bg-slate-50 cursor-not-allowed text-slate-400'
          : 'border-slate-200 bg-white hover:border-slate-300 focus:border-indigo-500 focus:ring-indigo-500/25'"
    />
    <p v-if="error" :id="errorId" class="mt-1 text-xs text-danger-600">{{ error }}</p>
  </div>
</template>
