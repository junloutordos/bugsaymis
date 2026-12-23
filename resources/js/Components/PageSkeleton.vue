<template>
  <div role="status" aria-busy="true" :aria-label="title ? `Loading ${title}` : 'Loading'" class="skeleton-group w-full" :class="type === 'home' || type === 'module' ? '-m-px p-px !w-auto' : ''">

    <!-- The main dashboard has its own shape, with no page header -->
    <HomeSkeleton v-if="type === 'home'" :variant="homeVariant" />

    <!-- Module dashboards with a known layout -->
    <div v-else-if="layout" :class="layout.wrap">
      <BlockSkeleton :blocks="layout.blocks" />
    </div>

    <!-- Page header -->
    <div v-if="type !== 'home' && !layout" class="mb-6 flex items-start gap-4">
      <div class="min-w-0 flex-1 space-y-2">
        <h1 v-if="title" class="font-heading text-xl font-semibold text-slate-900">{{ title }}</h1>
        <div v-else class="skeleton h-7 w-2/5 rounded-lg" />
        <div class="skeleton h-4 w-1/4 rounded-md" />
      </div>
      <div v-if="type === 'list'" class="skeleton h-9 w-28 rounded-lg" />
    </div>

    <template v-if="type === 'home' || layout" />

    <!-- A dashboard with no entry in dashboardLayouts.js -->
    <template v-else-if="type === 'dashboard'">
      <div class="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div v-for="n in 4" :key="n" class="app-card space-y-3 p-4">
          <div class="skeleton h-3 w-1/2 rounded" />
          <div class="skeleton h-7 w-3/4 rounded-md" />
        </div>
      </div>
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="app-card p-5 lg:col-span-2">
          <div class="skeleton mb-5 h-4 w-1/3 rounded-md" />
          <div class="flex h-56 items-end gap-3">
            <div v-for="(h, i) in bars" :key="i" class="skeleton flex-1 rounded-t-md" :style="{ height: h }" />
          </div>
        </div>
        <div class="app-card space-y-4 p-5">
          <div v-for="n in 5" :key="n" class="flex items-center gap-3">
            <div class="skeleton h-9 w-9 rounded-full" />
            <div class="flex-1 space-y-2">
              <div class="skeleton h-3 w-3/4 rounded-full" />
              <div class="skeleton h-2.5 w-1/2 rounded-full" />
            </div>
          </div>
        </div>
      </div>
    </template>

    <!-- Record detail: identity, tabs, label and value pairs -->
    <template v-else-if="type === 'detail'">
      <div class="app-card mb-4 flex items-center gap-4 p-5">
        <div class="skeleton h-16 w-16 rounded-full" />
        <div class="flex-1 space-y-2">
          <div class="skeleton h-4 w-1/2 max-w-xs rounded-md" />
          <div class="skeleton h-3 w-1/3 max-w-[12rem] rounded-full" />
        </div>
      </div>
      <div class="mb-4 flex gap-6 border-b border-slate-200 pb-3">
        <div v-for="n in 3" :key="n" class="skeleton h-3.5 w-20 rounded-full" />
      </div>
      <div class="app-card grid grid-cols-1 gap-x-8 gap-y-5 p-5 sm:grid-cols-2">
        <div v-for="n in 8" :key="n" class="space-y-2">
          <div class="skeleton h-2.5 w-24 rounded-full" />
          <div class="skeleton h-3.5 w-3/4 rounded-full" />
        </div>
      </div>
    </template>

    <!-- Form -->
    <div v-else-if="type === 'form'" class="app-card p-6">
      <div class="grid grid-cols-1 gap-x-6 gap-y-5 sm:grid-cols-2">
        <div v-for="n in 7" :key="n" class="space-y-2" :class="n === 7 ? 'sm:col-span-2' : ''">
          <div class="skeleton h-3 w-24 rounded" />
          <div class="skeleton w-full rounded-lg" :class="n === 7 ? 'h-24' : 'h-9'" />
        </div>
      </div>
      <div class="mt-6 flex justify-end gap-3">
        <div class="skeleton h-9 w-20 rounded-lg" />
        <div class="skeleton h-9 w-28 rounded-lg" />
      </div>
    </div>

    <!-- Cards -->
    <div v-else-if="type === 'cards'" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
      <div v-for="n in 6" :key="n" class="app-card overflow-hidden">
        <div class="skeleton h-24 w-full" />
        <div class="space-y-3 p-5">
          <div class="skeleton h-4 w-3/4 rounded-md" />
          <div class="skeleton h-3 w-full rounded-full" />
          <div class="skeleton h-3 w-2/3 rounded-full" />
        </div>
      </div>
    </div>

    <!-- Calendar: toolbar over a month grid -->
    <div v-else-if="type === 'calendar'" class="app-card overflow-hidden p-4">
      <div class="mb-4 flex items-center gap-3">
        <div class="skeleton h-9 w-20 rounded-lg" />
        <div class="skeleton mx-auto h-5 w-32 rounded-md" />
        <div class="skeleton h-9 w-20 rounded-lg" />
      </div>
      <div class="grid grid-cols-7 gap-px overflow-hidden rounded-lg border border-slate-100 bg-slate-100">
        <div v-for="n in 35" :key="n" class="h-14 bg-white p-1.5 sm:h-24">
          <div class="skeleton h-2.5 w-4 rounded" />
          <div v-if="n % 4 === 1" class="skeleton mt-2 h-3 w-full rounded" />
        </div>
      </div>
    </div>

    <!-- Chat: conversations beside the open thread (phones show the list only) -->
    <div v-else-if="type === 'chat'" class="app-card flex h-[60vh] overflow-hidden">
      <div class="w-full space-y-4 p-4 sm:w-72 sm:border-r sm:border-slate-100">
        <div v-for="n in 6" :key="n" class="flex items-center gap-3">
          <div class="skeleton h-10 w-10 rounded-full" />
          <div class="flex-1 space-y-2">
            <div class="skeleton h-3 w-2/3 rounded-full" />
            <div class="skeleton h-2.5 w-full rounded-full" />
          </div>
        </div>
      </div>
      <div class="hidden flex-1 flex-col justify-end gap-3 p-5 sm:flex">
        <div class="skeleton h-12 w-1/2 rounded-2xl" />
        <div class="skeleton h-9 w-2/5 self-end rounded-2xl" />
        <div class="skeleton h-16 w-3/5 rounded-2xl" />
        <div class="skeleton h-10 w-full rounded-lg" />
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
import { computed } from 'vue'
import BlockSkeleton from '@/Components/BlockSkeleton.vue'
import HomeSkeleton from '@/Components/HomeSkeleton.vue'
import { DASHBOARD_LAYOUTS } from '@/Composables/dashboardLayouts.js'

const props = defineProps({
  type: { type: String, default: 'list' },
  title: { type: String, default: null },
  homeVariant: { type: String, default: 'staff' },
  path: { type: String, default: '' },
})

const layout = computed(() => (props.type === 'module' ? DASHBOARD_LAYOUTS[props.path.replace(/\/+$/, '')] : null))

const bars = ['45%', '70%', '55%', '85%', '60%', '75%', '40%', '65%']

// Varied widths so rows read as content, not a ruler
const rows = [
  ['38%', '18%', '10%'], ['46%', '14%', '8%'], ['30%', '22%', '12%'], ['42%', '12%', '10%'],
  ['34%', '20%', '7%'], ['26%', '24%', '11%'], ['40%', '16%', '9%'], ['32%', '19%', '10%'],
]
</script>
