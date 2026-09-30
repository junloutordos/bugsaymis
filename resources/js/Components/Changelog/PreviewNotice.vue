<script setup>
// Amber "Preview" callout for a release whose module is in pilot testing. The data comes from the release's
// `changes.preview` block ({ label, title, note, details[] }); nothing renders when a release has none.
defineProps({ preview: { type: Object, default: null } })
</script>

<template>
  <div v-if="preview?.title" class="rounded-xl border border-amber-200 bg-amber-50/70 p-4">
    <div class="flex flex-wrap items-center gap-2">
      <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider text-amber-800 ring-1 ring-inset ring-amber-300">
        {{ preview.label || 'Preview' }}
      </span>
      <p class="text-sm font-semibold text-slate-900">{{ preview.title }}</p>
    </div>
    <p v-if="preview.note" class="mt-1.5 text-sm leading-relaxed text-slate-600">{{ preview.note }}</p>
    <ul v-if="preview.details?.length" class="mt-2.5 space-y-1.5">
      <li v-for="(d, i) in preview.details" :key="i" class="flex items-start gap-2 text-sm text-slate-600">
        <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-400" aria-hidden="true" />
        <span>{{ d }}</span>
      </li>
    </ul>
  </div>
</template>
