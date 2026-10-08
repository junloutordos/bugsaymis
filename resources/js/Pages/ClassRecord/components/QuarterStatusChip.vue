<script setup>
import { computed } from 'vue'
import { LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  state: { type: String, default: 'draft' },
  // dot: just a coloured dot (used inside the quarter tabs); chip: labelled pill
  variant: { type: String, default: 'chip' },
})

const META = {
  draft:           { label: 'Draft',            chip: 'bg-slate-100 text-slate-600',     dot: 'bg-slate-300' },
  awaiting_auh:    { label: 'In review',        chip: 'bg-warning-50 text-warning-700',  dot: 'bg-amber-400' },
  awaiting_acidaa: { label: 'In review',        chip: 'bg-warning-50 text-warning-700',  dot: 'bg-amber-400' },
  awaiting_cid:    { label: 'In review',        chip: 'bg-warning-50 text-warning-700',  dot: 'bg-amber-400' },
  approved:        { label: 'Approved · Locked', chip: 'bg-success-50 text-success-700', dot: 'bg-emerald-500' },
  returned:        { label: 'Returned',         chip: 'bg-danger-50 text-danger-600',    dot: 'bg-red-500' },
  unlock_pending:  { label: 'Unlock requested', chip: 'bg-warning-50 text-warning-700',  dot: 'bg-amber-400' },
  reopened:        { label: 'Reopened',         chip: 'bg-indigo-50 text-indigo-700',    dot: 'bg-indigo-400' },
}

const meta = computed(() => META[props.state] ?? META.draft)
</script>

<template>
  <span v-if="variant === 'dot'" :class="['inline-block h-2 w-2 rounded-full', meta.dot]" :title="meta.label" />
  <span v-else :class="['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium leading-none', meta.chip]">
    <LockClosedIcon v-if="state === 'approved'" class="h-3 w-3" />
    {{ meta.label }}
  </span>
</template>
