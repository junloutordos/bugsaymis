<script setup>
/**
 * Find a person (employee or student) or preview a role, then start a "view as" session.
 * Used by the View as page. Picking someone asks for a reason (useImpersonation.viewAs).
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'
import { viewAs } from '@/Composables/useImpersonation'

const ROLE_PRESETS = ['Staff', 'Faculty', 'Division Chief', 'HR Officer', 'Student']

const q = ref('')
const results = ref([])
const recent = ref([])
const loading = ref(true)
const message = ref('')
let debounce = null
let seq = 0

async function search() {
  const mine = ++seq
  loading.value = true
  message.value = ''
  try {
    const { data } = await axios.get(route('impersonate.candidates'), { params: { q: q.value } })
    if (mine !== seq) return
    results.value = data.data
    recent.value = data.recent ?? []
  } catch {
    if (mine === seq) message.value = 'Could not load people. Try again.'
  } finally {
    if (mine === seq) loading.value = false
  }
}

onMounted(search)
watch(q, () => { clearTimeout(debounce); debounce = setTimeout(search, 250) })
onBeforeUnmount(() => clearTimeout(debounce))

async function previewRole(role) {
  message.value = ''
  try {
    const { data } = await axios.get(route('impersonate.role-preview', { role }))
    viewAs(data.data)
  } catch (e) {
    message.value = e.response?.status === 404 ? `No active ${role} account to preview.` : 'Could not pick a sample person.'
  }
}

const initials = (name) => String(name || '?').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).slice(0, 2).map(w => w[0]?.toUpperCase()).join('') || '?'
const meta = (r) => (r.kind === 'student' ? [r.position] : [r.roles?.join(', '), r.position]).filter(Boolean).join(' · ')

const showRecent = computed(() => !q.value && recent.value.length > 0)
const everyone = computed(() => (showRecent.value ? results.value.filter(r => !recent.value.some(x => x.id === r.id && x.kind === r.kind)) : results.value))
</script>

<template>
  <div>
    <label class="relative block">
      <span class="sr-only">Search people</span>
      <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-3 h-5 w-5 text-slate-400" aria-hidden="true" />
      <input
        v-model="q"
        type="search"
        inputmode="search"
        enterkeyhint="search"
        autocomplete="off"
        placeholder="Search an employee or student by name, email or PISAY ID"
        class="h-11 w-full rounded-lg border border-slate-200 bg-white pl-10 pr-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 sm:text-sm"
      />
    </label>

    <p class="mt-4 text-xs font-medium text-slate-500">Or preview a role</p>
    <div class="-mx-1 mt-2 flex gap-2 overflow-x-auto px-1 pb-1 [scrollbar-width:none] sm:flex-wrap sm:overflow-visible [&::-webkit-scrollbar]:hidden">
      <button
        v-for="r in ROLE_PRESETS"
        :key="r"
        type="button"
        class="inline-flex h-9 shrink-0 items-center rounded-full border border-slate-200 bg-white px-3.5 text-sm text-slate-700 transition-colors hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:h-8 sm:px-3 sm:text-xs"
        @click="previewRole(r)"
      >
        {{ r }}
      </button>
    </div>
    <p v-if="message" class="mt-2 text-sm text-red-600" role="alert">{{ message }}</p>

    <div class="mt-4 max-h-72 overflow-y-auto overscroll-contain rounded-lg ring-1 ring-slate-200/70">
      <template v-if="showRecent">
        <p class="bg-slate-50 px-4 py-1.5 text-xs font-medium text-slate-500">Recent</p>
        <ul class="divide-y divide-slate-100">
          <li v-for="r in recent" :key="'r' + r.kind + r.id">
            <button type="button" class="flex min-h-[3.25rem] w-full items-center gap-3 px-4 py-2 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="viewAs(r)">
              <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700" aria-hidden="true">{{ initials(r.name) }}</span>
              <span class="min-w-0 flex-1">
                <span class="block truncate text-sm font-medium text-slate-900">{{ r.name }}</span>
                <span class="block truncate text-xs text-slate-500">{{ meta(r) }}</span>
              </span>
            </button>
          </li>
        </ul>
      </template>

      <p v-if="showRecent && everyone.length" class="bg-slate-50 px-4 py-1.5 text-xs font-medium text-slate-500">Everyone</p>
      <ul v-if="everyone.length" class="divide-y divide-slate-100">
        <li v-for="r in everyone" :key="r.kind + r.id">
          <button type="button" class="flex min-h-[3.25rem] w-full items-center gap-3 px-4 py-2 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="viewAs(r)">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700" aria-hidden="true">{{ initials(r.name) }}</span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-medium text-slate-900">{{ r.name }}</span>
              <span class="block truncate text-xs text-slate-500">{{ meta(r) }}</span>
            </span>
            <span v-if="r.kind === 'student'" class="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">Student</span>
          </button>
        </li>
      </ul>

      <div v-if="loading && !results.length && !recent.length" class="space-y-3 px-4 py-4" aria-hidden="true">
        <div v-for="n in 3" :key="n" class="flex items-center gap-3">
          <span class="h-9 w-9 animate-pulse rounded-full bg-slate-100 motion-reduce:animate-none" />
          <span class="flex-1 space-y-2"><span class="block h-3 w-2/5 animate-pulse rounded bg-slate-100 motion-reduce:animate-none" /><span class="block h-2.5 w-3/5 animate-pulse rounded bg-slate-100 motion-reduce:animate-none" /></span>
        </div>
      </div>
      <p v-else-if="!loading && !everyone.length && !showRecent" class="px-4 py-8 text-center text-sm text-slate-500">
        No one found. Try a name, an email or a PISAY ID.
      </p>
    </div>
  </div>
</template>
