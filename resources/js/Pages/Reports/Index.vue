<script setup>
import { ref, computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { MagnifyingGlassIcon, ChartBarIcon, StarIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  categories: { type: Array, default: () => [] },
  reports: { type: Array, default: () => [] },
  favorites: { type: Array, default: () => [] },
  recent: { type: Array, default: () => [] },
})

const search = ref('')
const category = ref('all')

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.reports.filter((r) =>
    (category.value === 'all' || r.category === category.value) &&
    (!q || r.title.toLowerCase().includes(q) || r.description.toLowerCase().includes(q)))
})
const grouped = computed(() => props.categories
  .map((c) => ({ ...c, items: filtered.value.filter((r) => r.category === c.key) }))
  .filter((c) => c.items.length))
const byKey = computed(() => Object.fromEntries(props.reports.map((r) => [r.key, r])))
const pinned = computed(() => props.favorites.map((k) => byKey.value[k]).filter(Boolean))
const recents = computed(() => props.recent.map((k) => byKey.value[k]).filter(Boolean))
const showShortcuts = computed(() => !search.value && category.value === 'all')
</script>

<template>
  <Head title="Report Center" />
  <AdminLayout title="Report Center">
    <div>
      <AppPageHeader title="Report Center" subtitle="Generate, review and export reports across HR, attendance, leave and payroll" />

      <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center">
        <div class="relative flex-1">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="search" type="text" placeholder="Search reports…"
            class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
        <div class="flex flex-wrap gap-2">
          <button v-for="c in [{ key: 'all', label: 'All' }, ...categories]" :key="c.key" type="button"
            :class="['rounded-full border px-3 py-1.5 text-xs font-medium', category === c.key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-indigo-300']"
            @click="category = c.key">{{ c.label }}</button>
        </div>
      </div>

      <template v-if="showShortcuts">
        <section v-if="pinned.length" class="mb-6">
          <h2 class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500"><StarIcon class="h-4 w-4" /> Favorites</h2>
          <div class="flex flex-wrap gap-2">
            <Link v-for="r in pinned" :key="r.key" :href="route('reports.show', r.key)" class="rounded-lg bg-white px-3 py-2 text-sm text-slate-700 shadow-sm ring-1 ring-slate-200/70 hover:ring-indigo-300">{{ r.title }}</Link>
          </div>
        </section>
        <section v-if="recents.length" class="mb-6">
          <h2 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Recently viewed</h2>
          <div class="flex flex-wrap gap-2">
            <Link v-for="r in recents" :key="r.key" :href="route('reports.show', r.key)" class="rounded-lg bg-white px-3 py-2 text-sm text-slate-700 shadow-sm ring-1 ring-slate-200/70 hover:ring-indigo-300">{{ r.title }}</Link>
          </div>
        </section>
      </template>

      <div v-if="!grouped.length" class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <EmptyState v-if="!reports.length" title="No reports available yet" subtitle="Your account has no report categories assigned. Ask an administrator for access." />
        <EmptyState v-else title="No reports match" subtitle="Try a different search or category." />
      </div>

      <section v-for="c in grouped" :key="c.key" class="mb-8">
        <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ c.label }}</h2>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <Link v-for="r in c.items" :key="r.key" :href="route('reports.show', r.key)"
            class="group rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70 transition hover:ring-indigo-300">
            <div class="flex items-start gap-3">
              <span class="rounded-lg bg-indigo-50 p-2 text-indigo-600"><ChartBarIcon class="h-5 w-5" /></span>
              <div>
                <p class="text-sm font-semibold text-slate-900">{{ r.title }}</p>
                <p class="mt-0.5 text-sm text-slate-500">{{ r.description }}</p>
              </div>
            </div>
          </Link>
        </div>
      </section>
    </div>
  </AdminLayout>
</template>
