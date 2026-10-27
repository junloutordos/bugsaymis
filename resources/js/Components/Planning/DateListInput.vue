<script setup>
import { computed, ref } from 'vue'
import { XMarkIcon, PlusIcon } from '@heroicons/vue/24/outline'
import { dateRuns, fmtRunLabel } from '@/Composables/planningFormat.js'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  label: { type: String, default: 'Date/s' },
  error: { type: String, default: null },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const from = ref('')
const to = ref('')
const runs = computed(() => dateRuns(props.modelValue))

function add() {
  if (!from.value) return
  const end = to.value && to.value >= from.value ? to.value : from.value
  const out = new Set(props.modelValue)
  for (let d = new Date(from.value + 'T00:00:00'); d <= new Date(end + 'T00:00:00'); d.setDate(d.getDate() + 1)) {
    out.add(d.toLocaleDateString('en-CA'))
  }
  emit('update:modelValue', [...out].sort())
  from.value = ''
  to.value = ''
}

const removeRun = (run) => emit('update:modelValue', props.modelValue.filter((d) => !run.includes(d)))

const input = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/25'
</script>

<template>
  <div>
    <label class="block text-xs font-medium text-slate-600 mb-1.5">{{ label }} <span class="text-red-500">*</span></label>
    <div class="flex flex-wrap items-end gap-2">
      <div class="min-w-[9.5rem] flex-1">
        <input v-model="from" type="date" :disabled="disabled" :class="input" aria-label="From date" @keydown.enter.prevent="add" />
      </div>
      <span class="pb-2 text-xs text-slate-400">to</span>
      <div class="min-w-[9.5rem] flex-1">
        <input v-model="to" type="date" :disabled="disabled" :min="from || undefined" :class="input" aria-label="To date (optional)" @keydown.enter.prevent="add" />
      </div>
      <button type="button" :disabled="!from || disabled" @click="add"
        class="inline-flex items-center gap-1 rounded-lg bg-slate-900/90 px-3 py-2 text-sm font-medium text-white transition hover:bg-slate-900 disabled:cursor-not-allowed disabled:opacity-40">
        <PlusIcon class="h-4 w-4" /> Add
      </button>
    </div>
    <ul v-if="runs.length" class="mt-2.5 flex flex-wrap gap-1.5">
      <li v-for="run in runs" :key="run[0]"
        class="inline-flex items-center gap-1 rounded-full bg-indigo-50 py-1 pl-3 pr-1.5 text-xs font-medium text-indigo-700 ring-1 ring-indigo-100">
        {{ fmtRunLabel(run) }}
        <button type="button" class="rounded-full p-0.5 text-indigo-400 hover:bg-indigo-100 hover:text-indigo-700" :disabled="disabled" :aria-label="`Remove ${fmtRunLabel(run)}`" @click="removeRun(run)">
          <XMarkIcon class="h-3.5 w-3.5" />
        </button>
      </li>
    </ul>
    <p v-else class="mt-2 text-xs text-slate-400">Pick a date, or a from–to range, then press Add. Add more than once for separate dates.</p>
    <p v-if="error" class="mt-1 text-xs text-red-500">{{ error }}</p>
  </div>
</template>
