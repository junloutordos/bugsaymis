<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { EyeIcon, MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'
import { viewAs } from '@/Composables/useImpersonation'

const ROLE_PRESETS = ['Staff', 'Faculty', 'Division Chief', 'HR Officer', 'Student']

const open = ref(false)
const q = ref('')
const results = ref([])
const recent = ref([])
const loading = ref(false)
const message = ref('')
const searchEl = ref(null)
let debounce = null
let seq = 0

async function search() {
  const mine = ++seq
  loading.value = true
  message.value = ''
  try {
    const { data } = await axios.get(route('impersonate.candidates'), { params: { q: q.value } })
    if (mine !== seq) return // a newer search is in flight
    results.value = data.data
    recent.value = data.recent ?? []
  } catch {
    if (mine === seq) message.value = 'Could not load people. Try again.'
  } finally {
    if (mine === seq) loading.value = false
  }
}

function close() { open.value = false }
function toggle() { open.value = !open.value }

// On a phone the panel is a bottom sheet: keep the page behind it still, and don't pop the keyboard open uninvited.
watch(open, async (v) => {
  document.body.style.overflow = v ? 'hidden' : ''
  if (!v) { q.value = ''; message.value = ''; return }
  search()
  await nextTick()
  if (window.matchMedia?.('(pointer: fine)').matches) searchEl.value?.focus()
})
watch(q, () => { clearTimeout(debounce); debounce = setTimeout(search, 250) })
onBeforeUnmount(() => { clearTimeout(debounce); document.body.style.overflow = '' })

async function previewRole(role) {
  message.value = ''
  try {
    const { data } = await axios.get(route('impersonate.role-preview', { role }))
    pick(data.data)
  } catch (e) {
    message.value = e.response?.status === 404 ? `No active ${role} account to preview.` : 'Could not pick a sample person.'
  }
}

function pick(target) {
  close()
  viewAs(target)
}

const initials = (name) => String(name || '?').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).slice(0, 2).map(w => w[0]?.toUpperCase()).join('') || '?'
const meta = (r) => (r.kind === 'student' ? [r.position] : [r.roles?.join(', '), r.position]).filter(Boolean).join(' · ')

const showRecent = computed(() => !q.value && recent.value.length > 0)
const everyone = computed(() => (showRecent.value ? results.value.filter(r => !recent.value.some(x => x.id === r.id && x.kind === r.kind)) : results.value))
</script>

<template>
  <div>
    <button
      type="button"
      class="relative inline-flex h-9 items-center gap-1.5 rounded-lg px-2.5 text-sm font-medium text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      aria-haspopup="dialog"
      :aria-expanded="open"
      aria-label="View as another user"
      @click="toggle"
    >
      <EyeIcon class="h-5 w-5" aria-hidden="true" />
      <span class="hidden lg:inline">View as</span>
    </button>

    <Teleport to="body">
      <Transition
        enter-active-class="transition duration-150 ease-out motion-reduce:transition-none"
        enter-from-class="opacity-0"
        leave-active-class="transition duration-100 ease-in motion-reduce:transition-none"
        leave-to-class="opacity-0"
      >
        <div v-if="open" class="fixed inset-0 z-50" @keydown.esc="close">
          <div class="absolute inset-0 bg-slate-900/40" aria-hidden="true" @click="close" />

          <!-- Phone: bottom sheet. sm and up: a panel under the top bar, right-aligned like the other menus. -->
          <section
            role="dialog"
            aria-modal="true"
            aria-labelledby="view-as-title"
            class="absolute inset-x-0 bottom-0 flex max-h-[88dvh] flex-col rounded-t-2xl bg-white shadow-xl ring-1 ring-slate-200/70 sm:inset-x-auto sm:bottom-auto sm:right-4 sm:top-[calc(var(--imp-banner-h,0px)+3.75rem)] sm:max-h-[min(34rem,calc(100dvh-6rem))] sm:w-[27rem] sm:rounded-xl md:right-6 lg:right-8"
          >
            <div class="flex shrink-0 justify-center pt-2 sm:hidden" aria-hidden="true">
              <span class="h-1 w-10 rounded-full bg-slate-300" />
            </div>

            <header class="flex shrink-0 items-start justify-between gap-3 px-4 pb-3 pt-3 sm:pt-4">
              <div class="min-w-0">
                <h2 id="view-as-title" class="font-heading text-base font-semibold text-indigo-900">View as another user</h2>
                <p class="mt-0.5 text-sm text-slate-500">You see what they see. Actions are recorded.</p>
              </div>
              <button
                type="button"
                class="-mr-1.5 -mt-1 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                aria-label="Close"
                @click="close"
              >
                <XMarkIcon class="h-5 w-5" />
              </button>
            </header>

            <div class="shrink-0 px-4">
              <label class="relative block">
                <span class="sr-only">Search people</span>
                <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-3 h-5 w-5 text-slate-400" aria-hidden="true" />
                <input
                  ref="searchEl"
                  v-model="q"
                  type="search"
                  inputmode="search"
                  enterkeyhint="search"
                  autocomplete="off"
                  placeholder="Name, email or PISAY ID"
                  class="h-11 w-full rounded-lg border border-slate-200 bg-white pl-10 pr-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 sm:text-sm"
                />
              </label>

              <p class="mt-4 text-xs font-medium text-slate-500">Or preview a role</p>
              <div class="-mx-4 mt-2 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none] sm:mx-0 sm:flex-wrap sm:gap-1.5 sm:overflow-visible sm:px-0 [&::-webkit-scrollbar]:hidden">
                <button
                  v-for="r in ROLE_PRESETS"
                  :key="r"
                  type="button"
                  class="inline-flex h-9 shrink-0 items-center rounded-full border border-slate-200 bg-white px-3.5 text-sm text-slate-700 sm:px-3 transition-colors hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:h-8 sm:text-xs"
                  @click="previewRole(r)"
                >
                  {{ r }}
                </button>
              </div>
              <p v-if="message" class="mt-2 text-sm text-red-600" role="alert">{{ message }}</p>
            </div>

            <div class="mt-3 min-h-0 flex-1 overflow-y-auto overscroll-contain border-t border-slate-100 pb-[max(0.5rem,env(safe-area-inset-bottom))]">
              <template v-if="showRecent">
                <p class="px-4 pb-1 pt-3 text-xs font-medium text-slate-500">Recent</p>
                <ul class="divide-y divide-slate-100">
                  <li v-for="r in recent" :key="'r' + r.kind + r.id">
                    <button type="button" class="flex min-h-[3.25rem] w-full items-center gap-3 px-4 py-2 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="pick(r)">
                      <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700" aria-hidden="true">{{ initials(r.name) }}</span>
                      <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium text-slate-900">{{ r.name }}</span>
                        <span class="block truncate text-xs text-slate-500">{{ meta(r) }}</span>
                      </span>
                    </button>
                  </li>
                </ul>
              </template>

              <p v-if="showRecent && everyone.length" class="px-4 pb-1 pt-3 text-xs font-medium text-slate-500">Everyone</p>
              <ul v-if="everyone.length" class="divide-y divide-slate-100">
                <li v-for="r in everyone" :key="r.kind + r.id">
                  <button type="button" class="flex min-h-[3.25rem] w-full items-center gap-3 px-4 py-2 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="pick(r)">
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
          </section>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
