<script setup>
import { computed, reactive } from 'vue'
import { CheckCircleIcon } from '@heroicons/vue/24/solid'
import { readFile } from './format'
import { MAX_FILE, totalBytes } from './requestForm'

const props = defineProps({
  items: { type: Array, default: () => [] }, // [{key,label,required}]
  modelValue: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['update:modelValue'])
const problems = reactive({})

const file = (key) => props.modelValue.find((a) => a.key === key)
const used = computed(() => (totalBytes(props.modelValue) / 1024 / 1024).toFixed(1))
const problemFor = (key) => problems[key] ?? props.errors[`attachments.${key}`]
const without = (key) => props.modelValue.filter((a) => a.key !== key)

async function pick(key, event) {
  const chosen = event.target.files?.[0]
  event.target.value = ''
  delete problems[key]
  if (!chosen) return
  if (!['application/pdf', 'image/jpeg', 'image/png'].includes(chosen.type)) {
    problems[key] = `${chosen.name} is not a PDF, JPG or PNG.`
    return
  }
  if (chosen.size > MAX_FILE) {
    problems[key] = `${chosen.name} is ${(chosen.size / 1024 / 1024).toFixed(1)} MB. Choose a file of 5 MB or less.`
    return
  }
  try {
    emit('update:modelValue', [...without(key), { key, ...(await readFile(chosen)) }])
  } catch {
    problems[key] = 'That file could not be read. Try another copy.'
  }
}
</script>

<template>
  <div class="space-y-2.5">
    <div v-for="item in items" :key="item.key" :data-field="`attachments.${item.key}`">
      <label :class="['flex cursor-pointer flex-wrap items-center justify-between gap-3 rounded-2xl border p-4 focus-within:ring-2 focus-within:ring-indigo-500',
        problemFor(item.key) ? 'border-danger-600 bg-danger-50' : file(item.key) ? 'border-success-100 bg-success-50' : 'border-dashed border-slate-300 bg-white hover:border-indigo-500']">
        <span class="min-w-0 flex-1">
          <span class="block text-sm font-semibold text-slate-800">{{ item.label }} <span v-if="item.required !== false" class="text-danger-600" aria-hidden="true">*</span><span v-else class="font-normal text-slate-400">(optional)</span></span>
          <span class="block break-all text-xs text-slate-500">{{ file(item.key)?.name ?? 'PDF, JPG or PNG, up to 5 MB' }}</span>
        </span>
        <span v-if="file(item.key)" class="flex items-center gap-1 text-xs font-bold text-success-700"><CheckCircleIcon class="h-5 w-5" />Attached</span>
        <span v-else class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700">Choose file</span>
        <input type="file" accept="application/pdf,image/jpeg,image/png" class="sr-only" :aria-required="item.required !== false" @change="pick(item.key, $event)" />
      </label>
      <p v-if="problemFor(item.key)" class="mt-1 text-xs font-medium text-danger-600" role="alert">{{ problemFor(item.key) }}</p>
    </div>
    <p v-if="modelValue.length" class="text-xs text-slate-500">{{ used }} MB of 12 MB used.</p>
    <p v-if="errors.attachments" data-field="attachments" class="text-sm font-medium text-danger-600" role="alert">{{ errors.attachments }}</p>
  </div>
</template>
