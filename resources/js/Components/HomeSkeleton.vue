<template>
  <!-- Mirrors Pages/Dashboard.vue: the same grids, spacing and card edges. Change them together. -->
  <div class="space-y-6">
    <div class="rounded-2xl bg-white px-5 py-6 ring-1 ring-slate-200/70 sm:px-8 sm:py-7">
      <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
        <div class="flex min-w-0 flex-1 items-center gap-4 sm:gap-5">
          <div class="skeleton h-16 w-16 rounded-full sm:h-24 sm:w-24" />
          <div class="min-w-0 flex-1">
            <div class="flex h-5 items-center"><div class="skeleton h-3 w-40 max-w-full rounded-full" /></div>
            <div class="mt-1 flex h-7 items-center sm:h-9"><div class="skeleton h-6 w-64 max-w-full rounded-md sm:h-7" /></div>
            <div class="mt-1.5 flex h-5 items-center"><div class="skeleton h-3 w-80 max-w-full rounded-full" /></div>
            <!-- On a phone the position line wraps -->
            <div class="flex h-5 items-center sm:hidden"><div class="skeleton h-3 w-1/2 rounded-full" /></div>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <div v-for="n in 3" :key="n" class="skeleton h-9 w-28 rounded-lg" />
        </div>
      </div>
    </div>

    <div v-if="variant === 'faculty'" class="space-y-5">
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <div v-for="n in 5" :key="n" class="app-card flex items-start justify-between gap-3 p-4">
          <div class="min-w-0 flex-1">
            <div class="flex h-5 items-center"><div class="skeleton h-3 w-3/4 rounded-full" /></div>
            <div class="mt-2 flex h-9 items-center"><div class="skeleton h-7 w-1/2 rounded-md" /></div>
            <div class="mt-1 flex h-4 items-center"><div class="skeleton h-2.5 w-2/3 rounded-full" /></div>
          </div>
          <div class="skeleton h-9 w-9 rounded-lg" />
        </div>
      </div>
      <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div v-for="n in 3" :key="n" class="app-card">
          <div class="flex items-center gap-2.5 border-b border-slate-100 px-4 py-3">
            <div class="skeleton h-8 w-8 rounded-lg" />
            <div class="skeleton h-3.5 w-32 rounded-full" />
          </div>
          <div class="p-4"><div class="skeleton h-56 w-full rounded-lg" /></div>
        </div>
      </div>
      <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
        <div v-for="n in 2" :key="n" class="app-card">
          <div class="flex items-center gap-2.5 border-b border-slate-100 px-4 py-3">
            <div class="skeleton h-8 w-8 rounded-lg" />
            <div class="skeleton h-3.5 w-32 rounded-full" />
          </div>
          <div v-for="row in 3" :key="row" class="space-y-2 px-4 py-3">
            <div class="skeleton h-3.5 w-2/3 rounded-full" />
            <div class="skeleton h-3 w-1/3 rounded-full" />
          </div>
        </div>
      </div>
    </div>

    <div v-else class="grid grid-cols-2 gap-px overflow-hidden rounded-xl bg-slate-200/70 ring-1 ring-slate-200/70 lg:grid-cols-5">
      <div v-for="n in 5" :key="n" class="bg-white px-4 py-4 last:col-span-2 sm:px-5 lg:last:col-span-1">
        <div class="flex h-4 items-center"><div class="skeleton h-3 w-24 max-w-full rounded-full" /></div>
        <div class="mt-1.5 flex h-10 items-center"><div class="skeleton h-8 w-10 rounded-md" /></div>
        <div class="mt-1 flex h-4 items-center"><div class="skeleton h-2.5 w-28 max-w-full rounded-full" /></div>
      </div>
    </div>

    <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1.35fr)_minmax(360px,.65fr)]">
      <div class="min-w-0 space-y-5">
        <!-- Needs action, then My requests -->
        <div class="app-card">
          <div class="flex h-[49px] items-center border-b border-slate-100 px-4"><div class="skeleton h-4 w-28 rounded-md" /></div>
          <div class="divide-y divide-slate-100">
            <div v-for="n in 4" :key="n" class="flex gap-3 px-4 py-3.5">
              <div class="skeleton mt-0.5 h-8 w-8 rounded-lg" />
              <div class="flex-1 space-y-2.5 py-0.5">
                <div class="skeleton h-3.5 w-3/5 rounded-full" />
                <div class="skeleton h-3 w-1/4 rounded-full" />
                <div class="skeleton h-3 w-2/5 rounded-full" />
              </div>
            </div>
          </div>
        </div>
        <div class="app-card">
          <div class="flex h-[49px] items-center border-b border-slate-100 px-4"><div class="skeleton h-4 w-28 rounded-md" /></div>
          <div class="border-b border-slate-100 bg-slate-50/80 px-4 py-3.5"><div class="skeleton h-3 w-1/3 rounded-full" /></div>
          <div class="divide-y divide-slate-100">
            <div v-for="n in 4" :key="n" class="flex items-center gap-4 px-4 py-3.5">
              <div class="skeleton h-3.5 w-2/5 rounded-full" />
              <div class="skeleton hidden h-3.5 w-1/6 rounded-full sm:block" />
              <div class="skeleton ml-auto h-3.5 w-16 rounded-full" />
            </div>
          </div>
        </div>
      </div>

      <div class="min-w-0 space-y-5">
        <!-- My calendar: month, then Next up -->
        <div class="app-card p-4">
          <div class="-mx-4 -mt-4 mb-3 flex h-[49px] items-center border-b border-slate-100 px-4"><div class="skeleton h-4 w-28 rounded-md" /></div>
          <div class="mb-2 flex h-6 items-center"><div class="skeleton h-3.5 w-28 rounded-full" /></div>
          <div class="grid grid-cols-7">
            <div v-for="n in 7" :key="`w${n}`" class="flex h-[23px] items-center justify-center"><div class="skeleton h-2 w-3 rounded-full" /></div>
            <div v-for="n in 35" :key="n" class="skeleton mx-auto my-0.5 h-7 w-7 rounded-full" />
          </div>
          <div class="mt-4 space-y-2">
            <div class="flex h-5 items-center"><div class="skeleton h-3.5 w-16 rounded-full" /></div>
            <div v-for="n in 3" :key="n" class="skeleton h-[54px] w-full rounded-lg" />
          </div>
        </div>
        <div class="app-card">
          <div class="flex h-[49px] items-center border-b border-slate-100 px-4"><div class="skeleton h-4 w-28 rounded-md" /></div>
          <div class="divide-y divide-slate-100">
            <div v-for="n in 3" :key="n" class="space-y-2.5 px-4 py-3.5">
              <div class="skeleton h-3.5 w-1/2 rounded-full" />
              <div class="skeleton h-3 w-3/4 rounded-full" />
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
defineProps({ variant: { type: String, default: 'staff' } })
</script>
