<script setup>
import { peso, CLASSES, input } from './format'

const props = defineProps({
  documents: { type: Array, default: () => [] },
  modelValue: { type: Array, default: () => [] },
  pages: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:modelValue'])

const toggle = (id) => emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id])
</script>

<template>
  <div class="space-y-2">
    <div
      v-for="doc in documents"
      :key="doc.id"
      :class="['rounded-xl border p-3', modelValue.includes(doc.id) ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200']"
    >
      <label class="flex cursor-pointer items-center gap-3">
        <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600" :checked="modelValue.includes(doc.id)" @change="toggle(doc.id)" />
        <span class="min-w-0 flex-1">
          <span class="block text-sm font-semibold text-slate-800">{{ doc.name }}</span>
          <span class="block text-xs text-slate-500">{{ doc.processing_days }} working days, {{ CLASSES[doc.arta_class] }}</span>
        </span>
        <span class="text-sm font-semibold text-slate-800">{{ peso(doc.fee) }}<span v-if="doc.fee_unit === 'per_page'" class="font-normal text-slate-500"> a page</span></span>
      </label>
      <label v-if="doc.fee_unit === 'per_page' && modelValue.includes(doc.id)" class="mt-2 flex items-center gap-2 pl-7 text-xs text-slate-600">
        Number of pages
        <input v-model.number="pages[doc.id]" type="number" min="1" max="200" :class="[input, '!w-24']" />
      </label>
    </div>
    <p v-if="!documents.length" class="text-sm text-slate-500">No documents are offered here yet.</p>
  </div>
</template>
