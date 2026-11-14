<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SearchInput from '@/Components/SearchInput.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import ViewAsPicker from '@/Components/Impersonation/ViewAsPicker.vue'
import SessionDrawer from '@/Components/Impersonation/SessionDrawer.vue'
import { ArrowDownTrayIcon, ChevronRightIcon, ClockIcon, EnvelopeIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sessions: { type: Array, default: () => [] },
  pagination: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  stats: { type: Object, default: () => ({}) },
  options: { type: Object, default: () => ({}) },
})

const f = reactive({
  q: props.filters.q || '',
  kind: props.filters.kind || '',
  admin_id: props.filters.admin_id ? String(props.filters.admin_id) : '',
  end_reason: props.filters.end_reason || '',
  from: props.filters.from || '',
  to: props.filters.to || '',
  per_page: String(props.filters.per_page || 25),
})

const kindOptions = [
  { value: '', label: 'Everyone' },
  { value: 'employee', label: 'Employees' },
  { value: 'student', label: 'Students' },
]

const params = () => {
  const p = {}
  if (f.q) p.q = f.q
  if (f.kind) p.kind = f.kind
  if (f.admin_id) p.admin_id = f.admin_id
  if (f.end_reason) p.end_reason = f.end_reason
  if (f.from) p.from = f.from
  if (f.to) p.to = f.to
  if (f.per_page !== '25') p.per_page = f.per_page
  return p
}
const apply = () => router.get(route('impersonate.index'), params(), { preserveState: true, preserveScroll: true, replace: true, only: ['sessions', 'pagination', 'filters', 'stats'] })
const goToPage = (p) => { const base = props.pagination.next ?? props.pagination.prev; if (!base) return; const u = new URL(base, window.location.origin); u.searchParams.set('page', String(p)); router.visit(u.pathname + u.search, { preserveState: true, preserveScroll: true }) }
watch(() => [f.kind, f.admin_id, f.end_reason, f.from, f.to, f.per_page], apply)

const isFiltered = computed(() => f.q || f.kind || f.admin_id || f.end_reason || f.from || f.to)
const activeCount = computed(() => [f.kind, f.admin_id, f.end_reason, f.from, f.to].filter(Boolean).length)
const clearAll = () => Object.assign(f, { q: '', kind: '', admin_id: '', end_reason: '', from: '', to: '' })
const exportUrl = computed(() => route('impersonate.export', params()))

const groups = computed(() => {
  const out = []
  for (const s of props.sessions) {
    const last = out[out.length - 1]
    if (last && last.day === s.day) last.items.push(s)
    else out.push({ day: s.day, items: [s] })
  }
  return out
})

const selected = ref(null)
const n = (v) => Number(v || 0).toLocaleString('en-PH')
const initials = (name) => String(name || '?').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/).slice(0, 2).map(w => w[0]?.toUpperCase()).join('') || '?'
const plural = (count, one, many) => `${n(count)} ${count === 1 ? one : many}`
const outcomeColor = (s) => (s.live ? 'amber' : s.status === 'timed_out' ? 'slate' : 'slate')
const activity = (s) => [
  s.actions ? plural(s.actions, 'change', 'changes') : null,
  s.rehearsals ? plural(s.rehearsals, 'rehearsal', 'rehearsals') : null,
  s.blocked ? `${n(s.blocked)} blocked` : null,
  s.mail_held ? plural(s.mail_held, 'email held', 'emails held') : null,
].filter(Boolean)

const rules = [
  { icon: ClockIcon, text: 'A session lasts up to 60 minutes and needs a reason.' },
  { icon: ShieldCheckIcon, text: 'Signing and PIN approvals run as a rehearsal. Nothing is signed.' },
  { icon: EnvelopeIcon, text: 'No email or push notification is sent from a session.' },
]
</script>

<template>
  <Head title="View as" />
  <AdminLayout title="View as">
    <AppPageHeader title="View as" subtitle="Open Atlas as another person to reproduce a problem. Every session is recorded here.">
      <template #actions>
        <a :href="exportUrl" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
          <ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" /> CSV
        </a>
      </template>
    </AppPageHeader>

    <!-- Start a session -->
    <section class="mb-5 grid grid-cols-[minmax(0,1fr)] gap-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6 lg:grid-cols-[minmax(0,1fr)_18rem] lg:gap-8" aria-labelledby="start-title">
      <div class="min-w-0">
        <h2 id="start-title" class="font-heading text-base font-semibold text-indigo-900">Start a session</h2>
        <p class="mb-4 mt-0.5 text-sm text-slate-500">Pick the person whose view you need.</p>
        <ViewAsPicker />
      </div>
      <ul class="space-y-3 self-start rounded-lg bg-slate-50 p-4 text-sm text-slate-600 lg:mt-0">
        <li v-for="r in rules" :key="r.text" class="flex items-start gap-2.5">
          <component :is="r.icon" class="mt-0.5 h-4 w-4 shrink-0 text-indigo-600" aria-hidden="true" />
          <span>{{ r.text }}</span>
        </li>
      </ul>
    </section>

    <!-- This month -->
    <dl class="mb-5 grid grid-cols-2 divide-slate-100 overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70 sm:grid-cols-4 sm:divide-x">
      <div v-for="(s, i) in [['Sessions this month', stats.sessions], ['People viewed', stats.people], ['Rehearsals', stats.rehearsals], ['Blocked actions', stats.blocked]]" :key="s[0]"
        :class="['px-5 py-4', i > 1 ? 'border-t border-slate-100 sm:border-t-0' : '', i % 2 === 1 ? 'border-l border-slate-100 sm:border-l-0' : '']">
        <dd class="font-heading text-2xl font-semibold tabular-nums text-slate-900">{{ n(s[1]) }}</dd>
        <dt class="mt-0.5 text-xs text-slate-500">{{ s[0] }}</dt>
      </div>
    </dl>

    <!-- Records -->
    <AppFilterBar :result-label="pagination.total !== undefined ? `${n(pagination.total)} sessions` : null" :active-count="activeCount">
      <template #search>
        <SearchInput v-model="f.q" class="sm:!max-w-none" placeholder="Name or reason…" @search="apply" />
      </template>
      <div class="hidden min-w-[220px] flex-1 sm:block">
        <span class="mb-1.5 block text-xs font-medium text-slate-600">Search</span>
        <SearchInput v-model="f.q" class="sm:!max-w-none" placeholder="Name or reason…" @search="apply" />
      </div>
      <div>
        <span class="mb-1.5 block text-xs font-medium text-slate-600">Viewed</span>
        <div class="inline-flex rounded-lg bg-slate-100 p-0.5" role="group" aria-label="Type of person">
          <button v-for="o in kindOptions" :key="o.value" type="button"
            :class="['rounded-md px-3 py-1.5 text-sm font-medium transition-colors', f.kind === o.value ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
            @click="f.kind = o.value">{{ o.label }}</button>
        </div>
      </div>
      <AppSelect v-model="f.admin_id" label="Started by" placeholder="Any administrator" class="w-48">
        <option v-for="a in options.admins" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
      </AppSelect>
      <AppSelect v-model="f.end_reason" label="How it ended" placeholder="Any" class="w-44">
        <option v-for="o in options.outcomes" :key="o.value" :value="o.value">{{ o.label }}</option>
      </AppSelect>
      <div>
        <label class="mb-1.5 block text-xs font-medium text-slate-600" for="ses-from">From</label>
        <input id="ses-from" v-model="f.from" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <div>
        <label class="mb-1.5 block text-xs font-medium text-slate-600" for="ses-to">To</label>
        <input id="ses-to" v-model="f.to" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <template #actions>
        <AppButton v-if="isFiltered" variant="secondary" size="sm" @click="clearAll">Clear</AppButton>
      </template>
    </AppFilterBar>

    <div v-if="!sessions.length" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <EmptyState
        :title="isFiltered ? 'No sessions found' : 'No sessions yet'"
        :subtitle="isFiltered ? 'Try a wider date range or clear the filters.' : 'Start one above. It will be recorded here with what was done in it.'"
      />
    </div>

    <div v-else class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <section v-for="g in groups" :key="g.day">
        <h3 class="sticky top-0 z-[1] border-b border-slate-100 bg-slate-50/90 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500 backdrop-blur">{{ g.day }}</h3>
        <ul class="divide-y divide-slate-100">
          <li v-for="s in g.items" :key="s.id">
            <button type="button" class="flex w-full items-start gap-3 px-4 py-3 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="selected = s">
              <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700" aria-hidden="true">{{ initials(s.target) }}</span>
              <span class="min-w-0 flex-1">
                <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                  <span class="text-sm font-semibold text-slate-900">{{ s.target }}</span>
                  <AppBadge v-if="s.kind === 'student'" color="slate">Student</AppBadge>
                  <AppBadge v-if="s.live" color="amber">Live</AppBadge>
                </span>
                <span class="mt-0.5 block truncate text-xs text-slate-500">
                  {{ [s.kind === 'student' ? null : s.roles.join(', '), `by ${s.admin}`].filter(Boolean).join(' · ') }}
                </span>
                <span class="mt-1 block truncate text-sm text-slate-600">{{ s.reason }}</span>
                <span v-if="activity(s).length" class="mt-1 block text-xs text-slate-500">{{ activity(s).join(' · ') }}</span>
              </span>
              <span class="hidden shrink-0 sm:block"><AppBadge v-if="!s.live" :color="outcomeColor(s)">{{ s.outcome }}</AppBadge></span>
              <span class="w-[4.5rem] shrink-0 text-right text-xs tabular-nums text-slate-400">
                {{ s.time }}<span class="block text-slate-500">{{ s.length }}</span>
              </span>
              <ChevronRightIcon class="mt-1 h-4 w-4 shrink-0 text-slate-300" aria-hidden="true" />
            </button>
          </li>
        </ul>
      </section>

      <PaginationControl :current-page="pagination.current" :total-pages="pagination.last" :total="pagination.total" :from="pagination.from" :to="pagination.to" :page-sizes="[10, 15, 25, 50, 100]" @page="goToPage" />
    </div>

    <SessionDrawer :session="selected" @close="selected = null" />
  </AdminLayout>
</template>
