<script setup>
import { CheckCircleIcon } from '@heroicons/vue/24/solid'
import { formatRange } from './slipUi'

defineProps({
  quarters: { type: Array, required: true },
  active: { type: Number, required: true },
})
const emit = defineEmits(['select'])
</script>

<template>
  <div class="grid grid-cols-2 gap-3 sm:grid-cols-4" :class="quarters.length > 4 ? 'lg:grid-cols-5' : ''" role="tablist" aria-label="Quarter">
    <button
      v-for="q in quarters"
      :key="q.quarter"
      type="button"
      role="tab"
      :aria-selected="active === q.quarter"
      class="relative rounded-xl p-3.5 text-left transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :class="active === q.quarter
        ? 'bg-gradient-to-br from-indigo-600 to-indigo-500 text-white shadow-lg shadow-indigo-600/25 ring-1 ring-indigo-600'
        : 'bg-white text-slate-700 shadow-sm ring-1 ring-slate-200/70 hover:-translate-y-0.5 hover:shadow-md'"
      @click="emit('select', q.quarter)"
    >
      <div class="flex items-center justify-between gap-2">
        <span class="font-heading text-lg font-bold leading-none">{{ q.label }}</span>
        <span
          v-if="q.is_current"
          class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide"
          :class="active === q.quarter ? 'bg-white/20 text-white' : 'bg-indigo-50 text-indigo-600'"
        >Now</span>
      </div>
      <p class="mt-1 text-xs" :class="active === q.quarter ? 'text-indigo-100' : 'text-slate-400'">
        {{ q.quarter === 0 ? 'Outside any quarter' : q.configured ? formatRange(q.start_date, q.end_date) : 'Not in calendar' }}
      </p>
      <div class="mt-3 flex items-center gap-1.5 text-xs font-medium">
        <template v-if="q.pending > 0">
          <span
            class="inline-flex items-center rounded-full px-2 py-0.5 tabular-nums"
            :class="active === q.quarter ? 'bg-white text-indigo-700' : 'bg-amber-100 text-amber-700'"
          >{{ q.pending }} pending</span>
        </template>
        <template v-else-if="q.has_data">
          <CheckCircleIcon class="h-4 w-4" :class="active === q.quarter ? 'text-emerald-200' : 'text-emerald-500'" />
          <span :class="active === q.quarter ? 'text-indigo-100' : 'text-slate-500'">All clear</span>
        </template>
        <span v-else :class="active === q.quarter ? 'text-indigo-100' : 'text-slate-400'">No activity</span>
      </div>
    </button>
  </div>
</template>
