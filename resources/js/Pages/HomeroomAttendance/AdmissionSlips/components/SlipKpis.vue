<script setup>
import { computed } from 'vue'
import {
  ClockIcon,
  ClipboardDocumentCheckIcon,
  ArchiveBoxArrowDownIcon,
  PencilSquareIcon,
  InboxArrowDownIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  pending: { type: Number, default: 0 },
  issued: { type: Number, default: 0 },
  closed: { type: Number, default: 0 },
  toSign: { type: Number, default: 0 },
  requests: { type: Number, default: 0 },
  active: { type: String, default: 'pending' },
})
const emit = defineEmits(['select'])

const stats = computed(() => [
  { key: 'pending', label: 'Awaiting slip', value: props.pending, icon: ClockIcon, tone: 'amber' },
  { key: 'issued', label: 'Slips issued', value: props.issued, icon: ClipboardDocumentCheckIcon, tone: 'indigo' },
  { key: 'closed', label: 'Closed, no slip', value: props.closed, icon: ArchiveBoxArrowDownIcon, tone: 'slate' },
  { key: 'issued', label: 'To sign', value: props.toSign, icon: PencilSquareIcon, tone: 'emerald', skipActive: true },
  { key: 'requests', label: 'Student requests', value: props.requests, icon: InboxArrowDownIcon, tone: 'violet' },
])

// Literal class strings so Tailwind keeps them.
const TONES = {
  amber: { icon: 'text-amber-500', num: 'text-amber-600' },
  indigo: { icon: 'text-indigo-500', num: 'text-indigo-600' },
  slate: { icon: 'text-slate-400', num: 'text-slate-700' },
  emerald: { icon: 'text-emerald-500', num: 'text-emerald-600' },
  violet: { icon: 'text-violet-500', num: 'text-violet-600' },
}
</script>

<template>
  <!-- One slim strip: the 1px gaps over a tinted background draw the dividers at every breakpoint. -->
  <div class="grid grid-cols-2 gap-px bg-slate-200/60 sm:grid-cols-5">
    <button
      v-for="(t, i) in stats"
      :key="t.label"
      type="button"
      class="group flex items-center gap-3 bg-white px-4 py-3 text-left transition-colors hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500"
      :class="[
        i === stats.length - 1 ? 'col-span-2 sm:col-span-1' : '',
        !t.skipActive && active === t.key ? 'bg-indigo-50/40' : '',
      ]"
      @click="emit('select', t.key)"
    >
      <component :is="t.icon" class="h-5 w-5 shrink-0" :class="TONES[t.tone].icon" />
      <span class="min-w-0">
        <span class="block font-heading text-lg font-bold leading-none tabular-nums" :class="TONES[t.tone].num">{{ t.value }}</span>
        <span class="mt-1 block truncate text-xs text-slate-500">{{ t.label }}</span>
      </span>
    </button>
  </div>
</template>
