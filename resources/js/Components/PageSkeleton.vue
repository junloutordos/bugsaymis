<template>
  <div role="status" aria-busy="true" :aria-label="title ? `Loading ${title}` : 'Loading'" class="skeleton-group w-full">

    <!-- Page header -->
    <div class="mb-6 space-y-2">
      <h1 v-if="title" class="font-heading text-xl font-semibold text-slate-900">{{ title }}</h1>
      <div v-else class="skeleton h-7 w-2/5 rounded-lg" />
      <div class="skeleton h-4 w-1/4 rounded-md" />
    </div>

    <!-- Form -->
    <div v-if="type === 'form'" class="app-card space-y-6 p-6">
      <div v-for="n in 5" :key="n" class="space-y-2">
        <div class="skeleton h-3 w-24 rounded" />
        <div class="skeleton h-9 w-full rounded-lg" />
      </div>
      <div class="flex gap-3 pt-2">
        <div class="skeleton h-9 w-28 rounded-lg" />
        <div class="skeleton h-9 w-20 rounded-lg" />
      </div>
    </div>

    <!-- Cards -->
    <div v-else-if="type === 'cards'" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
      <div v-for="n in 6" :key="n" class="app-card space-y-3 p-5">
        <div class="skeleton h-4 w-3/4 rounded-md" />
        <div class="skeleton h-3 w-full rounded" />
        <div class="skeleton h-3 w-5/6 rounded" />
        <div class="skeleton h-3 w-2/3 rounded" />
      </div>
    </div>

    <!-- List (default) -->
    <template v-else>
      <div class="mb-4 flex items-center gap-3">
        <div class="skeleton h-9 w-full max-w-xs rounded-lg" />
        <div class="skeleton ml-auto hidden h-9 w-24 rounded-lg sm:block" />
        <div class="skeleton hidden h-9 w-24 rounded-lg sm:block" />
      </div>
      <div class="app-card overflow-hidden">
        <div class="flex gap-4 border-b border-slate-100 bg-slate-50/80 px-4 py-3">
          <div class="skeleton h-3 w-1/4 rounded" />
          <div class="skeleton h-3 w-1/6 rounded" />
          <div class="skeleton ml-auto h-3 w-16 rounded" />
        </div>
        <div v-for="(w, i) in rows" :key="i" class="flex items-center gap-4 border-b border-slate-100 px-4 py-3 last:border-0">
          <div class="skeleton h-3.5 rounded-full" :style="{ width: w[0] }" />
          <div class="skeleton hidden h-3.5 rounded-full sm:block" :style="{ width: w[1] }" />
          <div class="skeleton ml-auto h-3.5 rounded-full" :style="{ width: w[2] }" />
        </div>
      </div>
    </template>

  </div>
</template>

<script setup>
defineProps({
  type: { type: String, default: 'list' },
  title: { type: String, default: null },
})

// Varied widths so rows read as content, not a ruler
const rows = [
  ['38%', '18%', '10%'], ['46%', '14%', '8%'], ['30%', '22%', '12%'], ['42%', '12%', '10%'],
  ['34%', '20%', '7%'], ['26%', '24%', '11%'], ['40%', '16%', '9%'], ['32%', '19%', '10%'],
]
</script>
