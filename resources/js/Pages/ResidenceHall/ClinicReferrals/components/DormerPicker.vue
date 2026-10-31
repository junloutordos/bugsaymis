<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import { MagnifyingGlassIcon, ChevronUpDownIcon, XMarkIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  modelValue: { type: Object, default: null },        // { intern_id, name, grade_section, hall, room }
  excludeIds: { type: Array, default: () => [] },     // dormers already on the form
  error:      { type: String, default: null },
})
const emit = defineEmits(['update:modelValue'])

const open = ref(false)
const term = ref('')
const results = ref([])
const loading = ref(false)
const active = ref(0)
const root = ref(null)
const input = ref(null)

let timer, seq = 0
async function load(q) {
  const mine = ++seq
  loading.value = true
  try {
    const { data } = await window.axios.get(route('rh.clinic-referrals.dormers'), { params: { q } })
    if (mine === seq) { results.value = data; active.value = 0 }
  } catch {
    if (mine === seq) results.value = []
  } finally {
    if (mine === seq) loading.value = false
  }
}

watch(term, (q) => { clearTimeout(timer); timer = setTimeout(() => load(q), 250) })

function show() {
  open.value = true
  if (!results.value.length) load(term.value)
}

const taken = (r) => props.excludeIds.includes(r.intern_id)

function pick(r) {
  if (taken(r)) return
  emit('update:modelValue', r)
  open.value = false
  term.value = ''
}

function clear() {
  emit('update:modelValue', null)
  term.value = ''
  open.value = true
  load('')
  requestAnimationFrame(() => input.value?.focus())
}

function onKey(e) {
  if (!open.value && ['ArrowDown', 'Enter'].includes(e.key)) { show(); return }
  if (e.key === 'ArrowDown') { e.preventDefault(); active.value = Math.min(active.value + 1, results.value.length - 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); active.value = Math.max(active.value - 1, 0) }
  else if (e.key === 'Enter') { e.preventDefault(); if (results.value[active.value]) pick(results.value[active.value]) }
  else if (e.key === 'Escape') { open.value = false }
}

function outside(e) { if (root.value && !root.value.contains(e.target)) open.value = false }
document.addEventListener('mousedown', outside)
onBeforeUnmount(() => { document.removeEventListener('mousedown', outside); clearTimeout(timer) })

const initials = computed(() => (props.modelValue?.name || '?').split(/[\s,]+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase())
</script>

<template>
  <div ref="root" class="relative">
    <!-- Selected -->
    <div v-if="modelValue"
         class="flex items-center gap-3 rounded-xl border border-indigo-200 bg-indigo-50/50 px-3 py-2.5">
      <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-white text-xs font-semibold text-indigo-700 ring-1 ring-indigo-100">{{ initials }}</span>
      <div class="min-w-0 flex-1">
        <p class="truncate text-sm font-semibold text-slate-900">{{ modelValue.name }}</p>
        <p class="truncate text-xs text-slate-500">
          {{ modelValue.grade_section || 'Grade and section not set' }}
          <template v-if="modelValue.hall"> · {{ modelValue.hall }}</template>
          <template v-if="modelValue.room"> · Room {{ modelValue.room }}</template>
        </p>
      </div>
      <button type="button" class="rounded-lg p-2 text-slate-400 hover:bg-white hover:text-slate-600" aria-label="Change dormer" @click="clear">
        <XMarkIcon class="h-4 w-4" />
      </button>
    </div>

    <!-- Search -->
    <template v-else>
      <div class="relative">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input ref="input" v-model="term" type="text" autocomplete="off" role="combobox" :aria-expanded="open"
               placeholder="Search dormer by name…"
               :class="['app-input pl-9 pr-9 !py-3 sm:!py-2', error ? '!border-red-400' : '']"
               @focus="show" @keydown="onKey" />
        <ChevronUpDownIcon class="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
      </div>

      <div v-if="open"
           class="absolute z-30 mt-1.5 max-h-72 w-full overflow-y-auto rounded-xl bg-white py-1 shadow-xl ring-1 ring-slate-200">
        <p v-if="loading && !results.length" class="px-4 py-3 text-sm text-slate-400">Searching…</p>
        <p v-else-if="!results.length" class="px-4 py-3 text-sm text-slate-400">No active dormer matches “{{ term }}”.</p>
        <button v-for="(r, i) in results" :key="r.intern_id" type="button" :disabled="taken(r)"
                :class="['flex w-full items-center gap-3 px-4 py-2.5 text-left transition-colors',
                         i === active ? 'bg-indigo-50' : 'hover:bg-slate-50', taken(r) ? 'cursor-not-allowed opacity-50' : '']"
                @mouseenter="active = i" @click="pick(r)">
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-medium text-slate-800">{{ r.name }}</p>
            <p class="truncate text-xs text-slate-500">{{ r.grade_section || '—' }}<template v-if="r.hall"> · {{ r.hall }}</template></p>
          </div>
          <span v-if="taken(r)" class="flex items-center gap-1 text-[11px] text-slate-400"><CheckCircleIcon class="h-4 w-4" />On form</span>
        </button>
      </div>
    </template>

    <p v-if="error" class="mt-1 text-xs text-red-500">{{ error }}</p>
  </div>
</template>
