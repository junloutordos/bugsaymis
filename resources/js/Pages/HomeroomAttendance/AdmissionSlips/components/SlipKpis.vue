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

const tiles = computed(() => [
  { key: 'pending', label: 'Awaiting slip', value: props.pending, icon: ClockIcon, tone: 'amber', hint: 'Needs a decision' },
  { key: 'issued', label: 'Slips issued', value: props.issued, icon: ClipboardDocumentCheckIcon, tone: 'indigo', hint: 'In this quarter' },
  { key: 'closed', label: 'Closed, no slip', value: props.closed, icon: ArchiveBoxArrowDownIcon, tone: 'slate', hint: 'Handled manually' },
  { key: 'issued', label: 'To sign', value: props.toSign, icon: PencilSquareIcon, tone: 'emerald', hint: 'Waiting for you', skipActive: true },
  { key: 'requests', label: 'Student requests', value: props.requests, icon: InboxArrowDownIcon, tone: 'violet', hint: 'To review' },
])

// Literal class strings so Tailwind keeps them.
const TONES = {
  amber: { chip: 'bg-amber-50 text-amber-600 ring-amber-500/20', num: 'text-amber-600', bar: 'from-amber-400 to-amber-200' },
  indigo: { chip: 'bg-indigo-50 text-indigo-600 ring-indigo-500/20', num: 'text-indigo-600', bar: 'from-indigo-500 to-indigo-200' },
  slate: { chip: 'bg-slate-100 text-slate-600 ring-slate-400/20', num: 'text-slate-700', bar: 'from-slate-400 to-slate-200' },
  emerald: { chip: 'bg-emerald-50 text-emerald-600 ring-emerald-500/20', num: 'text-emerald-600', bar: 'from-emerald-500 to-emerald-200' },
  violet: { chip: 'bg-violet-50 text-violet-600 ring-violet-500/20', num: 'text-violet-600', bar: 'from-violet-500 to-violet-200' },
}
</script>

<template>
  <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
    <button
      v-for="t in tiles"
      :key="t.label"
      type="button"
      class="group relative overflow-hidden rounded-xl bg-white p-4 text-left shadow-sm ring-1 ring-slate-200/70 transition-all hover:-translate-y-0.5 hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :class="!t.skipActive && active === t.key ? 'ring-2 ring-indigo-500/70' : ''"
      @click="emit('select', t.key)"
    >
      <span class="absolute inset-x-0 top-0 h-0.5 bg-gradient-to-r" :class="TONES[t.tone].bar" aria-hidden="true"></span>
      <div class="flex items-start justify-between">
        <span class="flex h-9 w-9 items-center justify-center rounded-lg ring-1 ring-inset" :class="TONES[t.tone].chip">
          <component :is="t.icon" class="h-5 w-5" />
        </span>
        <p class="font-heading text-2xl font-bold tabular-nums leading-none" :class="TONES[t.tone].num">{{ t.value }}</p>
      </div>
      <p class="mt-3 text-sm font-medium text-slate-800">{{ t.label }}</p>
      <p class="text-xs text-slate-400">{{ t.hint }}</p>
    </button>
  </div>
</template>
