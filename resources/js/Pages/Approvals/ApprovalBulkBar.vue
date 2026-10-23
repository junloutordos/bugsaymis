<script setup>
// Floating action bar shown while rows are selected in the Approvals Inbox (every tab, WAT cards included).
import { CheckBadgeIcon, XMarkIcon } from '@heroicons/vue/24/outline'

defineProps({
  count:    { type: Number, required: true },
  noun:     { type: String, default: 'item' },
  busy:     { type: Boolean, default: false },
  hint:     { type: String, default: 'one PIN signs each' },
})
const emit = defineEmits(['clear', 'approve'])
</script>

<template>
  <Transition enter-active-class="transition duration-200 ease-out" enter-from-class="translate-y-3 opacity-0" enter-to-class="translate-y-0 opacity-100"
    leave-active-class="transition duration-150 ease-in" leave-from-class="translate-y-0 opacity-100" leave-to-class="translate-y-3 opacity-0">
    <div v-if="count" role="region" aria-label="Bulk approval"
      class="fixed inset-x-0 bottom-6 z-40 mx-auto flex w-[min(94vw,38rem)] items-center gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-xl ring-1 ring-slate-900/5">
      <span class="flex h-8 min-w-8 items-center justify-center rounded-full bg-indigo-600 px-2 text-sm font-bold text-white">{{ count }}</span>
      <p class="flex-1 whitespace-nowrap text-sm text-slate-800">
        <span class="font-semibold">{{ noun }}{{ count === 1 ? '' : 's' }} selected</span>
        <span v-if="hint" class="text-slate-400"> · {{ hint }}</span>
      </p>
      <button type="button" class="rounded-lg p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600" aria-label="Clear selection" @click="emit('clear')">
        <XMarkIcon class="h-4 w-4" />
      </button>
      <button type="button" :disabled="busy"
        class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-indigo-700 active:scale-[0.98] disabled:opacity-60"
        @click="emit('approve')">
        <CheckBadgeIcon class="h-4 w-4" /> Approve selected
      </button>
    </div>
  </Transition>
</template>
