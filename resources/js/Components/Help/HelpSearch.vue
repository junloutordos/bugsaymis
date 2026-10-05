<script setup>
import { ref, watch, computed, onBeforeUnmount } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { helpIcon } from './helpIcons'

const props = defineProps({
  showAll: { type: Boolean, default: false },
  size: { type: String, default: 'lg' }, // lg | sm
  placeholder: { type: String, default: 'Search guides, tasks and problems' },
})

const query = ref('')
const results = ref([])
const loading = ref(false)
const open = ref(false)
const active = ref(-1)
let timer = null
let seq = 0

const trimmed = computed(() => query.value.trim())
const terms = computed(() => trimmed.value.toLowerCase().split(/\s+/).filter(t => t.length >= 2))

watch(query, () => {
  active.value = -1
  clearTimeout(timer)
  if (trimmed.value.length < 2) {
    results.value = []
    loading.value = false
    return
  }
  loading.value = true
  timer = setTimeout(run, 180)
})

async function run() {
  const mine = ++seq
  try {
    const { data } = await axios.get(route('docs.search'), { params: { q: trimmed.value, all: props.showAll ? 1 : 0 } })
    if (mine === seq) results.value = data.results
  } catch {
    if (mine === seq) results.value = []
  } finally {
    if (mine === seq) loading.value = false
  }
}

function go(hit) {
  const base = route('docs.show', hit.slug) + (props.showAll ? '?all=1' : '')
  open.value = false
  router.visit(hit.snippet?.anchor ? `${base}#${hit.snippet.anchor}` : base)
}

function onKey(e) {
  if (e.key === 'ArrowDown') { e.preventDefault(); active.value = Math.min(active.value + 1, results.value.length - 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); active.value = Math.max(active.value - 1, 0) }
  else if (e.key === 'Enter' && results.value.length) { e.preventDefault(); go(results.value[Math.max(active.value, 0)]) }
  else if (e.key === 'Escape') { open.value = false; e.target.blur() }
}

function parts(text) {
  if (!text || !terms.value.length) return [{ t: text ?? '', hit: false }]
  const re = new RegExp(`(${terms.value.map(t => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})`, 'ig')
  return text.split(re).filter(Boolean).map(t => ({ t, hit: terms.value.includes(t.toLowerCase()) }))
}

function onBlur() { setTimeout(() => { open.value = false }, 120) }
onBeforeUnmount(() => clearTimeout(timer))

const inputClass = computed(() => props.size === 'lg'
  ? 'h-12 pl-12 pr-10 text-base'
  : 'h-9 pl-9 pr-8 text-sm')
const iconClass = computed(() => props.size === 'lg' ? 'left-4 h-5 w-5' : 'left-3 h-4 w-4')
</script>

<template>
  <div class="relative">
    <MagnifyingGlassIcon :class="['pointer-events-none absolute top-1/2 -translate-y-1/2 text-slate-400', iconClass]" />
    <input
      v-model="query"
      type="search"
      role="combobox"
      aria-label="Search the Help Center"
      :aria-expanded="open && trimmed.length >= 2"
      autocomplete="off"
      :placeholder="placeholder"
      :class="['w-full rounded-xl border border-slate-200 bg-white text-indigo-900 placeholder-slate-400 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/30 [&::-webkit-search-cancel-button]:hidden [&::-webkit-search-cancel-button]:appearance-none', inputClass]"
      @focus="open = true"
      @blur="onBlur"
      @keydown="onKey"
    />
    <button v-if="query" type="button" aria-label="Clear search"
      class="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1 text-slate-400 hover:text-slate-600"
      @mousedown.prevent="query = ''">
      <XMarkIcon class="h-4 w-4" />
    </button>

    <div v-if="open && trimmed.length >= 2"
      :class="['absolute left-0 right-0 z-30 mt-2 max-h-[26rem] overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-lg',
        size === 'sm' ? 'lg:right-auto lg:w-[30rem]' : '']">
      <p v-if="loading && !results.length" class="px-4 py-3 text-sm text-slate-500">Searching…</p>
      <p v-else-if="!results.length" class="px-4 py-4 text-sm text-slate-500">
        Nothing matched “{{ trimmed }}”. Try fewer or different words, such as the module name.
      </p>
      <ul v-else role="listbox" class="divide-y divide-slate-100">
        <li v-for="(hit, i) in results" :key="hit.slug" role="option" :aria-selected="i === active">
          <a :href="route('docs.show', hit.slug)"
            :class="['flex items-start gap-3 px-4 py-3', i === active ? 'bg-indigo-50' : 'hover:bg-slate-50']"
            @mousedown.prevent="go(hit)" @mousemove="active = i">
            <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
              <component :is="helpIcon(hit.icon)" class="h-4 w-4" />
            </span>
            <span class="min-w-0">
              <span class="block text-sm font-medium text-indigo-900">
                <template v-for="(p, k) in parts(hit.title)" :key="k"><mark v-if="p.hit" class="rounded bg-indigo-100 px-0.5 text-indigo-900">{{ p.t }}</mark><template v-else>{{ p.t }}</template></template>
                <span v-if="hit.restricted" class="ml-2 text-xs font-normal text-slate-400">Not on your account</span>
              </span>
              <span v-if="hit.snippet" class="mt-0.5 block text-xs text-slate-500">
                <span class="font-medium text-slate-600">{{ hit.snippet.label }}</span> —
                <template v-for="(p, k) in parts(hit.snippet.text)" :key="k"><mark v-if="p.hit" class="rounded bg-indigo-100 px-0.5 text-slate-700">{{ p.t }}</mark><template v-else>{{ p.t }}</template></template>
              </span>
              <span v-else class="mt-0.5 block text-xs text-slate-500">{{ hit.summary }}</span>
            </span>
          </a>
        </li>
      </ul>
    </div>
  </div>
</template>
