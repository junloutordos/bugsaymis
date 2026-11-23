<script setup>
import { formatDateTime } from '../format.js'

defineProps({
  maintenances: { type: Array, required: true },
  componentNames: { type: Object, default: () => ({}) },
})
</script>

<template>
  <section aria-labelledby="maintenance-heading">
    <h2 id="maintenance-heading" class="text-lg font-semibold text-ink dark:text-white">Scheduled maintenance</h2>
    <ul class="mt-3 space-y-3">
      <li v-for="m in maintenances" :key="m.id" class="rounded-xl border border-maint/30 bg-maint/10 p-5 dark:bg-maint/15">
        <p class="font-semibold text-ink dark:text-white">{{ m.title }}</p>
        <p class="mt-1 text-sm text-slate-700 dark:text-slate-200">
          <span class="font-medium">{{ m.status === 'in_progress' ? 'In progress until' : 'Starts' }}</span>
          {{ m.status === 'in_progress' ? formatDateTime(m.endsAt) : `${formatDateTime(m.startsAt)}, until ${formatDateTime(m.endsAt)}` }}
        </p>
        <p v-if="m.body" class="mt-2 whitespace-pre-line text-[0.95rem] leading-relaxed text-slate-700 dark:text-slate-200">{{ m.body }}</p>
        <p v-if="m.componentIds.length" class="mt-2 text-sm text-slate-600 dark:text-slate-300">Affects {{ m.componentIds.map(id => componentNames[id] ?? id).join(', ') }}.</p>
      </li>
    </ul>
  </section>
</template>
