<script setup>
import { ChevronRightIcon } from '@heroicons/vue/24/outline'

defineProps({ block: { type: Object, required: true } })
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white px-4 py-3" :aria-label="block.title || 'Flow'">
    <h3 v-if="block.title" class="mb-2.5 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ block.title }}</h3>
    <ol class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap sm:items-center">
      <li v-for="(stage, i) in block.stages" :key="i" class="flex items-center gap-1.5">
        <span :class="['flex items-center gap-2 rounded-full border px-3 py-1.5 text-xs font-medium', block.current === i ? 'border-indigo-600 bg-indigo-600 text-white' : i < (block.current ?? -1) ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-slate-200 bg-slate-50 text-slate-700']">
          <span :class="['flex h-4 w-4 items-center justify-center rounded-full text-[10px] font-semibold', block.current === i ? 'bg-white/25 text-white' : 'bg-white text-slate-500']">{{ i + 1 }}</span>
          {{ stage }}
        </span>
        <ChevronRightIcon v-if="i < block.stages.length - 1" class="hidden h-4 w-4 shrink-0 text-slate-300 sm:block" aria-hidden="true" />
      </li>
    </ol>
  </section>
</template>
