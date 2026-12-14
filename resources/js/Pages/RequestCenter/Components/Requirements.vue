<script setup>
import { ref } from 'vue'
import { readFile } from './format'
import AppBadge from '@/Components/AppBadge.vue'

const props = defineProps({
  items: { type: Array, default: () => [] }, // [{key,label}]
  modelValue: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])
const problem = ref('')

const file = (key) => props.modelValue.find((a) => a.key === key)

async function pick(key, event) {
  const chosen = event.target.files?.[0]
  event.target.value = ''
  problem.value = ''
  if (!chosen) return
  if (!['application/pdf', 'image/jpeg', 'image/png'].includes(chosen.type) || chosen.size > 5 * 1024 * 1024) {
    problem.value = 'Attach a PDF, JPG or PNG of 5 MB or less.'
    return
  }
  try {
    emit('update:modelValue', [...props.modelValue.filter((a) => a.key !== key), { key, ...(await readFile(chosen)) }])
  } catch {
    problem.value = 'That file could not be read. Try another copy.'
  }
}
</script>

<template>
  <div class="space-y-2">
    <label
      v-for="item in items"
      :key="item.key"
      :class="['flex cursor-pointer flex-wrap items-center justify-between gap-2 rounded-xl border p-3 focus-within:ring-2 focus-within:ring-indigo-500', file(item.key) ? 'border-slate-200' : 'border-dashed border-slate-300']"
    >
      <span class="min-w-0">
        <span class="block text-sm font-semibold text-slate-800">{{ item.label }}</span>
        <span class="block break-all text-xs text-slate-500">{{ file(item.key)?.name ?? 'PDF, JPG or PNG, up to 5 MB' }}</span>
      </span>
      <AppBadge v-if="file(item.key)" color="green">Attached</AppBadge>
      <span v-else class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-700">Choose file</span>
      <input type="file" accept="application/pdf,image/jpeg,image/png" class="sr-only" @change="pick(item.key, $event)" />
    </label>
    <p v-if="problem" class="text-sm text-danger-600">{{ problem }}</p>
  </div>
</template>
