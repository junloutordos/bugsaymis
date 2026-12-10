<script setup>
/* Search active employees and pick one. v-model is the chosen {id, name, position} or null. */
import { ref, watch } from 'vue'
import axios from 'axios'
import { MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  modelValue: { type: Object, default: null },
  label: { type: String, default: 'Delegate' },
  error: { type: String, default: null },
  // When given, the list is these people (no search request) — used for the approver picker.
  options: { type: Array, default: null },
  placeholder: { type: String, default: 'Search by name' },
})
const emit = defineEmits(['update:modelValue'])

const q = ref('')
const rows = ref([])
const busy = ref(false)
let timer = null

async function load() {
  if (props.options) {
    const needle = q.value.trim().toLowerCase()
    rows.value = props.options.filter((o) => !needle || o.name.toLowerCase().includes(needle)).slice(0, 15)
    return
  }
  busy.value = true
  try { rows.value = (await axios.get(route('delegation.employees'), { params: { q: q.value } })).data.employees } catch { rows.value = [] } finally { busy.value = false }
}
watch(q, () => { clearTimeout(timer); timer = setTimeout(load, 200) })
load()
</script>

<template>
  <div>
    <label class="mb-1.5 block text-xs font-medium text-slate-600">{{ label }}</label>

    <div v-if="modelValue" class="flex items-center justify-between gap-3 rounded-lg border border-indigo-200 bg-indigo-50/50 px-3 py-2.5">
      <div class="min-w-0">
        <p class="truncate text-sm font-medium text-slate-900">{{ modelValue.name }}</p>
        <p v-if="modelValue.position" class="truncate text-xs text-slate-500">{{ modelValue.position }}</p>
      </div>
      <button type="button" class="rounded-md p-1 text-slate-400 hover:bg-white hover:text-slate-600" aria-label="Change" @click="emit('update:modelValue', null)"><XMarkIcon class="h-4 w-4" /></button>
    </div>

    <div v-else>
      <div class="relative">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input v-model="q" type="search" :placeholder="placeholder" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <ul class="mt-2 max-h-52 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200 bg-white">
        <li v-for="u in rows" :key="u.id">
          <button type="button" class="flex w-full flex-col px-3 py-2.5 text-left hover:bg-slate-50" @click="emit('update:modelValue', u)">
            <span class="text-sm font-medium text-slate-900">{{ u.name }}</span>
            <span v-if="u.position" class="text-xs text-slate-500">{{ u.position }}</span>
          </button>
        </li>
        <li v-if="!rows.length" class="px-3 py-4 text-center text-sm text-slate-500">{{ busy ? 'Searching…' : 'No one found.' }}</li>
      </ul>
    </div>
    <p v-if="error" class="mt-1 text-xs text-red-600" role="alert">{{ error }}</p>
  </div>
</template>
