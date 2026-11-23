<script setup>
import { computed } from 'vue'
import { formatTime } from '../format.js'
import StaleNotice from './StaleNotice.vue'

const props = defineProps({
  overall: { type: String, required: true },
  stale: { type: Boolean, default: false },
  generatedAt: { type: String, default: null },
  blockedCount: { type: Number, default: 0 }, // services the monitor could not check
})

const COPY = {
  operational: ['Atlas is running normally.', 'Every service is operational.'],
  maintenance: ['Scheduled maintenance is in progress.', 'Some services may be unavailable for a short time.'],
  degraded: ['Some services are slower than usual.', 'Atlas is working, but you may notice delays.'],
  partial_outage: ['Some services are not working.', 'We are working on it. The rest of Atlas is available.'],
  major_outage: ['Atlas is currently unavailable.', 'We are working to restore it.'],
  unknown: ["We can't confirm the current status.", "Our monitor can't check Atlas right now. Atlas may still be working normally."],
}

const TONE = {
  unknown: 'bg-slate-400',
  operational: 'bg-ok',
  maintenance: 'bg-maint',
  degraded: 'bg-warn',
  partial_outage: 'bg-warn',
  major_outage: 'bg-bad',
}

// Green and "running normally" are only for when every service was actually checked.
const partlyChecked = computed(() => props.overall === 'operational' && props.blockedCount > 0)
const headline = computed(() => {
  if (props.stale) return "We can't confirm the current status."
  if (partlyChecked.value) return 'No problems found.'
  return (COPY[props.overall] ?? COPY.unknown)[0]
})
const subline = computed(() => {
  if (props.stale) return null
  if (partlyChecked.value) return "Some services can't be checked right now, so they are not counted."
  return (COPY[props.overall] ?? COPY.unknown)[1]
})
const tone = computed(() => (props.stale || partlyChecked.value ? 'bg-slate-400' : (TONE[props.overall] ?? 'bg-slate-400')))
const good = computed(() => !props.stale && !partlyChecked.value && props.overall === 'operational')
</script>

<template>
  <section aria-labelledby="overall" class="flex items-start gap-4 sm:gap-5">
    <span class="mt-1 flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-white sm:h-12 sm:w-12" :class="tone" aria-hidden="true">
      <svg v-if="good" viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>
      <svg v-else viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M12 6.5v7" /><circle cx="12" cy="17.5" r="0.6" fill="currentColor" /></svg>
    </span>
    <div class="min-w-0">
      <h1 id="overall" class="text-2xl font-semibold leading-tight tracking-tight text-ink sm:text-[2rem] dark:text-white">{{ headline }}</h1>
      <p v-if="subline" class="mt-1.5 text-base text-slate-600 dark:text-slate-300">{{ subline }}</p>
      <p v-if="!stale && generatedAt" class="mt-3 text-sm text-slate-500 dark:text-slate-400">
        Checked every minute by an independent monitor. Last update {{ formatTime(generatedAt) }}.
      </p>
      <div v-if="stale" class="mt-4"><StaleNotice :generated-at="generatedAt" /></div>
    </div>
  </section>
</template>
