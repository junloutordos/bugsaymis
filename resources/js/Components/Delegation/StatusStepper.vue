<script setup>
/* Filed → Accepted → Approved → In force → Ended. Compact on phones: a progress bar with the current step named. */
import { computed } from 'vue'
import { CheckIcon } from '@heroicons/vue/24/solid'
import { STEPS, progress } from '@/Utils/delegation'

const props = defineProps({ request: { type: Object, required: true } })
const p = computed(() => progress(props.request))
const label = computed(() => p.value.stopped || (p.value.current !== null ? STEPS[p.value.current] : 'Ended'))
</script>

<template>
  <div>
    <!-- phone -->
    <div class="sm:hidden">
      <div class="h-1.5 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="p.done" aria-valuemin="0" aria-valuemax="5">
        <div class="h-full rounded-full bg-indigo-600 transition-all" :class="p.stopped ? 'bg-slate-400' : ''" :style="{ width: (p.done / 5 * 100) + '%' }" />
      </div>
      <p class="mt-1.5 text-xs text-slate-500">{{ p.stopped ? p.stopped : p.current !== null ? `Step ${p.done + (p.current >= p.done ? 1 : 0)} of 5 · ${label}` : 'Completed' }}</p>
    </div>

    <!-- tablet and up -->
    <ol class="hidden items-center sm:flex" aria-label="Progress">
      <li v-for="(step, i) in STEPS" :key="step" class="flex items-center" :class="i < STEPS.length - 1 ? 'flex-1' : ''">
        <span class="flex items-center gap-2">
          <span
            class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold"
            :class="i < p.done ? (p.stopped ? 'bg-slate-400 text-white' : 'bg-indigo-600 text-white') : i === p.current && !p.stopped ? 'bg-white text-indigo-600 ring-2 ring-indigo-600' : 'bg-slate-100 text-slate-400'"
          >
            <CheckIcon v-if="i < p.done" class="h-3.5 w-3.5" />
            <template v-else>{{ i + 1 }}</template>
          </span>
          <span class="text-xs font-medium" :class="i < p.done || (i === p.current && !p.stopped) ? 'text-slate-800' : 'text-slate-400'">{{ step }}</span>
        </span>
        <span v-if="i < STEPS.length - 1" class="mx-3 h-px flex-1" :class="i < p.done - 1 ? (p.stopped ? 'bg-slate-300' : 'bg-indigo-600') : 'bg-slate-200'" />
      </li>
    </ol>
    <p v-if="p.stopped" class="mt-2 hidden text-xs font-medium text-slate-500 sm:block">Stopped: {{ p.stopped }}</p>
  </div>
</template>
