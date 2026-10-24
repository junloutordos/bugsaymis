<script setup>
// "How it flows": the approval route as a vertical pipeline.
defineProps({ steps: { type: Array, required: true } })
</script>

<template>
  <ol class="m-0 list-none p-0">
    <li v-for="(label, i) in steps" :key="i" class="flex gap-3">
      <div class="flex flex-col items-center">
        <span
          class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold ring-4 ring-white"
          :class="i === steps.length - 1 ? 'bg-emerald-600 text-white' : 'bg-indigo-600 text-white'"
        >{{ i + 1 }}</span>
        <span v-if="i < steps.length - 1" class="my-1 w-0.5 flex-1 rounded bg-gradient-to-b from-indigo-300 to-indigo-100" aria-hidden="true"></span>
      </div>
      <div class="min-w-0 flex-1 pb-5 pt-1">
        <p class="text-sm font-medium leading-snug text-slate-800">{{ label }}</p>
        <p v-if="i === 0" class="mt-0.5 text-xs text-slate-400">Start</p>
        <p v-else-if="i === steps.length - 1" class="mt-0.5 text-xs text-emerald-600">Final step</p>
      </div>
    </li>
  </ol>
</template>
