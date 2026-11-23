<script setup>
import { formatTime } from '../format.js'

defineProps({ generatedAt: { type: String, default: null } })
</script>

<template>
  <div role="status" class="rounded-lg border border-warn/40 bg-warn/10 px-4 py-3 text-sm text-ink dark:text-slate-100">
    <p class="font-semibold">This information may be out of date.</p>
    <p class="mt-0.5">
      <template v-if="generatedAt">The monitor last reported at {{ formatTime(generatedAt) }}.</template>
      <template v-else>The monitor has not reported yet.</template>
      Atlas may still be working normally; we just can't confirm it right now.
    </p>
  </div>
</template>
