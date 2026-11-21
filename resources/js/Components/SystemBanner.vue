<script setup>
/*
 * Site-wide announcement bar (System Settings > Announcement banner). Thin, full width, text wraps.
 * Placed in AdminLayout's column below the impersonation / acting-as bars and above the sidebar + content row;
 * it is not sticky, so it scrolls away and never overlaps the sticky top bar.
 */
import { computed } from 'vue'

const props = defineProps({
  text: { type: String, required: true },
  level: { type: String, default: 'info' },
})

const tone = computed(() => ({
  info: 'bg-indigo-50 text-indigo-900 border-indigo-200',
  warning: 'bg-amber-50 text-amber-900 border-amber-200',
  critical: 'bg-rose-50 text-rose-900 border-rose-200',
}[props.level] || 'bg-indigo-50 text-indigo-900 border-indigo-200'))
</script>

<template>
  <div :role="level === 'critical' ? 'alert' : 'status'" :class="['w-full border-b px-4 py-2 text-center text-sm font-medium', tone]">
    <p class="mx-auto max-w-5xl whitespace-pre-line break-words">{{ text }}</p>
  </div>
</template>
