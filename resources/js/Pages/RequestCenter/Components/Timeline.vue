<script setup>
import { stamp } from './format'

defineProps({ steps: { type: Array, default: () => [] } })
</script>

<template>
  <ol>
    <li v-for="(s, i) in steps" :key="s.label" class="relative pb-4 pl-7 last:pb-0">
      <span v-if="i < steps.length - 1" :class="['absolute bottom-0 left-[7px] top-4 w-0.5', s.state === 'done' ? 'bg-indigo-600' : 'bg-slate-200']" aria-hidden="true"></span>
      <span :class="['absolute left-0 top-0.5 h-4 w-4 rounded-full border-2', s.state === 'done' ? 'border-indigo-600 bg-indigo-600' : s.state === 'now' ? 'border-[5px] border-indigo-600 bg-white' : 'border-slate-300 bg-white']" aria-hidden="true"></span>
      <p :class="['text-sm font-semibold', s.state === 'now' ? 'text-indigo-600' : s.state === 'next' ? 'text-slate-400' : 'text-slate-800']">{{ s.label }}</p>
      <p v-if="s.at" class="text-xs text-slate-500">{{ stamp(s.at) }}</p>
    </li>
  </ol>
</template>
