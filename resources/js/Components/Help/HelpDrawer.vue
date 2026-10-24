<script setup>
// The in-page guide panel: a slide-over that explains the current page from its Help Center
// article. Docked beside the page on wide screens (non-modal), an overlay dialog on narrow ones.
import { computed, nextTick, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import {
  ArrowTopRightOnSquareIcon, ExclamationTriangleIcon, MagnifyingGlassIcon, PlayCircleIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'
import { helpIcon } from '@/Components/Help/helpIcons'
import HelpTask from '@/Components/Help/HelpTask.vue'
import HelpFlow from '@/Components/Help/HelpFlow.vue'
import HelpFeedback from '@/Components/Help/HelpFeedback.vue'
import { closeGuide, guide, openGuide } from '@/Composables/useHelpGuide'
import { startTour, tourReady } from '@/Composables/useHelpTour'

defineProps({ docked: { type: Boolean, default: false } })

const page = usePage()
const panelEl = ref(null)
const headingEl = ref(null)
const query = ref('')
const openTask = ref(null)

const ctx = computed(() => guide.ctx)
const panel = computed(() => guide.panel)
const roleNames = computed(() => (page.props.auth?.user?.roleNames ?? []).map(r => String(r).toLowerCase()))
const version = computed(() => panel.value?.updated ?? '1')

const tabs = computed(() => {
  const list = [{ id: 'guide', label: 'Guide', count: panel.value?.tasks?.length ?? 0 }]
  if (panel.value?.flow?.length) list.push({ id: 'flow', label: 'Flow', count: panel.value.flow.length })
  if (panel.value?.problems?.length) list.push({ id: 'faq', label: 'FAQ', count: panel.value.problems.length })
  return list
})

const q = computed(() => query.value.trim().toLowerCase())
const tasks = computed(() => {
  const all = panel.value?.tasks ?? []
  if (!q.value) return all
  return all.filter(t => [t.title, t.who, t.tip, ...(t.steps ?? [])].join(' ').toLowerCase().includes(q.value))
})
const problems = computed(() => {
  const all = panel.value?.problems ?? []
  if (!q.value) return all
  return all.filter(p => `${p.q} ${p.a}`.toLowerCase().includes(q.value))
})

const forYou = (task) => !!task.who && roleNames.value.some(r => task.who.toLowerCase().includes(r))

const tours = computed(() => panel.value?.tours ?? [])
const readyTours = ref({})
const tourNote = ref('')

function formatDate(d) {
  return d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : null
}

// Open the task for this page first, else the first one aimed at the user's role, else the first.
watch(panel, async (p) => {
  query.value = ''
  tourNote.value = ''
  if (!p) { openTask.value = null; return }
  const pick = p.task && p.tasks.some(t => t.id === p.task) ? p.task
    : (p.tasks.find(forYou)?.id ?? p.tasks[0]?.id ?? null)
  openTask.value = pick
  await nextTick()
  readyTours.value = Object.fromEntries((p.tours ?? []).map(t => [t.id, tourReady(t)]))
  if (p.task) document.getElementById(`help-task-${p.task}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
}, { immediate: true })

watch(() => guide.open, async (open) => {
  if (!open) return
  await nextTick()
  headingEl.value?.focus({ preventScroll: true })
}, { immediate: true })

function retry() {
  if (guide.ctx) openGuide(guide.ctx, { focus: false })
}

const toggleTask = (id) => { openTask.value = openTask.value === id ? null : id }

async function runTour(tour) {
  if (!readyTours.value[tour.id]) {
    tourNote.value = 'This tour needs the page controls on screen. Close any open dialogs and try again.'
    return
  }
  closeGuide({ restoreFocus: false })
  await nextTick()
  const started = await startTour(tour)
  if (!started) tourNote.value = 'The tour could not start on this screen.'
}

// ── Keyboard: Esc closes; in overlay mode Tab stays inside the panel ──────────
const FOCUSABLE = 'a[href],button:not([disabled]),textarea,input,select,[tabindex]:not([tabindex="-1"])'
function onKeydown(e) {
  if (e.key === 'Escape') {
    e.stopPropagation()
    closeGuide()
    return
  }
  if (e.key !== 'Tab' || !panelEl.value?.dataset.overlay) return
  const items = [...panelEl.value.querySelectorAll(FOCUSABLE)].filter(el => el.offsetParent !== null)
  if (!items.length) return
  const first = items[0]
  const last = items[items.length - 1]
  if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
}
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition-opacity duration-200 motion-reduce:transition-none"
      enter-from-class="opacity-0"
      leave-active-class="transition-opacity duration-150 motion-reduce:transition-none"
      leave-to-class="opacity-0"
    >
      <div
        v-if="guide.open && !docked"
        class="fixed inset-0 z-[34] bg-slate-900/40 backdrop-blur-[2px] print:hidden"
        aria-hidden="true"
        @click="closeGuide()"
      ></div>
    </Transition>

    <Transition
      enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
      enter-from-class="translate-x-full opacity-0"
      leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
      leave-to-class="translate-x-full opacity-0"
    >
      <aside
        v-if="guide.open && ctx"
        id="help-guide-panel"
        ref="panelEl"
        :role="docked ? 'complementary' : 'dialog'"
        :aria-modal="docked ? undefined : 'true'"
        :aria-label="`Guide: ${ctx.title}`"
        :data-overlay="docked ? undefined : 'true'"
        class="fixed inset-y-0 right-0 z-[35] flex w-full max-w-[28rem] flex-col bg-white shadow-2xl ring-1 ring-slate-200 print:hidden"
        @keydown="onKeydown"
      >
        <!-- Header -->
        <header class="relative shrink-0 border-b border-slate-100">
          <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" aria-hidden="true"></div>
          <div class="flex items-start gap-3 px-5 pb-4 pt-5">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600 ring-1 ring-indigo-100">
              <component :is="helpIcon(panel?.icon)" class="h-5 w-5" />
            </span>
            <div class="min-w-0 flex-1">
              <p class="text-[11px] font-semibold uppercase tracking-wide text-indigo-600">How this works</p>
              <h2 ref="headingEl" tabindex="-1" class="font-heading text-base font-semibold leading-snug text-slate-900 focus:outline-none">{{ panel?.title ?? ctx.title }}</h2>
              <p v-if="panel?.summary" class="mt-1 line-clamp-3 text-sm text-slate-500">{{ panel.summary }}</p>
            </div>
            <button
              type="button"
              class="shrink-0 rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
              aria-label="Close guide"
              @click="closeGuide()"
            ><XMarkIcon class="h-5 w-5" /></button>
          </div>

          <div v-if="panel" class="flex flex-wrap items-center gap-1.5 px-5 pb-3">
            <span v-for="a in panel.audience" :key="a" class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">{{ a }}</span>
            <span v-if="panel.updated" class="ml-auto text-[11px] text-slate-400">Updated {{ formatDate(panel.updated) }}</span>
          </div>

          <div v-if="tours.length" class="space-y-1.5 px-5 pb-3">
            <button
              v-for="t in tours" :key="t.id" type="button"
              class="group flex w-full items-center gap-2.5 rounded-xl bg-gradient-to-r from-indigo-600 to-indigo-500 px-3 py-2 text-left text-white shadow-sm transition-opacity hover:opacity-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:from-slate-200 disabled:to-slate-200 disabled:text-slate-500 disabled:shadow-none"
              :disabled="!readyTours[t.id]"
              @click="runTour(t)"
            >
              <PlayCircleIcon class="h-5 w-5 shrink-0" />
              <span class="min-w-0">
                <span class="block text-sm font-semibold leading-tight">{{ t.title }}</span>
                <span v-if="t.summary" class="block truncate text-xs opacity-80">{{ t.summary }}</span>
              </span>
            </button>
            <p v-if="tourNote" class="text-xs text-amber-700" role="status">{{ tourNote }}</p>
          </div>

          <div v-if="panel?.restricted && page.props.auth?.user" class="mx-5 mb-3 flex gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-100">
            <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
            <p>This module is normally for {{ panel.audience.join(', ') || 'specific roles' }}. Some steps may not be available to your account.</p>
          </div>
        </header>

        <!-- Loading / error -->
        <div v-if="guide.loading && !panel" class="flex-1 space-y-3 overflow-y-auto px-5 py-5" aria-busy="true" aria-live="polite">
          <div v-for="n in 4" :key="n" class="h-14 animate-pulse rounded-xl bg-slate-100 motion-reduce:animate-none"></div>
        </div>
        <div v-else-if="guide.error" class="flex-1 px-5 py-8 text-center" role="alert">
          <p class="text-sm text-slate-600">{{ guide.error }}</p>
          <button type="button" class="mt-3 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="retry">Try again</button>
        </div>

        <template v-else-if="panel">
          <!-- Tabs -->
          <div class="shrink-0 border-b border-slate-100 px-5" role="tablist" aria-label="Guide sections">
            <div class="-mb-px flex gap-5">
              <button
                v-for="t in tabs" :key="t.id" type="button" role="tab"
                :id="`help-tab-${t.id}`" :aria-selected="guide.tab === t.id" :aria-controls="`help-tabpanel-${t.id}`"
                class="flex items-center gap-1.5 border-b-2 py-2.5 text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 motion-reduce:transition-none"
                :class="guide.tab === t.id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
                @click="guide.tab = t.id"
              >
                {{ t.label }}
                <span class="rounded-full bg-slate-100 px-1.5 text-[10px] font-semibold text-slate-500">{{ t.count }}</span>
              </button>
            </div>
          </div>

          <!-- Body -->
          <div class="flex-1 space-y-3 overflow-y-auto px-5 py-4">
            <div v-if="guide.tab !== 'flow'" class="relative">
              <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <input
                v-model="query" type="search" aria-label="Search this guide" placeholder="Search this guide"
                class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
              />
            </div>

            <!-- Guide -->
            <div v-show="guide.tab === 'guide'" id="help-tabpanel-guide" role="tabpanel" aria-labelledby="help-tab-guide" class="space-y-3">
              <div v-if="panel.overview?.length && !q" class="space-y-2 rounded-xl bg-slate-50 px-3.5 py-3 text-sm leading-relaxed text-slate-600 ring-1 ring-slate-100">
                <p v-for="(p, i) in panel.overview" :key="i">{{ p }}</p>
              </div>
              <HelpTask
                v-for="t in tasks" :key="t.id"
                :slug="panel.slug" :version="version" :task="t"
                :open="openTask === t.id" :on-this-page="panel.task === t.id" :for-you="forYou(t)"
                @toggle="toggleTask(t.id)"
              />
              <p v-if="!tasks.length" class="py-6 text-center text-sm text-slate-400">No steps match "{{ query }}".</p>

              <div v-if="panel.related?.length && !q && page.props.auth?.user" class="pt-1">
                <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">Related guides</p>
                <ul class="m-0 list-none space-y-1 p-0">
                  <li v-for="r in panel.related" :key="r.slug">
                    <a :href="route('docs.show', r.slug)" target="_blank" rel="noopener noreferrer" class="group flex items-center justify-between rounded-lg px-2.5 py-1.5 text-sm text-slate-600 hover:bg-slate-50 hover:text-indigo-700">
                      <span>{{ r.title }}</span>
                      <ArrowTopRightOnSquareIcon class="h-3.5 w-3.5 text-slate-300 group-hover:text-indigo-500" />
                    </a>
                  </li>
                </ul>
              </div>
            </div>

            <!-- Flow -->
            <div v-if="panel.flow?.length" v-show="guide.tab === 'flow'" id="help-tabpanel-flow" role="tabpanel" aria-labelledby="help-tab-flow">
              <p class="mb-3 text-sm text-slate-500">The order in which this module moves a request or record from start to finish.</p>
              <HelpFlow :steps="panel.flow" />
            </div>

            <!-- FAQ -->
            <div v-if="panel.problems?.length" v-show="guide.tab === 'faq'" id="help-tabpanel-faq" role="tabpanel" aria-labelledby="help-tab-faq" class="space-y-2">
              <details v-for="(p, i) in problems" :key="i" class="group rounded-xl bg-white ring-1 ring-slate-200/70 open:ring-indigo-200">
                <summary class="cursor-pointer list-none rounded-xl px-3.5 py-3 text-sm font-medium text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">{{ p.q }}</summary>
                <p class="border-t border-slate-100 px-3.5 py-3 text-sm leading-relaxed text-slate-600">{{ p.a }}</p>
              </details>
              <p v-if="!problems.length" class="py-6 text-center text-sm text-slate-400">No questions match "{{ query }}".</p>
            </div>
          </div>

          <!-- Footer -->
          <footer class="shrink-0 space-y-3 border-t border-slate-100 bg-slate-50/60 px-5 py-3.5">
            <HelpFeedback :key="ctx.slug" :ctx="ctx" />
            <div class="flex items-center justify-between text-xs text-slate-400">
              <span>Press <kbd class="rounded border border-slate-200 bg-white px-1 font-sans text-slate-500">?</kbd> to toggle</span>
              <a
                v-if="ctx.fullUrl" :href="ctx.fullUrl" target="_blank" rel="noopener noreferrer"
                class="inline-flex items-center gap-1 font-medium text-indigo-600 hover:text-indigo-800"
              >Open full guide <ArrowTopRightOnSquareIcon class="h-3.5 w-3.5" /></a>
            </div>
          </footer>
        </template>
      </aside>
    </Transition>
  </Teleport>
</template>
