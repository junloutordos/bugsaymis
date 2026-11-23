<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { startPolling } from './data/load.js'
import { mergeFeed } from './data/merge.js'
import { dayHeading } from './format.js'
import StatusBanner from './components/StatusBanner.vue'
import ComponentList from './components/ComponentList.vue'
import IncidentCard from './components/IncidentCard.vue'
import MaintenanceList from './components/MaintenanceList.vue'
import ArchiveList from './components/ArchiveList.vue'

const MIS_URL = 'https://mis.crc.pshs.edu.ph'

const raw = ref(null)
const vm = computed(() => (raw.value ? mergeFeed(raw.value.status, raw.value.incidents, raw.value.override, new Date(raw.value.now ?? Date.now())) : null))
const names = computed(() => Object.fromEntries((vm.value?.components ?? []).map(c => [c.id, c.name])))

// Past incidents grouped under a heading per day (Manila).
const pastByDay = computed(() => {
  const groups = []
  for (const i of vm.value?.pastIncidents ?? []) {
    const h = dayHeading(i.startedAt)
    const g = groups.find(x => x.heading === h)
    g ? g.items.push(i) : groups.push({ heading: h, items: [i] })
  }
  return groups
})

let stop
onMounted(async () => {
  if (import.meta.env.DEV) {
    const name = new URLSearchParams(location.search).get('fixture')
    if (name) {
      const { scenario } = await import('../fixtures/index.js')
      raw.value = scenario(name)
      return
    }
  }
  stop = startPolling((d) => { raw.value = d })
})
onUnmounted(() => stop?.())
</script>

<template>
  <div class="min-h-screen bg-paper font-sans text-ink antialiased dark:bg-night dark:text-slate-100">
    <header class="border-b border-slate-200 bg-white dark:border-white/10 dark:bg-night-raised">
      <div class="mx-auto flex max-w-[880px] items-center justify-between gap-4 px-5 py-4">
        <picture>
          <source srcset="/atlas-logo-white.png" media="(prefers-color-scheme: dark)" />
          <img src="/atlas-logo.png" alt="Atlas" class="h-8 w-auto sm:h-9" width="97" height="36" />
        </picture>
        <a :href="MIS_URL" class="rounded-lg bg-atlas px-4 py-2 text-sm font-medium text-white outline-none hover:bg-[#1A43A3] focus-visible:ring-2 focus-visible:ring-atlas focus-visible:ring-offset-2 dark:focus-visible:ring-offset-night-raised">Open Atlas</a>
      </div>
    </header>

    <main class="mx-auto max-w-[880px] px-5 pb-16 pt-9 sm:pt-12">
      <p v-if="!vm" class="text-slate-600 dark:text-slate-300" role="status">Loading status…</p>

      <template v-else>
        <StatusBanner :overall="vm.overall" :stale="vm.stale" :generated-at="vm.generatedAt" :blocked-count="vm.blockedCount" />

        <section v-if="vm.activeIncidents.length" class="mt-10" aria-labelledby="active-heading">
          <h2 id="active-heading" class="text-lg font-semibold">Current incidents</h2>
          <div class="mt-3 space-y-4">
            <IncidentCard v-for="i in vm.activeIncidents" :key="i.id" :incident="i" :component-names="names" />
          </div>
        </section>

        <div v-if="vm.maintenances.length" class="mt-10"><MaintenanceList :maintenances="vm.maintenances" :component-names="names" /></div>

        <div class="mt-10"><ComponentList :components="vm.components" /></div>

        <p v-if="vm.incidentsUnavailable" class="mt-4 text-sm text-slate-500 dark:text-slate-400" role="status">
          Incident details could not be loaded. Service status above is still current.
        </p>

        <section class="mt-12" aria-labelledby="past-heading">
          <h2 id="past-heading" class="text-lg font-semibold">Past incidents</h2>
          <p v-if="!pastByDay.length" class="mt-3 text-slate-600 dark:text-slate-300">No incidents in the last 14 days.</p>
          <div v-for="g in pastByDay" :key="g.heading" class="mt-5">
            <h3 class="mb-2 text-sm font-semibold text-slate-600 dark:text-slate-300">{{ g.heading }}</h3>
            <div class="space-y-4"><IncidentCard v-for="i in g.items" :key="i.id" :incident="i" :component-names="names" /></div>
          </div>
          <ArchiveList :incidents="vm.archivedIncidents" :component-names="names" />
        </section>
      </template>
    </main>

    <footer class="border-t border-slate-200 dark:border-white/10">
      <p class="mx-auto max-w-[880px] px-5 py-6 text-sm text-slate-500 dark:text-slate-400">
        Atlas is the campus information system of the Philippine Science High School, Caraga Region Campus. This page is hosted separately so it stays available when Atlas is not. Times are in Philippine time (PHT).
        <a href="/feed.xml" class="ml-1 rounded text-atlas underline outline-none focus-visible:ring-2 focus-visible:ring-atlas dark:text-blue-400">Subscribe to updates with an Atom feed</a>.
      </p>
    </footer>
  </div>
</template>
