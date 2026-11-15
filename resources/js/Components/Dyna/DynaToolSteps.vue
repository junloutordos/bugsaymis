<script setup>
import { computed, ref } from 'vue'
import { CheckIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ steps: { type: Array, default: () => [] } })
const open = ref(false)

// Plain-language labels for the tool names the model uses.
const LABELS = {
  search_help: 'Looking through the help articles',
  explain_module: 'Reading about the module',
  navigate_to_page: 'Finding the page',
  create_reminder: 'Preparing your reminder',
  prepare_leave_application: 'Checking your leave credits',
  get_headcount: 'Counting employees',
  get_leave_trends: 'Checking leave trends',
  get_attention_items: 'Checking what needs attention',
}
const label = (name) => LABELS[name] || `Checking ${name.replace(/^get_/, '').replace(/_/g, ' ')}`
const running = computed(() => props.steps.find((s) => !s.done))
const summary = computed(() => running.value ? `${label(running.value.name)}…` : `Used ${props.steps.length} ${props.steps.length === 1 ? 'source' : 'sources'}`)
</script>

<template>
  <div v-if="steps.length" class="mb-2">
    <button type="button" class="inline-flex items-center gap-1.5 rounded-md px-1.5 py-1 text-xs text-slate-500 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-expanded="open" @click="open = !open">
      <span v-if="running" class="h-3 w-3 animate-spin rounded-full border-2 border-indigo-200 border-t-indigo-600 motion-reduce:animate-none" aria-hidden="true" />
      <CheckIcon v-else class="h-3.5 w-3.5 text-emerald-600" aria-hidden="true" />
      <span>{{ summary }}</span>
      <ChevronDownIcon class="h-3 w-3 transition-transform" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
    </button>
    <ul v-if="open" class="mt-1 space-y-1 border-l border-slate-200 pl-3 text-xs text-slate-500">
      <li v-for="(s, i) in steps" :key="i" class="flex items-center gap-1.5">
        <CheckIcon v-if="s.done" class="h-3 w-3 text-emerald-600" aria-hidden="true" />
        <span v-else class="h-2.5 w-2.5 animate-spin rounded-full border border-indigo-300 border-t-indigo-600 motion-reduce:animate-none" aria-hidden="true" />
        {{ label(s.name) }}
      </li>
    </ul>
  </div>
</template>
