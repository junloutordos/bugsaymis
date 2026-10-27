<script setup>
import { ref } from 'vue'
import axios from 'axios'
import { MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  id:          { type: String, required: true },
  label:       { type: String, required: true },
  hint:        { type: String, default: '' },
  modelValue:  { type: Object, default: null },   // { id, name, position } | null
  error:       { type: String, default: '' },
  excludeId:   { type: Number, default: null },
})
const emit = defineEmits(['update:modelValue'])

const query = ref('')
const results = ref([])
let timer = null

function search() {
  clearTimeout(timer)
  if (query.value.trim().length < 2) { results.value = []; return }
  timer = setTimeout(async () => {
    const { data } = await axios.get('/admin/rbac/users', { params: { search: query.value, per_page: 8, status: 'active' } })
    results.value = data.data.filter((u) => u.id !== props.excludeId)
  }, 250)
}
function pick(u) { emit('update:modelValue', { id: u.id, name: u.name, position: u.position }); query.value = ''; results.value = [] }
</script>

<template>
  <div class="relative">
    <label class="app-label" :for="id">{{ label }}</label>
    <div v-if="modelValue" class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
      <div class="min-w-0">
        <p class="truncate text-sm font-medium text-slate-900">{{ modelValue.name }}</p>
        <p v-if="modelValue.position" class="truncate text-xs text-slate-500">{{ modelValue.position }}</p>
      </div>
      <button type="button" class="rounded p-1 text-slate-400 hover:bg-slate-200 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Clear ${label}`" @click="emit('update:modelValue', null)">
        <XMarkIcon class="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
    <template v-else>
      <div class="relative">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input :id="id" v-model="query" type="text" autocomplete="off" placeholder="Type a name…" class="app-input pl-9" @input="search" />
      </div>
      <ul v-if="results.length" class="absolute z-20 mt-1 w-full overflow-hidden rounded-lg bg-white shadow-lg ring-1 ring-slate-200" role="listbox">
        <li v-for="u in results" :key="u.id">
          <button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 focus:bg-indigo-50 focus:outline-none" @click="pick(u)">
            <span class="font-medium text-slate-800">{{ u.name }}</span>
            <span v-if="u.position" class="ml-2 text-xs text-slate-500">{{ u.position }}</span>
          </button>
        </li>
      </ul>
    </template>
    <p v-if="hint && !error" class="mt-1 text-xs text-slate-500">{{ hint }}</p>
    <p v-if="error" class="mt-1 text-xs text-rose-600" role="alert">{{ error }}</p>
  </div>
</template>
