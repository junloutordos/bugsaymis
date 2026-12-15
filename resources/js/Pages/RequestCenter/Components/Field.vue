<!-- A labelled input: red star when required, its own message when wrong. -->
<script setup>
import { label as labelClass } from './format'

defineProps({ name: String, label: String, required: Boolean, optional: Boolean, error: String })
</script>

<template>
  <div :data-field="name">
    <label class="block">
      <span :class="labelClass">{{ label }} <span v-if="required" class="text-danger-600" aria-hidden="true">*</span><span v-if="optional" class="font-normal text-slate-400">(optional)</span></span>
      <slot :invalid="!!error" />
    </label>
    <p v-if="error" class="mt-1 text-xs font-medium text-danger-600" role="alert">{{ error }}</p>
  </div>
</template>
