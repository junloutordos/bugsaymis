<script setup>
import { CheckIcon } from '@heroicons/vue/24/solid'

// { steps: [labels], current: index, complete: bool } from the server.
defineProps({ tracker: { type: Object, required: true } })
</script>

<template>
  <ol class="flex" aria-label="Assessment progress">
    <li v-for="(label, i) in tracker.steps" :key="label" class="relative flex-1 pt-9 text-center text-xs" :class="i === tracker.current ? 'font-semibold text-slate-900' : 'text-slate-500'" :aria-current="i === tracker.current && !tracker.complete ? 'step' : null">
      <span
        class="absolute left-1/2 top-0 z-10 flex h-7 w-7 -translate-x-1/2 items-center justify-center rounded-full border-2 text-xs font-semibold"
        :class="i < tracker.current || (tracker.complete && i === tracker.current)
          ? 'border-indigo-600 bg-indigo-600 text-white'
          : i === tracker.current ? 'border-indigo-600 bg-white text-indigo-700 ring-4 ring-indigo-50' : 'border-slate-200 bg-white text-slate-400'"
      >
        <CheckIcon v-if="i < tracker.current || (tracker.complete && i === tracker.current)" class="h-4 w-4" aria-hidden="true" />
        <template v-else>{{ i + 1 }}</template>
      </span>
      <span v-if="i < tracker.steps.length - 1" class="absolute left-[calc(50%+18px)] right-[calc(-50%+18px)] top-3 h-0.5" :class="i < tracker.current ? 'bg-indigo-600' : 'bg-slate-200'" aria-hidden="true"></span>
      {{ label }}
    </li>
  </ol>
</template>
