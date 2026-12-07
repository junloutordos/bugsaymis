<script setup>
// One group (Features / Fixes / Improvements) of a release's bullet list.
defineProps({
  group: { type: Object, required: true }, // { label, icon, dot, items: string[] }
})
</script>

<template>
  <div>
    <p class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
      <component :is="group.icon" class="h-3.5 w-3.5" /> {{ group.label }}
    </p>
    <ul class="mt-2 space-y-1.5">
      <li v-for="(item, i) in group.items" :key="i" class="flex min-w-0 items-start gap-2 text-sm leading-relaxed text-slate-600">
        <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full" :class="group.dot" />
        <span class="min-w-0 break-words">{{ item }}</span>
      </li>
    </ul>
  </div>
</template>
