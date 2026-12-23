<template>
  <template v-for="(block, i) in blocks" :key="i">
    <!-- Mirrors AppPageHeader, with the real title -->
    <div v-if="block.type === 'head'" class="mb-6" :class="block.hero ? 'app-card relative px-5 py-5 sm:px-6 sm:py-6' : ''">
      <div class="flex flex-col gap-x-4 gap-y-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="mr-auto min-w-0">
          <h1 class="font-heading text-xl font-semibold leading-tight tracking-tight text-slate-900 sm:text-2xl">{{ block.title }}</h1>
          <div v-if="block.sub" class="mt-1 flex h-5 items-center"><div class="skeleton h-3 w-64 max-w-full rounded-full" /></div>
        </div>
        <div v-if="block.actions" class="flex flex-wrap items-center gap-2">
          <div v-for="n in block.actions" :key="n" class="skeleton h-9 w-32 rounded-lg" />
        </div>
      </div>
    </div>

    <div v-else-if="block.type === 'tiles'" :class="block.grid.includes('mb-6') ? 'mb-6' : ''">
      <div v-if="block.label" class="mb-3 flex h-4 items-center"><div class="skeleton h-3 w-24 rounded-full" /></div>
      <div :class="block.grid.replace('mb-6 ', '')">
        <div v-for="n in block.count" :key="n" class="app-card flex min-w-0 flex-col justify-center gap-2.5 px-4" :style="{ height: `${block.height}px` }">
          <div class="skeleton h-3 w-2/3 rounded-full" />
          <div class="skeleton h-6 w-1/3 rounded-md" />
        </div>
      </div>
    </div>

    <div v-else-if="block.type === 'row'" :class="block.grid">
      <div v-for="(item, c) in block.cards" :key="c" class="app-card min-w-0" :class="item.span">
        <div v-if="item.head" class="flex flex-col justify-center gap-2 border-b border-slate-100 px-5" :style="{ height: `${item.head}px` }">
          <div class="skeleton h-3.5 w-40 max-w-full rounded-full" />
          <div v-if="item.head > 53" class="skeleton h-2.5 w-56 max-w-full rounded-full" />
        </div>
        <div class="p-5" :style="{ height: `${item.body}px` }">
          <div v-if="!item.head" class="skeleton mb-4 h-3.5 w-40 max-w-full rounded-full" />
          <div class="skeleton w-full rounded-lg" :class="item.head ? 'h-full' : 'h-[calc(100%-1.875rem)]'" />
        </div>
      </div>
    </div>

    <div v-else-if="block.type === 'strip'" class="app-card flex items-center gap-4 px-5" :class="block.class" :style="{ height: `${block.height}px` }">
      <div class="skeleton h-3.5 max-h-full w-48 max-w-[60%] rounded-full" />
      <div class="skeleton ml-auto h-3.5 max-h-full w-24 rounded-full" />
    </div>

    <div v-else-if="block.type === 'toolbar'" class="flex gap-3" :class="block.class">
      <div class="skeleton h-9 w-32 rounded-lg" />
      <div class="skeleton h-9 w-32 rounded-lg" />
    </div>

    <div v-else-if="block.type === 'table'" class="app-card overflow-hidden">
      <div class="border-b border-slate-100 bg-slate-50/80 px-4 py-3.5"><div class="skeleton h-3 w-1/3 rounded-full" /></div>
      <div v-for="n in block.rows" :key="n" class="flex items-center gap-4 border-b border-slate-100 px-4 py-3.5 last:border-0">
        <div class="skeleton h-3.5 w-2/5 rounded-full" />
        <div class="skeleton ml-auto h-3.5 w-16 rounded-full" />
      </div>
    </div>

    <div v-else-if="block.type === 'heading'" class="flex h-[34px] items-center"><div class="skeleton h-4 w-40 rounded-md" /></div>

    <div v-else-if="block.type === 'section'" class="space-y-4" :class="block.divided ? 'border-t border-slate-100 pt-6' : ''">
      <BlockSkeleton :blocks="block.blocks" />
    </div>

    <!-- The Student Portal's plain greeting -->
    <div v-else-if="block.type === 'greeting'">
      <div class="flex h-5 items-center"><div class="skeleton h-3 w-24 rounded-full" /></div>
      <div class="flex h-8 items-center"><div class="skeleton h-6 w-40 rounded-md" /></div>
      <div class="mt-1 flex h-5 items-center"><div class="skeleton h-3 w-64 max-w-full rounded-full" /></div>
    </div>
  </template>
</template>

<script setup>
defineOptions({ name: 'BlockSkeleton' })
defineProps({ blocks: { type: Array, required: true } })
</script>
