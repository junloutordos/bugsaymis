<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { CHANGE_GROUPS } from '@/Constants/changelogGroups'
import PreviewNotice from '@/Components/Changelog/PreviewNotice.vue'
import HighlightCarousel from '@/Components/Changelog/HighlightCarousel.vue'
import AppModal from '@/Components/AppModal.vue'
import { buildShowMeUrl, stashSpotlight } from '@/Composables/useWhatsNewSpotlight'
import {
  MagnifyingGlassIcon, PrinterIcon, ClockIcon, TagIcon, PhotoIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  versions: { type: Array, default: () => [] },
})

// Reopen a release's screenshot highlights (same carousel as the What's New modal).
const highlightsEntry = ref(null)
const highlightsIdx = ref(0)
const highlightsCurrent = computed(() => highlightsEntry.value?.highlights?.[highlightsIdx.value] ?? null)
function openHighlights(entry) { highlightsIdx.value = 0; highlightsEntry.value = entry }
function showMe(slide) {
  const version = highlightsEntry.value.version
  const url = buildShowMeUrl(slide, version)
  highlightsEntry.value = null
  if (!url) return
  stashSpotlight(slide, version)
  router.visit(url)
}

const search = ref('')
const activeGroup = ref('all') // all | features | fixes | improvements

const stats = computed(() => {
  let features = 0
  let fixes = 0
  for (const v of props.versions) {
    features += v.changes?.features?.length ?? 0
    fixes += (v.changes?.fixes?.length ?? 0) + (v.changes?.improvements?.length ?? 0)
  }
  return {
    features,
    fixes,
    releases: props.versions.length,
    current: props.versions.find((v) => v.is_current)?.version ?? props.versions[0]?.version ?? '—',
  }
})

function matchesSearch(text) {
  if (!search.value.trim()) return true
  return text.toLowerCase().includes(search.value.trim().toLowerCase())
}

function visibleBullets(entry, groupKey) {
  const bullets = entry.changes?.[groupKey] ?? []
  return bullets.filter((b) => matchesSearch(b))
}

function entryHasVisibleContent(entry) {
  const groups = activeGroup.value === 'all'
    ? CHANGE_GROUPS.map((g) => g.key)
    : [activeGroup.value]
  return groups.some((key) => visibleBullets(entry, key).length > 0)
}

const filteredVersions = computed(() => props.versions.filter(entryHasVisibleContent))

const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(filteredVersions.value.length / PER_PAGE)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return filteredVersions.value.slice(start, start + PER_PAGE)
})

function fmtDate(d) {
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}

// Deep-link support: the What's New modal links here as #version-2.99.999.
// The linked release is always the current one, which sorts first — so it's
// always on page 1, no pagination jump needed.
const highlightedVersion = ref(null)

onMounted(async () => {
  const hash = window.location.hash
  if (!hash.startsWith('#version-')) return
  const version = hash.slice('#version-'.length)

  await nextTick()
  const el = document.getElementById(`version-${version}`)
  if (!el) return

  el.scrollIntoView({ behavior: 'smooth', block: 'start' })
  highlightedVersion.value = version
  setTimeout(() => { highlightedVersion.value = null }, 2000)
})
</script>

<template>
  <Head title="Changelog" />
  <AdminLayout title="Changelog">
    <div class="mx-auto max-w-5xl space-y-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="font-heading text-lg font-semibold text-slate-800">Changelog</h1>
          <p class="text-sm text-slate-500">Full release history of Atlas.</p>
        </div>
        <a
          :href="route('changelog.print')"
          target="_blank"
          rel="noopener"
          class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700"
        >
          <PrinterIcon class="h-4 w-4" /> Print
        </a>
      </div>

      <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <AppCard :padded="true">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Current Version</p>
          <p class="mt-1 text-xl font-bold text-indigo-600">v{{ stats.current }}</p>
        </AppCard>
        <AppCard :padded="true">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Releases</p>
          <p class="mt-1 text-xl font-bold text-slate-800">{{ stats.releases }}</p>
        </AppCard>
        <AppCard :padded="true">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Features Shipped</p>
          <p class="mt-1 text-xl font-bold text-slate-800">{{ stats.features }}</p>
        </AppCard>
        <AppCard :padded="true">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Fixes Shipped</p>
          <p class="mt-1 text-xl font-bold text-slate-800">{{ stats.fixes }}</p>
        </AppCard>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <div class="relative flex-1 min-w-[200px]">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input
            v-model="search"
            type="text"
            placeholder="Search the changelog..."
            class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          />
        </div>
        <button
          v-for="opt in [{ key: 'all', label: 'All' }, ...CHANGE_GROUPS]"
          :key="opt.key"
          type="button"
          class="rounded-lg px-3 py-2 text-xs font-medium transition-colors"
          :class="activeGroup === opt.key
            ? 'bg-indigo-600 text-white'
            : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'"
          @click="activeGroup = opt.key; currentPage = 1"
        >
          {{ opt.label }}
        </button>
      </div>

      <div class="space-y-4">
        <AppCard
          v-for="entry in displayed"
          :key="entry.version"
          :id="`version-${entry.version}`"
          :padded="true"
          class="scroll-mt-4 border-l-4 transition-colors duration-700"
          :class="highlightedVersion === entry.version ? 'border-blue-400' : 'border-transparent'"
        >
          <div class="mb-3 flex flex-wrap items-center gap-2">
            <TagIcon class="h-4 w-4 text-indigo-500" />
            <span class="text-sm font-semibold text-slate-800">v{{ entry.version }}</span>
            <AppBadge v-if="entry.is_current" color="indigo">Current</AppBadge>
            <button
              v-if="entry.highlights?.length"
              type="button"
              class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50"
              @click="openHighlights(entry)"
            >
              <PhotoIcon class="h-3.5 w-3.5" /> View highlights
            </button>
            <span class="ml-auto flex items-center gap-1 text-xs text-slate-400">
              <ClockIcon class="h-3.5 w-3.5" /> {{ fmtDate(entry.date) }}
            </span>
          </div>
          <p class="mb-3 text-sm text-slate-600">{{ entry.remarks }}</p>
          <PreviewNotice class="mb-3" :preview="entry.changes?.preview" />

          <div v-for="group in CHANGE_GROUPS" :key="group.key">
            <template v-if="(activeGroup === 'all' || activeGroup === group.key) && visibleBullets(entry, group.key).length">
              <p class="mt-3 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <component :is="group.icon" class="h-3.5 w-3.5" /> {{ group.label }}
              </p>
              <ul class="mt-1.5 space-y-1.5">
                <li
                  v-for="(item, i) in visibleBullets(entry, group.key)"
                  :key="i"
                  class="flex items-start gap-2 text-sm text-slate-600"
                >
                  <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full" :class="group.dot" />
                  <span>{{ item }}</span>
                </li>
              </ul>
            </template>
          </div>
        </AppCard>

        <EmptyState v-if="!displayed.length" title="No matching changelog entries" subtitle="Try a different search or filter." />
      </div>

      <div v-if="totalPages > 1" class="flex items-center justify-center gap-2 pt-2">
        <button
          v-for="page in totalPages"
          :key="page"
          type="button"
          class="h-8 w-8 rounded-lg text-xs font-medium"
          :class="page === currentPage ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'"
          @click="currentPage = page"
        >
          {{ page }}
        </button>
      </div>
    </div>

    <AppModal
      :show="!!highlightsEntry"
      :title="highlightsEntry ? `What's new in v${highlightsEntry.version}` : ''"
      size="4xl"
      body-class="pb-1"
      @close="highlightsEntry = null"
    >
      <HighlightCarousel
        v-if="highlightsEntry"
        :slides="highlightsEntry.highlights"
        @change="(i) => (highlightsIdx = i)"
      />
      <template #footer>
        <button type="button" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100" @click="highlightsEntry = null">Close</button>
        <button
          v-if="highlightsCurrent?.route"
          type="button"
          class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700"
          @click="showMe(highlightsCurrent)"
        >{{ highlightsCurrent.cta || 'Show me' }}</button>
      </template>
    </AppModal>
  </AdminLayout>
</template>
