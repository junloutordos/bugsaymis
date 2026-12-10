<script setup>
import { ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { ArrowDownTrayIcon, MagnifyingGlassIcon, UserGroupIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  people: { type: Object, required: true },
  totals: { type: Object, required: true },
  filters: { type: Object, required: true },
  anythingPublished: Boolean,
})

const AUDIENCES = [{ key: 'employee', label: 'Employees' }, { key: 'student', label: 'Students' }]
const STATUSES = [{ key: 'all', label: 'Everyone' }, { key: 'done', label: 'Accepted' }, { key: 'pending', label: 'Not yet' }]
const PURPOSES = { publicity: 'Publicity', recognition: 'Recognition', alumni: 'Alumni', research: 'Research' }

const visit = (changes) => router.get(route('admin.policies.compliance'), { ...props.filters, ...changes }, { preserveState: true, preserveScroll: true, replace: true })

const search = ref(props.filters.search)
let timer = null
watch(search, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => visit({ search: value }), 350)
})

const allowed = (row) => Object.entries(row.choices).filter(([, v]) => v).map(([k]) => PURPOSES[k] ?? k)
const fmt = (d) => (d ? new Date(d.replace(' ', 'T')).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—')
</script>

<template>
  <Head title="Who has agreed" />
  <AdminLayout title="Who has agreed">
    <div class="space-y-6">
      <AppPageHeader hero title="Who has agreed" subtitle="Active employees and enrolled students, with their optional choices."
        :breadcrumb="[{ label: 'Privacy & Terms', href: route('admin.policies.index') }, { label: 'Who has agreed' }]">
        <template #actions>
          <AppButton as="a" variant="secondary" :href="route('admin.policies.export', { audience: filters.audience })"><ArrowDownTrayIcon class="h-4 w-4" /> Export CSV</AppButton>
        </template>
      </AppPageHeader>

      <p v-if="!anythingPublished" class="rounded-xl bg-indigo-50 px-4 py-3 text-sm text-indigo-900 ring-1 ring-indigo-100">
        Nothing is published yet, so nobody has been asked.
      </p>

      <div class="grid grid-cols-3 gap-3">
        <button v-for="s in STATUSES" :key="s.key" type="button" :aria-pressed="filters.status === s.key" @click="visit({ status: s.key, page: 1 })"
          class="rounded-xl bg-white p-4 text-left shadow-sm transition-shadow hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          :class="filters.status === s.key ? 'ring-2 ring-indigo-500' : 'ring-1 ring-slate-200/70'">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ s.label }}</p>
          <p class="mt-1 font-heading text-2xl font-semibold tabular-nums text-slate-900">{{ totals[s.key] }}</p>
        </button>
      </div>

      <AppCard :padded="false">
        <div class="flex flex-col gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-center sm:justify-between">
          <div class="flex gap-1 rounded-lg bg-slate-100 p-1">
            <button v-for="a in AUDIENCES" :key="a.key" type="button" @click="visit({ audience: a.key, page: 1 })"
              class="flex-1 rounded-md px-4 py-1.5 text-sm font-medium transition-colors"
              :class="filters.audience === a.key ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'">{{ a.label }}</button>
          </div>
          <label class="relative block sm:w-72">
            <span class="sr-only">Search by name</span>
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
            <input v-model="search" type="search" placeholder="Search name or ID"
              class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
        </div>

        <ul v-if="people.data.length" class="divide-y divide-slate-100">
          <li v-for="p in people.data" :key="p.identifier" class="grid gap-1.5 px-5 py-3.5 sm:grid-cols-[minmax(0,1fr)_7rem_7rem_minmax(0,14rem)] sm:items-center sm:gap-4">
            <div class="min-w-0">
              <p class="truncate text-sm font-medium text-slate-800">{{ p.name }}</p>
              <p class="truncate text-xs text-slate-500">{{ p.identifier }}<span v-if="p.minor"> · under 18</span></p>
            </div>
            <div><AppBadge :color="p.done ? 'green' : 'amber'">{{ p.done ? 'Accepted' : 'Not yet' }}</AppBadge></div>
            <p class="text-xs tabular-nums text-slate-500">{{ fmt(p.accepted_at) }}</p>
            <div class="flex flex-wrap gap-1">
              <AppBadge v-for="c in allowed(p)" :key="c" color="indigo">{{ c }}</AppBadge>
            </div>
          </li>
        </ul>
        <EmptyState v-else :icon="UserGroupIcon" title="No one to show" subtitle="Try a different filter or search." />

        <div v-if="people.last_page > 1" class="px-5 pb-3">
          <PaginationControl :links="people.links" :total="people.total" :from="people.from" :to="people.to" :per-page="people.per_page" />
        </div>
      </AppCard>
    </div>
  </AdminLayout>
</template>
