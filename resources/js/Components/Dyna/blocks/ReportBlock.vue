<script setup>
import { router } from '@inertiajs/vue3'
import { ArrowTopRightOnSquareIcon, DocumentArrowDownIcon, DocumentTextIcon, PrinterIcon, TableCellsIcon } from '@heroicons/vue/24/outline'

defineProps({ block: { type: Object, required: true } })
const icon = { pdf: DocumentArrowDownIcon, xlsx: TableCellsIcon, csv: TableCellsIcon, print: PrinterIcon, open: ArrowTopRightOnSquareIcon }
const run = (a) => {
  // Downloads and prints open in a new tab (the module's own route, with its own permission checks); pages open in place.
  if (a.kind === 'open') router.visit(a.url)
  else window.open(a.url, '_blank', 'noopener')
}
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white p-4" :aria-label="`Report: ${block.title}`">
    <div class="flex items-start gap-3">
      <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><DocumentTextIcon class="h-5 w-5" aria-hidden="true" /></span>
      <div class="min-w-0">
        <h3 class="font-heading text-sm font-semibold text-slate-900">{{ block.title }}</h3>
        <p v-if="block.description" class="mt-0.5 text-xs leading-relaxed text-slate-500">{{ block.description }}</p>
        <p v-if="block.scope" class="mt-1 text-xs font-medium text-slate-600">{{ block.scope }}</p>
      </div>
    </div>
    <div class="mt-3 flex flex-wrap gap-2">
      <button v-for="a in block.actions" :key="a.url + a.label" type="button" :class="['inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2', a.kind === 'open' ? 'border border-slate-200 text-slate-700 hover:bg-slate-50' : 'bg-indigo-600 text-white hover:bg-indigo-700']" @click="run(a)">
        <component :is="icon[a.kind] || icon.open" class="h-4 w-4" aria-hidden="true" /> {{ a.label }}
      </button>
    </div>
    <p v-if="block.needs" class="mt-2 text-xs text-amber-700">{{ block.needs }}</p>
  </section>
</template>
