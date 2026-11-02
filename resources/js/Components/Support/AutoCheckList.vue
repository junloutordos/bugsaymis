<script setup>
import { ArrowPathIcon, CheckCircleIcon, ExclamationTriangleIcon, XCircleIcon } from '@heroicons/vue/24/outline'

// rows: [{ id, label, pending?, state: 'ok' | 'bad' | 'warn' }]; `pending` is the wording while it is still checking. Only the first `revealed` rows are shown as settled,
// the rest still spin, so the check reads as work being done.
defineProps({
  rows: { type: Array, default: () => [] },
  revealed: { type: Number, default: 0 },
})
</script>

<template>
  <ul class="space-y-2" aria-live="polite">
    <li v-for="(row, i) in rows" :key="row.id" class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2.5">
      <Transition
        mode="out-in"
        enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
        enter-from-class="scale-75 opacity-0"
      >
        <ArrowPathIcon v-if="i >= revealed" key="wait" class="h-5 w-5 shrink-0 animate-spin text-slate-400 motion-reduce:animate-none" />
        <CheckCircleIcon v-else-if="row.state === 'ok'" key="ok" class="h-5 w-5 shrink-0 text-emerald-600" />
        <ExclamationTriangleIcon v-else-if="row.state === 'warn'" key="warn" class="h-5 w-5 shrink-0 text-amber-600" />
        <XCircleIcon v-else key="bad" class="h-5 w-5 shrink-0 text-red-600" />
      </Transition>
      <span class="min-w-0 text-sm" :class="i >= revealed ? 'text-slate-400' : 'text-slate-700'">{{ i >= revealed ? (row.pending ?? row.label) : row.label }}</span>
    </li>
  </ul>
</template>
