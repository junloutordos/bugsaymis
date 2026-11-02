<script setup>
import { computed } from 'vue'
import { CheckIcon } from '@heroicons/vue/24/solid'

// A reporter-friendly progress stepper built from the report's events + current status.
const props = defineProps({
  events: { type: Array, default: () => [] },
  status: { type: String, default: 'open' },
  kind: { type: String, default: 'bug' },
  evidence: { type: String, default: null },
})

const steps = computed(() => {
  const bug = props.kind !== 'help_request'
  const list = [{ id: 'received', label: 'Received' }]
  if (bug && props.evidence === 'server_confirmed') list.push({ id: 'verified', label: 'Verified' })
  list.push({ id: 'in_progress', label: bug ? 'Being fixed' : 'In progress' })
  list.push({ id: 'resolved', label: bug ? 'Fixed' : 'Answered' })
  return list
})

const stamp = (id) => props.events.find((e) => e.type === id || (id === 'resolved' && e.type === 'guidance_sent'))
const reached = (id) => {
  if (stamp(id)) return true
  if (id === 'in_progress') return props.status === 'in_progress' || props.status === 'resolved'
  if (id === 'resolved') return props.status === 'resolved'
  return id === 'received'
}
const currentIndex = computed(() => {
  const i = steps.value.findIndex((s) => !reached(s.id))
  return i === -1 ? steps.value.length : i
})
const when = (id) => {
  const at = stamp(id)?.created_at
  return at ? new Date(at).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''
}
</script>

<template>
  <ol class="space-y-0" aria-label="Report progress">
    <li v-for="(s, i) in steps" :key="s.id" class="relative flex gap-3 pb-4 last:pb-0">
      <span v-if="i < steps.length - 1" class="absolute left-[11px] top-6 h-full w-px" :class="i < currentIndex ? 'bg-emerald-300' : 'bg-slate-200'" aria-hidden="true"></span>
      <span
        class="relative z-10 flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2"
        :class="i < currentIndex ? 'border-emerald-600 bg-emerald-600' : i === currentIndex ? 'border-indigo-600 bg-white' : 'border-slate-300 bg-white'"
      >
        <CheckIcon v-if="i < currentIndex" class="h-3.5 w-3.5 text-white" />
        <span v-else-if="i === currentIndex" class="h-2 w-2 rounded-full bg-indigo-600"></span>
      </span>
      <div class="min-w-0 pt-0.5">
        <p class="text-sm font-medium" :class="i <= currentIndex ? 'text-slate-800' : 'text-slate-400'">{{ s.label }}</p>
        <p v-if="when(s.id)" class="text-xs text-slate-500">{{ when(s.id) }}</p>
      </div>
    </li>
  </ol>
</template>
