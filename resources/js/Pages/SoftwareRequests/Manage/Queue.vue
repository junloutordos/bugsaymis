<script setup>
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppButton from '@/Components/AppButton.vue'
import SearchInput from '@/Components/SearchInput.vue'
import SortableTh from '@/Components/SortableTh.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StatusPill from '@/Components/SoftwareRequests/StatusPill.vue'
import { TYPE_META, URGENCY_META, STATUS_META, formatDate } from '@/Components/SoftwareRequests/meta'
import { useTableQuery } from '@/Composables/useTableQuery'
import { TH, TD, TD_MUTED, TR_CLICK } from '@/Composables/useTableClasses'
import { InboxIcon, ArrowDownTrayIcon, PrinterIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  tab: String,
  counts: Object,
  requests: Object, // Laravel paginator
  filters: { type: Object, default: () => ({}) },
  divisions: { type: Array, default: () => [] },
})

const FILTER_KEYS = ['search', 'type', 'urgency', 'status', 'triage_status', 'risk', 'effort', 'division', 'date_from', 'date_to']
const initial = Object.fromEntries([...FILTER_KEYS, 'sort', 'dir'].map((k) => [k, props.filters[k] ?? '']))
const q = useTableQuery('software-requests.manage.queue', initial, () => ({ tab: props.tab }))
const { filters } = q

// With no sort chosen the queue is newest first, so "Filed" shows as the active descending column.
// Its first click then flips to oldest first; arriving at it from another column starts newest first.
const sortField = computed(() => filters.sort || 'created_at')
const sortDir = computed(() => (filters.sort ? filters.dir : 'desc'))
const sortBy = (key) => {
  if (key === 'created_at' && filters.sort !== 'created_at') {
    filters.dir = filters.sort ? 'desc' : 'asc'
    filters.sort = 'created_at'
    q.apply()
    return
  }
  q.setSort(key)
}

const tabs = computed(() => [
  { key: 'review', label: `Needs review (${props.counts.review})` },
  { key: 'needs_info', label: `Waiting on requester (${props.counts.needs_info})` },
  { key: 'approved', label: `Approved (${props.counts.approved})` },
  { key: 'in_development', label: `In development (${props.counts.in_development})` },
  { key: 'closed', label: `Closed (${props.counts.closed})` },
  { key: 'all', label: `All (${props.counts.all})` },
])

const active = computed(() => FILTER_KEYS.filter((k) => k !== 'search' && filters[k] !== '').length)
const anyFilter = computed(() => FILTER_KEYS.some((k) => filters[k] !== ''))

const RISK = { low: 'bg-slate-300', medium: 'bg-amber-500', high: 'bg-red-500' }
const EFFORT = { S: 'Small', M: 'Medium', L: 'Large' }
const statusOptions = Object.entries(STATUS_META).map(([value, m]) => ({ value, label: m.label }))

function go(key) { router.get(route('software-requests.manage.queue'), { ...q.params(), tab: key }, { preserveState: false }) }
function clearAll() { q.reset(FILTER_KEYS) }
function open(r) { router.visit(route('software-requests.manage.review', r.id)) }

const exportUrl = (format) => q.url('software-requests.manage.export', { format })
const printUrl = computed(() => q.url('software-requests.manage.print'))

const SELECT = 'rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
</script>

<template>
  <Head title="Software Request Queue" />
  <AdminLayout title="Software Request Queue">
    <div class="space-y-6">
      <AppPageHeader title="Software Request Queue" subtitle="Review the analysis, edit the plan, and decide what gets built.">
        <template #actions>
          <a :href="exportUrl('csv')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-4 w-4" /> CSV
          </a>
          <a :href="exportUrl('xlsx')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-4 w-4" /> Excel
          </a>
          <a :href="printUrl" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">
            <PrinterIcon class="h-4 w-4" /> Print
          </a>
        </template>
      </AppPageHeader>

      <AppTabs :tabs="tabs" :model-value="tab" @update:model-value="go">
        <AppFilterBar :active-count="active" :result-label="`${requests.total} request${requests.total === 1 ? '' : 's'}`">
          <template #search>
            <SearchInput v-model="filters.search" placeholder="Search no., title, requester…" @search="q.apply()" />
          </template>

          <select v-model="filters.type" :class="SELECT" aria-label="Type" @change="q.apply()">
            <option value="">All types</option>
            <option v-for="(m, k) in TYPE_META" :key="k" :value="k">{{ m.label }}</option>
          </select>
          <select v-model="filters.urgency" :class="SELECT" aria-label="Urgency" @change="q.apply()">
            <option value="">Any urgency</option>
            <option v-for="(m, k) in URGENCY_META" :key="k" :value="k">{{ m.label }}</option>
          </select>
          <select v-if="tab === 'all' || ['review', 'closed'].includes(tab)" v-model="filters.status" :class="SELECT" aria-label="Status" @change="q.apply()">
            <option value="">Any status</option>
            <option v-for="s in statusOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
          </select>
          <select v-model="filters.effort" :class="SELECT" aria-label="Effort" @change="q.apply()">
            <option value="">Any effort</option>
            <option v-for="(l, k) in EFFORT" :key="k" :value="k">{{ l }}</option>
          </select>
          <select v-model="filters.risk" :class="SELECT" aria-label="Risk" @change="q.apply()">
            <option value="">Any risk</option>
            <option value="high">High risk</option>
            <option value="medium">Medium risk</option>
            <option value="low">Low risk</option>
            <option value="none">No risk noted</option>
          </select>
          <select v-model="filters.triage_status" :class="SELECT" aria-label="Analysis" @change="q.apply()">
            <option value="">Any analysis state</option>
            <option value="pending">Pending</option>
            <option value="running">Running</option>
            <option value="done">Done</option>
            <option value="failed">Failed</option>
          </select>
          <select v-model="filters.division" :class="SELECT" aria-label="Division" @change="q.apply()">
            <option value="">All divisions</option>
            <option v-for="d in divisions" :key="d.id" :value="String(d.id)">{{ d.name }}</option>
          </select>
          <label class="flex items-center gap-1.5 text-xs text-slate-500">From
            <input v-model="filters.date_from" type="date" :class="SELECT" @change="q.apply()" />
          </label>
          <label class="flex items-center gap-1.5 text-xs text-slate-500">To
            <input v-model="filters.date_to" type="date" :class="SELECT" @change="q.apply()" />
          </label>

          <template #actions>
            <AppButton v-if="anyFilter" size="sm" variant="secondary" @click="clearAll"><XMarkIcon class="mr-1 h-4 w-4" />Clear</AppButton>
          </template>
        </AppFilterBar>

        <AppTable :is-empty="!requests.data.length" :skeleton-cols="9">
          <template #head>
            <SortableTh label="No." field="request_no" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Title" field="title" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Type" field="type" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Requester" field="requester" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Urgency" field="urgency" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Effort" field="effort" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Risk" field="risk" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Status" field="status" :sort="sortField" :dir="sortDir" @sort="sortBy" />
            <SortableTh label="Filed" field="created_at" :sort="sortField" :dir="sortDir" @sort="sortBy" />
          </template>

          <tr v-for="r in requests.data" :key="r.id" :class="TR_CLICK" @click="open(r)">
            <td :class="TD + ' font-mono text-xs whitespace-nowrap'">{{ r.request_no }}</td>
            <td :class="TD + ' max-w-xs'">
              <Link :href="route('software-requests.manage.review', r.id)" class="block truncate font-semibold text-indigo-900 hover:underline" @click.stop>{{ r.title }}</Link>
            </td>
            <td :class="TD_MUTED">{{ TYPE_META[r.type]?.label }}</td>
            <td :class="TD_MUTED">{{ r.requester }}<span v-if="r.division" class="block text-slate-400">{{ r.division }}</span></td>
            <td :class="TD_MUTED"><span :class="r.urgency === 'high' ? 'font-medium text-red-600' : ''">{{ URGENCY_META[r.urgency]?.label }}</span></td>
            <td :class="TD_MUTED">
              <span v-if="['pending','running'].includes(r.triage_status) && !r.effort" class="text-slate-400">Analysing…</span>
              <span v-else-if="r.triage_status === 'failed' && !r.effort" class="text-red-600">Failed</span>
              <AppBadge v-else-if="r.effort" color="slate">{{ EFFORT[r.effort] }}</AppBadge>
              <span v-else>—</span>
            </td>
            <td :class="TD_MUTED">
              <span v-if="r.top_risk" class="inline-flex items-center gap-1.5"><span :class="['h-2 w-2 rounded-full', RISK[r.top_risk]]"></span>{{ r.top_risk }}</span>
              <span v-else>—</span>
            </td>
            <td :class="TD"><StatusPill :status="r.status" /></td>
            <td :class="TD_MUTED + ' whitespace-nowrap'">{{ formatDate(r.created_at) }}</td>
          </tr>

          <template #mobileCard>
            <div class="divide-y divide-slate-100 sm:hidden">
              <Link v-for="r in requests.data" :key="r.id" :href="route('software-requests.manage.review', r.id)" class="block px-4 py-3">
                <p class="text-xs text-slate-400">{{ r.request_no }} · {{ TYPE_META[r.type]?.label }}<template v-if="r.urgency === 'high'"> · <span class="font-medium text-red-600">Urgent</span></template></p>
                <p class="mt-0.5 text-sm font-semibold text-indigo-900">{{ r.title }}</p>
                <p class="mt-0.5 text-xs text-slate-500">{{ r.requester }}<template v-if="r.division"> · {{ r.division }}</template> · {{ formatDate(r.created_at) }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                  <AppBadge v-if="r.effort" color="slate">{{ EFFORT[r.effort] }}</AppBadge>
                  <span v-if="r.top_risk" class="inline-flex items-center gap-1.5 text-xs text-slate-500"><span :class="['h-2 w-2 rounded-full', RISK[r.top_risk]]"></span>{{ r.top_risk }} risk</span>
                  <StatusPill :status="r.status" />
                </div>
              </Link>
            </div>
          </template>

          <template #empty>
            <EmptyState :icon="InboxIcon" :title="anyFilter ? 'No requests match these filters' : 'Nothing here'" :subtitle="anyFilter ? 'Try clearing a filter.' : 'New requests appear in Needs review once they are filed.'" />
          </template>

          <template #footer>
            <PaginationControl v-if="requests.data.length" :links="requests.links" :current-page="requests.current_page" :total-pages="requests.last_page" :total="requests.total" :per-page="requests.per_page" :from="requests.from" :to="requests.to" :page-sizes="[10, 15, 25, 50, 100]" />
          </template>
        </AppTable>
      </AppTabs>
    </div>
  </AdminLayout>
</template>
