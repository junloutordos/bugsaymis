<script setup>
import { peso, input } from './format'

const props = defineProps({
  documents: { type: Array, default: () => [] },
  modelValue: { type: Array, default: () => [] },
  pages: { type: Object, default: () => ({}) },
  errors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:modelValue'])

const toggle = (id) => emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id])
</script>

<template>
  <div class="space-y-2.5" data-field="documents">
    <div
      v-for="doc in documents"
      :key="doc.id"
      :class="['rounded-2xl border p-4 ring-1 ring-inset transition-colors', modelValue.includes(doc.id) ? 'border-indigo-600 bg-indigo-50 ring-indigo-600' : 'border-slate-200 bg-white ring-transparent hover:border-indigo-400']"
    >
      <label class="flex cursor-pointer items-start gap-3">
        <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600" :checked="modelValue.includes(doc.id)" @change="toggle(doc.id)" />
        <span class="min-w-0 flex-1">
          <span class="block text-sm font-semibold text-slate-800">{{ doc.name }}</span>
          <span v-if="doc.description" class="block text-xs text-slate-500">{{ doc.description }}</span>
          <span class="block text-xs text-slate-500">{{ doc.processing_days }} working days</span>
        </span>
        <span class="shrink-0 text-sm font-bold text-slate-900">{{ peso(doc.fee) }}<span v-if="doc.fee_unit === 'per_page'" class="font-normal text-slate-500"> a page</span></span>
      </label>
      <div v-if="doc.fee_unit === 'per_page' && modelValue.includes(doc.id)" :data-field="`pages.${doc.id}`" class="mt-3 pl-7">
        <label class="flex items-center gap-2 text-xs font-semibold text-slate-600">
          <span>Number of pages <span class="text-danger-600" aria-hidden="true">*</span></span>
          <input v-model.number="pages[doc.id]" type="number" min="1" max="200" placeholder="1" :class="[input, '!w-24']" />
        </label>
        <p v-if="errors[`pages.${doc.id}`]" class="mt-1 text-xs font-medium text-danger-600" role="alert">{{ errors[`pages.${doc.id}`] }}</p>
      </div>
    </div>
    <p v-if="!documents.length" class="text-sm text-slate-500">No documents are offered here yet.</p>
    <p v-if="errors.documents" class="text-sm font-medium text-danger-600" role="alert">{{ errors.documents }}</p>
  </div>
</template>
