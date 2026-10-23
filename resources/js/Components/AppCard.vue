<script setup>
/**
 * AppCard — the standard Atlas surface.
 *
 * Props:
 *   padding  — body padding: none | sm | md (default) | lg
 *   padded   — legacy; `:padded="false"` is the same as padding="none"
 *   title / subtitle — optional header; `header` slot adds right-aligned actions
 *
 * Slots: default, header, footer
 */
import { computed } from 'vue'

const props = defineProps({
  padded:   { type: Boolean, default: true },
  padding:  { type: String,  default: 'md' }, // none | sm | md | lg
  title:    { type: String,  default: null },
  subtitle: { type: String,  default: null },
})

const bodyPadding = computed(() => {
  if (!props.padded) return ''
  return { none: '', sm: 'p-4', md: 'p-5', lg: 'p-6' }[props.padding] ?? 'p-5'
})
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70">
    <div v-if="title || $slots.header" class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
      <div class="min-w-0">
        <h3 v-if="title" class="font-heading text-sm font-semibold text-slate-900">{{ title }}</h3>
        <p v-if="subtitle" class="text-xs text-slate-500 mt-1">{{ subtitle }}</p>
      </div>
      <slot name="header" />
    </div>
    <div :class="bodyPadding">
      <slot />
    </div>
    <div v-if="$slots.footer" class="px-5 py-3.5 border-t border-slate-100 bg-slate-50/60 rounded-b-xl">
      <slot name="footer" />
    </div>
  </div>
</template>
