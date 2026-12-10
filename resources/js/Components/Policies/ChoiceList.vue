<script setup>
import AppSwitch from '@/Components/AppSwitch.vue'

const props = defineProps({
  items: { type: Array, required: true },
  modelValue: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const set = (purpose, value) => emit('update:modelValue', { ...props.modelValue, [purpose]: value })
const plain = (html) => html.replace(/<[^>]+>/g, '')
</script>

<template>
  <ul class="divide-y divide-slate-100">
    <li v-for="item in items" :key="item.purpose" class="flex items-start gap-4 py-3.5 first:pt-0 last:pb-0">
      <p class="min-w-0 flex-1 text-sm leading-relaxed text-slate-600 [&_strong]:font-semibold [&_strong]:text-slate-900" v-html="item.html" />
      <div class="flex shrink-0 items-center gap-2 pt-0.5">
        <span class="w-7 text-right text-xs font-medium" :class="modelValue[item.purpose] ? 'text-indigo-700' : 'text-slate-400'">{{ modelValue[item.purpose] ? 'Yes' : 'No' }}</span>
        <AppSwitch :model-value="!!modelValue[item.purpose]" :label="plain(item.html)" :disabled="disabled" @update:model-value="set(item.purpose, $event)" />
      </div>
    </li>
  </ul>
</template>
