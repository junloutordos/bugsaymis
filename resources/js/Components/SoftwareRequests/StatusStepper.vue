<script setup>
import { computed } from 'vue'
import { CheckIcon } from '@heroicons/vue/20/solid'
import StatusPill from './StatusPill.vue'
import { STATIONS, stationIndex } from './meta'

const props = defineProps({
  status:  { type: String, required: true },
  compact: { type: Boolean, default: false },
})

const current = computed(() => stationIndex(props.status))
const attention = computed(() => props.status === 'needs_info')
</script>

<template>
  <!-- Declined / deferred leave the normal route: show the outcome, not a half-filled track -->
  <div v-if="current === null" class="flex items-center gap-2">
    <StatusPill :status="status" />
  </div>

  <ol v-else class="flex w-full items-start" :aria-label="`Progress: step ${current + 1} of ${STATIONS.length}`">
    <li
      v-for="(s, i) in STATIONS"
      :key="s.key"
      :class="['relative flex-1', i === STATIONS.length - 1 ? 'flex-none' : '']"
      :aria-current="i === current ? 'step' : null"
    >
      <div class="flex items-center">
        <span
          :class="[
            'relative z-10 flex shrink-0 items-center justify-center rounded-full transition-colors',
            compact ? 'h-2.5 w-2.5' : 'h-6 w-6',
            i < current || (i === current && status === 'released') ? 'bg-indigo-600 text-white'
              : i === current ? (attention ? 'bg-amber-500 ring-4 ring-amber-100' : 'bg-white ring-2 ring-indigo-600 ring-offset-0')
              : 'bg-slate-200',
          ]"
        >
          <CheckIcon v-if="!compact && (i < current || (i === current && status === 'released'))" class="h-4 w-4" />
          <span v-else-if="!compact && i === current" :class="['h-2 w-2 rounded-full', attention ? 'bg-white' : 'bg-indigo-600']"></span>
        </span>
        <span
          v-if="i < STATIONS.length - 1"
          :class="['h-0.5 flex-1', compact ? 'mx-0.5' : 'mx-1', i < current ? 'bg-indigo-600' : 'bg-slate-200']"
        ></span>
      </div>
      <p
        v-if="!compact"
        :class="['mt-2 text-xs', i === current ? 'font-semibold text-indigo-900' : i < current ? 'text-slate-600' : 'text-slate-400']"
      >{{ s.label }}</p>
    </li>
  </ol>
</template>
