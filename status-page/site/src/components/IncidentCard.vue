<script setup>
import { computed } from 'vue'
import { IMPACT_LABEL, INCIDENT_STATUS_LABEL, formatDateTime } from '../format.js'

const props = defineProps({
  incident: { type: Object, required: true },
  componentNames: { type: Object, default: () => ({}) },
})

const IMPACT_TONE = {
  minor: 'text-[#9A6608] dark:text-warn',
  major: 'text-[#B35A12] dark:text-orange-400',
  critical: 'text-bad',
}

const updates = computed(() => [...props.incident.updates].sort((a, b) => Date.parse(b.at) - Date.parse(a.at)))
const affected = computed(() => props.incident.componentIds.map(id => props.componentNames[id] ?? id))
const resolved = computed(() => Boolean(props.incident.resolvedAt) || props.incident.status === 'resolved')
</script>

<template>
  <article class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6 dark:border-white/10 dark:bg-night-raised">
    <header>
      <h3 class="text-lg font-semibold leading-snug text-ink dark:text-white">{{ incident.title }}</h3>
      <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">
        <span class="font-semibold" :class="resolved ? 'text-ok' : IMPACT_TONE[incident.impact]">{{ resolved ? 'Resolved' : IMPACT_LABEL[incident.impact] }}</span>
        <template v-if="affected.length"> affecting {{ affected.join(', ') }}</template>
      </p>
    </header>

    <ol class="relative mt-5 space-y-5 border-l-2 border-slate-200 pl-5 dark:border-white/10">
      <li v-for="(u, i) in updates" :key="u.at + i" class="relative">
        <span class="absolute -left-[1.72rem] top-1.5 h-2.5 w-2.5 rounded-full ring-4 ring-white dark:ring-night-raised" :class="u.status === 'resolved' ? 'bg-ok' : 'bg-atlas dark:bg-blue-400'" aria-hidden="true" />
        <p class="text-sm">
          <span class="font-semibold text-ink dark:text-white">{{ INCIDENT_STATUS_LABEL[u.status] ?? u.status }}</span>
          <time class="ml-2 text-slate-500 dark:text-slate-400" :datetime="u.at">{{ formatDateTime(u.at) }}</time>
        </p>
        <p class="mt-1 whitespace-pre-line text-[0.95rem] leading-relaxed text-slate-700 dark:text-slate-200">{{ u.body }}</p>
      </li>
    </ol>
  </article>
</template>
