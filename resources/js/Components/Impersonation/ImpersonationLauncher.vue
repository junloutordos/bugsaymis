<script setup>
import { computed, ref, watch } from 'vue'
import { EyeIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'
import { viewAs } from '@/Composables/useImpersonation'

const ROLE_PRESETS = ['Staff', 'Faculty', 'Division Chief', 'HR Officer', 'Student']

const open = ref(false)
const q = ref('')
const results = ref([])
const recent = ref([])
const loading = ref(false)
const message = ref('')
let debounce = null

async function search() {
  loading.value = true
  message.value = ''
  try {
    const { data } = await axios.get(route('impersonate.candidates'), { params: { q: q.value } })
    results.value = data.data
    recent.value = data.recent ?? []
  } catch {
    message.value = 'Could not load people.'
  } finally {
    loading.value = false
  }
}

watch(open, (v) => { if (v) search() })
watch(q, () => { clearTimeout(debounce); debounce = setTimeout(search, 250) })

async function previewRole(role) {
  message.value = ''
  try {
    const { data } = await axios.get(route('impersonate.role-preview', { role }))
    pick(data.data)
  } catch (e) {
    message.value = e.response?.status === 404 ? `No active ${role} account to preview.` : 'Could not pick a sample user.'
  }
}

function pick(target) {
  open.value = false
  viewAs(target)
}

const shown = computed(() => (q.value ? results.value : [...recent.value, ...results.value.filter(r => !recent.value.some(x => x.id === r.id && x.kind === r.kind))]))
</script>

<template>
  <div class="relative">
    <button
      type="button"
      class="relative inline-flex h-9 items-center gap-1.5 rounded-lg px-2.5 text-sm font-medium text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      aria-haspopup="dialog"
      :aria-expanded="open"
      @click="open = !open"
    >
      <EyeIcon class="h-5 w-5" aria-hidden="true" />
      <span class="hidden lg:inline">View as</span>
    </button>

    <div v-if="open" class="fixed inset-0 z-30" aria-hidden="true" @click="open = false" />
    <div
      v-if="open"
      role="dialog"
      aria-label="View as another user"
      class="absolute right-0 z-40 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-xl border border-slate-200 bg-white p-3 shadow-lg"
      @keydown.esc="open = false"
    >
      <label class="relative block">
        <span class="sr-only">Search people</span>
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" aria-hidden="true" />
        <input
          v-model="q"
          type="search"
          autofocus
          placeholder="Search an employee or student"
          class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
        />
      </label>

      <p class="mt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Preview a role</p>
      <div class="mt-1.5 flex flex-wrap gap-1.5">
        <button
          v-for="r in ROLE_PRESETS"
          :key="r"
          type="button"
          class="rounded-full border border-slate-200 px-2.5 py-1 text-xs text-slate-700 hover:border-indigo-300 hover:bg-indigo-50"
          @click="previewRole(r)"
        >
          {{ r }}
        </button>
      </div>

      <p v-if="!q && recent.length" class="mt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Recent and everyone</p>
      <p v-if="message" class="mt-2 text-xs text-red-600">{{ message }}</p>
      <ul class="mt-2 max-h-64 divide-y divide-slate-100 overflow-y-auto">
        <li v-for="r in shown" :key="r.kind + r.id">
          <button type="button" class="flex w-full flex-col items-start px-1 py-2 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50" @click="pick(r)">
            <span class="text-sm font-medium text-slate-800">{{ r.name }}</span>
            <span class="text-xs text-slate-500">{{ [r.kind === 'student' ? 'Student' : r.roles?.join(', '), r.position].filter(Boolean).join(' · ') }}</span>
          </button>
        </li>
        <li v-if="!loading && !shown.length" class="px-1 py-3 text-sm text-slate-500">No one found.</li>
      </ul>
    </div>
  </div>
</template>
