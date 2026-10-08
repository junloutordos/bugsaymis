<script setup>
import { CheckCircleIcon, ClockIcon } from '@heroicons/vue/24/solid'

defineProps({
  // [{ key, label, position, name, at, state: done|current|pending|skipped, note, verify_token }]
  steps: { type: Array, default: () => [] },
  // (token) => url for the public signature check; omit to hide the link
  verifyUrl: { type: Function, default: null },
})

function when(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
}
</script>

<template>
  <ol class="grid grid-cols-1 gap-3 sm:grid-cols-4 sm:gap-0">
    <li v-for="(s, i) in steps" :key="s.key" class="relative flex gap-3 sm:block sm:pr-3">
      <!-- connector between steps (desktop) -->
      <span v-if="i < steps.length - 1"
        :class="['absolute left-5 top-4 hidden h-px w-[calc(100%-1.5rem)] sm:block',
          s.state === 'done' ? 'bg-emerald-300' : 'border-t border-dashed border-slate-300 bg-transparent']" />

      <span class="relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-white sm:mb-2">
        <CheckCircleIcon v-if="s.state === 'done'" class="h-7 w-7 text-emerald-500" />
        <ClockIcon v-else-if="s.state === 'current'" class="h-7 w-7 text-indigo-500" />
        <span v-else-if="s.state === 'skipped'" class="h-5 w-5 rounded-full border border-dashed border-slate-300" />
        <span v-else class="h-5 w-5 rounded-full border-2 border-slate-200" />
      </span>

      <div class="min-w-0">
        <p :class="['text-sm font-medium', s.state === 'skipped' ? 'text-slate-400' : 'text-slate-800']">
          {{ s.name || (s.state === 'skipped' ? s.position : 'Awaiting assignment') }}
        </p>
        <p class="text-xs text-slate-500">{{ s.name ? s.position : (s.state === 'skipped' ? 'Not required' : s.label) }}</p>
        <p v-if="s.at" class="mt-0.5 text-xs text-slate-400">{{ when(s.at) }}</p>
        <p v-else-if="s.state === 'current'" class="mt-0.5 text-xs font-medium text-indigo-600">Waiting for this step</p>
        <p v-if="s.note && s.state !== 'skipped'" class="mt-0.5 text-xs text-warning-700">{{ s.note }}</p>
        <a v-if="verifyUrl && s.verify_token && s.state === 'done'" :href="verifyUrl(s.verify_token)" target="_blank" rel="noopener"
          class="mt-0.5 inline-block text-xs text-indigo-600 hover:underline">Verify signature</a>
      </div>
    </li>
  </ol>
</template>
