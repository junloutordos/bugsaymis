<script setup>
import { PlusCircleIcon, AdjustmentsHorizontalIcon, WrenchScrewdriverIcon } from '@heroicons/vue/24/outline'
import { TYPE_META } from './meta'

defineProps({ modelValue: { type: String, default: '' }, error: { type: String, default: null } })
defineEmits(['update:modelValue'])

const icons = { new_module: PlusCircleIcon, enhancement: AdjustmentsHorizontalIcon, modification: WrenchScrewdriverIcon }
</script>

<template>
  <fieldset>
    <legend class="mb-2 block text-xs font-medium text-slate-600">What do you need? <span class="text-red-500">*</span></legend>
    <div class="grid gap-3 sm:grid-cols-3" role="radiogroup">
      <button
        v-for="(meta, key) in TYPE_META"
        :key="key"
        type="button"
        role="radio"
        :aria-checked="modelValue === key"
        :class="[
          'rounded-xl border p-4 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
          modelValue === key ? 'border-indigo-600 bg-indigo-50/60 ring-1 ring-indigo-600' : 'border-slate-200 bg-white hover:border-slate-300',
        ]"
        @click="$emit('update:modelValue', key)"
      >
        <component :is="icons[key]" :class="['h-6 w-6', modelValue === key ? 'text-indigo-600' : 'text-slate-400']" />
        <p class="mt-3 text-sm font-semibold text-indigo-900">{{ meta.label }}</p>
        <p class="mt-1 text-xs leading-relaxed text-slate-500">{{ meta.help }}</p>
      </button>
    </div>
    <p v-if="error" class="mt-1.5 text-xs text-red-600">{{ error }}</p>
  </fieldset>
</template>
