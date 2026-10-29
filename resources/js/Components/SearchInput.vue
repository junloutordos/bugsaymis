<script setup>
import { MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'

defineOptions({ inheritAttrs: false })

const props = defineProps({
  modelValue:  { type: String, default: '' },
  placeholder: { type: String, default: 'Search…' },
  loading:     { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'search'])

const clear = () => {
  emit('update:modelValue', '')
  emit('search')
}
</script>

<template>
  <div
    class="flex w-full min-w-[180px] items-stretch sm:max-w-sm"
    :class="$attrs.class"
    role="search"
  >
    <div class="relative flex-1">
      <input
        v-bind="{ ...$attrs, class: undefined }"
        type="text"
        :value="modelValue"
        :placeholder="placeholder"
        class="w-full rounded-l-lg border border-slate-200 bg-white py-2 pl-3 pr-8 text-sm placeholder-slate-400 hover:border-slate-300 focus:z-10 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25"
        @input="emit('update:modelValue', $event.target.value)"
        @keydown.enter.prevent="emit('search')"
      />
      <button
        v-if="modelValue"
        type="button"
        class="absolute right-2 top-1/2 -translate-y-1/2 rounded p-0.5 text-slate-400 hover:text-slate-600"
        aria-label="Clear search"
        @click="clear"
      >
        <XMarkIcon class="h-4 w-4" />
      </button>
    </div>
    <button
      type="button"
      :disabled="loading"
      @click="emit('search')"
      class="inline-flex items-center gap-1.5 rounded-r-lg border border-l-0 border-indigo-600 bg-indigo-600 px-3 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60"
      aria-label="Search"
    >
      <MagnifyingGlassIcon class="h-4 w-4" />
      <span class="hidden sm:inline">Search</span>
    </button>
  </div>
</template>
