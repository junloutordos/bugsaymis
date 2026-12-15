<script setup>
import Field from './Field.vue'
import { input } from './format'

const props = defineProps({ form: { type: Object, required: true }, who: { type: String, required: true }, errors: { type: Object, default: () => ({}) } })

const parts = [
  { key: 'last', label: 'Last name', required: true, auto: 'family-name', max: 80 },
  { key: 'first', label: 'First name', required: true, auto: 'given-name', max: 80 },
  { key: 'middle', label: 'Middle name', auto: 'additional-name', max: 60 },
  { key: 'ext', label: 'Name extension', auto: 'honorific-suffix', max: 20, hint: 'Jr., III' },
]
</script>

<template>
  <div class="grid gap-4 sm:grid-cols-2">
    <Field v-for="p in parts" :key="p.key" v-slot="{ invalid }" :name="`${who}_${p.key}`" :label="p.label" :required="p.required" :optional="!p.required" :error="errors[`${who}_${p.key}`]">
      <input v-model="form[`${who}_${p.key}`]" :class="[input, '!py-2.5', invalid && '!border-danger-600 !bg-danger-50']" :maxlength="p.max" :placeholder="p.hint"
             :autocomplete="props.who === 'scholar' && form.requester_kind !== 'self' ? 'off' : p.auto" :aria-invalid="invalid" :aria-required="p.required" />
    </Field>
  </div>
</template>
