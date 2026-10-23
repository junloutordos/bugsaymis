<script setup>
// Single-line underline tabs for the Approvals Inbox. A red dot marks a tab that holds overdue items.
import { ref } from 'vue'

const props = defineProps({
  tabs:   { type: Array, required: true },     // [{ type, label, count, items }]
  active: { type: String, default: null },
})
const emit = defineEmits(['select'])

const list = ref(null)
const hasOverdue = tab => (tab.items ?? []).some(i => i.overdue)

// Arrow keys move between tabs (roving tabindex).
function onKey(e, idx) {
  const last = props.tabs.length - 1
  const to = { ArrowRight: idx === last ? 0 : idx + 1, ArrowLeft: idx === 0 ? last : idx - 1, Home: 0, End: last }[e.key]
  if (to === undefined) return
  e.preventDefault()
  emit('select', props.tabs[to].type)
  list.value?.querySelectorAll('[role="tab"]')[to]?.focus()
}
</script>

<template>
  <div class="border-b border-slate-200">
    <div ref="list" role="tablist" aria-label="Request types" class="-mb-px flex gap-6 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
      <button v-for="(tab, idx) in tabs" :key="tab.type" type="button" role="tab"
        :aria-selected="active === tab.type" :tabindex="active === tab.type ? 0 : -1"
        :class="['relative inline-flex shrink-0 items-center gap-2 whitespace-nowrap border-b-2 py-3 text-sm font-medium transition-colors motion-reduce:transition-none focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500/40',
          active === tab.type ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800']"
        @click="emit('select', tab.type)" @keydown="onKey($event, idx)">
        {{ tab.label }}
        <span :class="['inline-flex min-w-5 items-center justify-center rounded-full px-1.5 py-0.5 text-xs font-semibold tabular-nums',
          active === tab.type ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-100 text-slate-600']">{{ tab.count }}</span>
        <span v-if="hasOverdue(tab)" class="h-1.5 w-1.5 rounded-full bg-rose-500" title="Has overdue items" aria-label="Has overdue items" />
      </button>
    </div>
  </div>
</template>
