<script setup>
import { InboxIcon } from '@heroicons/vue/24/outline'

defineProps({
  title:    { type: String, default: 'No records found' },
  subtitle: { type: String, default: null },
  icon:     { type: [Object, Function], default: null },
})
</script>

<template>
  <div class="py-16 text-center">
    <span class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-full bg-indigo-50 ring-1 ring-indigo-100">
      <component :is="icon ?? InboxIcon" class="h-6 w-6 text-indigo-400" />
    </span>
    <p class="text-sm font-medium text-slate-700">{{ title }}</p>
    <p v-if="subtitle" class="mx-auto mt-1 max-w-sm text-sm text-slate-500">{{ subtitle }}</p>
    <slot />
  </div>
</template>
