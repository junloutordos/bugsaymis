<script setup>
import { computed } from 'vue'
import { CheckCircleIcon } from '@heroicons/vue/24/solid'
import { formatRange } from './slipUi'

const props = defineProps({
  quarters: { type: Array, required: true },
  active: { type: Number, required: true },
})
const emit = defineEmits(['select'])

const current = computed(() => props.quarters.find((q) => q.quarter === props.active))

const rangeText = computed(() => {
  const q = current.value
  if (!q) return ''
  if (q.quarter === 0) return 'Dates outside any quarter'
  return q.configured ? formatRange(q.start_date, q.end_date) : 'Not in the calendar'
})
</script>

<template>
  <div>
    <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400">Quarter</label>
    <div class="max-w-full overflow-x-auto pb-0.5">
      <div class="inline-flex min-w-max gap-1 rounded-xl bg-slate-100/80 p-1 ring-1 ring-inset ring-slate-200/60" role="tablist" aria-label="Quarter">
        <button
          v-for="q in quarters"
          :key="q.quarter"
          type="button"
          role="tab"
          :aria-selected="active === q.quarter"
          class="relative flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          :class="active === q.quarter
            ? 'bg-white text-indigo-700 shadow-sm ring-1 ring-slate-200/80'
            : 'text-slate-500 hover:bg-white/60 hover:text-slate-800'"
          @click="emit('select', q.quarter)"
        >
          {{ q.label }}
          <span
            v-if="q.is_current"
            class="h-1.5 w-1.5 rounded-full bg-emerald-500 ring-2 ring-emerald-500/20"
            title="Current quarter"
            aria-label="Current quarter"
          ></span>
          <span
            v-if="q.pending > 0"
            class="rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold leading-none tabular-nums text-amber-700"
          >{{ q.pending }}</span>
          <CheckCircleIcon v-else-if="q.has_data" class="h-4 w-4 text-emerald-500" aria-label="All clear" />
        </button>
      </div>
    </div>
    <p v-if="current" class="mt-2 text-xs text-slate-500">
      <span class="font-medium text-slate-700">{{ current.quarter === 0 ? 'Unassigned' : `Quarter ${current.quarter}` }}</span>
      <span class="mx-1.5 text-slate-300">·</span>{{ rangeText }}
      <template v-if="current.is_current"><span class="mx-1.5 text-slate-300">·</span><span class="font-medium text-emerald-600">Current</span></template>
    </p>
  </div>
</template>
