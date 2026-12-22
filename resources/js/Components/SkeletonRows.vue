<script setup>
/** Placeholder for a panel or list that is waiting on its own data. */
defineProps({
  rows: { type: Number, default: 4 },
  variant: { type: String, default: 'rows' }, // 'rows' | 'cards' | 'media'
  height: { type: String, default: 'h-14' }, // block height for rows and cards
  cols: { type: String, default: 'sm:grid-cols-2 lg:grid-cols-3' }, // cards only
  label: { type: String, default: 'Loading' },
})
</script>

<template>
  <div role="status" aria-busy="true" :aria-label="label" class="skeleton-group print:hidden">
    <div v-if="variant === 'cards'" class="grid gap-3" :class="cols">
      <div v-for="n in rows" :key="n" class="skeleton rounded-xl" :class="height" />
    </div>
    <div v-else-if="variant === 'media'" class="space-y-4">
      <div v-for="n in rows" :key="n" class="flex items-center gap-4">
        <div class="skeleton h-10 w-10 rounded-full" />
        <div class="flex-1 space-y-2">
          <div class="skeleton h-3 w-2/5 rounded-full" />
          <div class="skeleton h-2.5 w-3/5 rounded-full" />
        </div>
      </div>
    </div>
    <div v-else class="space-y-3">
      <div v-for="n in rows" :key="n" class="skeleton rounded-lg" :class="height" />
    </div>
  </div>
</template>
