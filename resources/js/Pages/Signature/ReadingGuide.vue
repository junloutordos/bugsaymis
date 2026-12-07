<script setup>
import { ref } from 'vue'
import { METHODS } from './format.js'
import { XMarkIcon } from '@heroicons/vue/24/outline'

defineProps({ isOwn: { type: Boolean, default: true } })
defineEmits(['hide', 'learn'])

// On a phone the details start folded so the table is not pushed off the screen.
const open = ref(typeof window === 'undefined' || window.matchMedia('(min-width: 1024px)').matches)

const columns = [
  { name: 'Date & time', text: 'When it happened, in Manila time.' },
  { name: 'Document', text: 'What was signed. “Authorised an action” means a PIN was entered with no document.' },
  { name: 'Device / IP', text: 'Where the approval came from.' },
  { name: 'Details', text: 'The document fingerprint and its verification link.' },
]
</script>

<template>
  <section aria-labelledby="sig-guide-title" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
    <header class="flex items-start justify-between gap-4 px-5 pt-4 sm:px-6">
      <div class="min-w-0">
        <h2 id="sig-guide-title" class="font-heading text-base font-semibold text-indigo-900">How to read this page</h2>
        <p class="mt-0.5 text-sm text-slate-600">
          <template v-if="isOwn">Each row is one time your signature was used. Nothing is signed in your name without leaving a row here.</template>
          <template v-else>Each row is one time this person’s signature was used.</template>
        </p>
      </div>
      <button type="button" class="-mr-1 shrink-0 rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" aria-label="Hide this guide" @click="$emit('hide')">
        <XMarkIcon class="h-5 w-5" />
      </button>
    </header>

    <button type="button" class="mx-5 mb-4 mt-2 text-sm font-medium text-indigo-600 hover:text-indigo-700 focus:outline-none focus-visible:underline sm:mx-6 lg:hidden" :aria-expanded="open" @click="open = !open">
      {{ open ? 'Show less' : 'Read the details' }}
    </button>

    <div :class="[open ? 'grid' : 'hidden lg:grid', 'gap-x-8 gap-y-5 px-5 pb-5 pt-3 sm:px-6 lg:grid-cols-[1fr_1.15fr_0.85fr]']">
      <div>
        <h3 class="text-sm font-semibold text-slate-800">The columns</h3>
        <dl class="mt-2 space-y-2">
          <div v-for="c in columns" :key="c.name">
            <dt class="text-[13px] font-medium text-slate-900">{{ c.name }}</dt>
            <dd class="text-[13px] leading-snug text-slate-600">{{ c.text }}</dd>
          </div>
        </dl>
      </div>

      <div class="lg:border-l lg:border-slate-100 lg:pl-8">
        <h3 class="text-sm font-semibold text-slate-800">The methods</h3>
        <ul class="mt-2 space-y-2">
          <li v-for="(m, key) in METHODS" :key="key" class="flex items-start gap-2.5">
            <span :class="['mt-1.5 h-2 w-2 shrink-0 rounded-full', { indigo: 'bg-indigo-600', green: 'bg-emerald-500', amber: 'bg-amber-500', slate: 'bg-slate-400' }[m.color]]" aria-hidden="true" />
            <p class="text-[13px] leading-snug text-slate-600"><span class="font-medium text-slate-900">{{ m.label }}.</span> {{ m.hint }}</p>
          </li>
        </ul>
      </div>

      <div class="lg:border-l lg:border-slate-100 lg:pl-8">
        <h3 class="text-sm font-semibold text-slate-800">A use you do not recognise</h3>
        <p class="mt-2 text-[13px] leading-snug text-slate-600">
          <template v-if="isOwn">Select <strong class="font-semibold text-slate-900">This wasn’t me</strong> to lock your signing right away, then change your signature PIN and tell the MIS Office.</template>
          <template v-else>Ask the person to check it. If they do not recognise it, they can lock their signing from their own page.</template>
        </p>
        <button type="button" class="mt-3 text-sm font-medium text-indigo-600 hover:text-indigo-700 focus:outline-none focus-visible:underline" @click="$emit('learn')">
          How digital signing works
        </button>
      </div>
    </div>
  </section>
</template>
