<script setup>
import { Link } from '@inertiajs/vue3'

/** A small segmented switch between sibling ALP pages (e.g. Members / Unassigned). Items: [{ label, href, active, count? }] */
defineProps({ items: { type: Array, required: true } })
</script>

<template>
  <nav class="inline-flex gap-1 rounded-xl bg-slate-100/80 p-1 ring-1 ring-inset ring-slate-200/60" aria-label="Section">
    <Link
      v-for="item in items"
      :key="item.label"
      :href="item.href"
      :aria-current="item.active ? 'page' : undefined"
      :class="[
        'flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
        item.active ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200/80' : 'text-slate-500 hover:bg-white/60 hover:text-slate-800',
      ]"
    >
      {{ item.label }}
      <span v-if="item.count !== undefined && item.count !== null" :class="['rounded-full px-2 py-0.5 text-xs tabular-nums', item.active ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-200/70 text-slate-600']">{{ item.count }}</span>
    </Link>
  </nav>
</template>
