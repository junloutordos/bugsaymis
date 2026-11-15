<script setup>
import { router } from '@inertiajs/vue3'
import { ArrowRightIcon } from '@heroicons/vue/24/outline'
import { useDynaChat } from '@/Composables/useDynaChat'

const chat = useDynaChat()
const { briefing } = chat
const emit = defineEmits(['go'])
const go = (url) => { emit('go'); router.visit(url) }
</script>

<template>
  <section v-if="briefing.signals.length" class="w-full rounded-xl border border-slate-200 bg-white p-4 text-left" aria-label="Your briefing from Dyna">
    <h2 class="font-heading text-sm font-semibold text-slate-900">{{ briefing.greeting }}</h2>
    <p class="mt-0.5 text-xs text-slate-500">Here is what needs your attention.</p>
    <ul class="mt-3 divide-y divide-slate-100">
      <li v-for="s in briefing.signals" :key="s.key" class="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
        <p class="text-sm text-slate-700">{{ s.text }}</p>
        <button v-if="s.url" type="button" class="inline-flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-indigo-600 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="go(s.url)">
          {{ s.label || 'Open' }} <ArrowRightIcon class="h-3.5 w-3.5" aria-hidden="true" />
        </button>
      </li>
    </ul>
    <button type="button" class="mt-3 text-xs text-slate-400 hover:text-slate-600 focus:outline-none focus-visible:underline" @click="chat.turnOffBriefing()">Turn off daily briefing</button>
  </section>
  <p v-else-if="!briefing.enabled" class="w-full text-center text-xs text-slate-400">
    Daily briefing is off.
    <button type="button" class="underline hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="chat.turnOnBriefing()">Turn it on</button>
  </p>
</template>
