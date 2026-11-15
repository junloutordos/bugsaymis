<script setup>
import { router } from '@inertiajs/vue3'
import { ArrowRightIcon, LightBulbIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ block: { type: Object, required: true } })
const emit = defineEmits(['ask'])
const go = (url) => router.visit(url)
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200 bg-white" :aria-label="`Guide: ${block.title}`">
    <header class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-slate-100 bg-slate-50/70 px-4 py-3">
      <h3 class="font-heading text-sm font-semibold text-slate-900">{{ block.title }}</h3>
      <span v-if="block.article" class="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">{{ block.article }}</span>
      <span v-if="block.who" class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">{{ block.who }}</span>
    </header>

    <ol class="px-4 py-3">
      <li v-for="(step, i) in block.steps" :key="i" class="relative flex gap-3 pb-3.5 last:pb-0">
        <span v-if="i < block.steps.length - 1" class="absolute left-[11px] top-6 h-[calc(100%-1.25rem)] w-px bg-indigo-100" aria-hidden="true" />
        <span class="relative z-10 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-xs font-semibold text-white">{{ i + 1 }}</span>
        <p class="pt-0.5 text-sm leading-relaxed text-slate-700">{{ step }}</p>
      </li>
    </ol>

    <p v-if="block.tip" class="mx-4 mb-3 flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-900">
      <LightBulbIcon class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" aria-hidden="true" /> {{ block.tip }}
    </p>

    <footer v-if="block.url || block.others?.length" class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-4 py-3">
      <button v-if="block.url" type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2" @click="go(block.url)">
        {{ block.url_label || 'Open the page' }} <ArrowRightIcon class="h-3.5 w-3.5" aria-hidden="true" />
      </button>
      <template v-if="block.others?.length">
        <span class="text-xs text-slate-400">Also:</span>
        <button v-for="o in block.others" :key="o" type="button" class="rounded-full border border-slate-200 px-2.5 py-1 text-xs text-slate-600 hover:border-indigo-200 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="emit('ask', `Show me how to: ${o}`)">{{ o }}</button>
      </template>
    </footer>
  </section>
</template>
