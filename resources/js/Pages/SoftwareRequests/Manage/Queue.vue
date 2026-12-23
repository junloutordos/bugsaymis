<script setup>
import { computed, ref } from 'vue'
import axios from 'axios'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppButton from '@/Components/AppButton.vue'
import SearchInput from '@/Components/SearchInput.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import QueueStatusBadge from '@/Components/SoftwareRequests/QueueStatusBadge.vue'
import SortButton from '@/Components/SoftwareRequests/SortButton.vue'
import { TYPE_META, URGENCY_META, STATUS_META, formatDate } from '@/Components/SoftwareRequests/meta'
import { useTableQuery } from '@/Composables/useTableQuery'
import { TH, TH_END, TD, TD_MUTED, TR_CLICK } from '@/Composables/useTableClasses'
import { confirmDelete, errorMessage, notifyError, notifySuccess } from '@/Composables/useConfirm'
import { InboxIcon, ArrowDownTrayIcon, PrinterIcon, XMarkIcon, ChevronDownIcon, AdjustmentsHorizontalIcon } from '@heroicons/vue/24/outline'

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

// The cards are the queues; each row badge uses the same words.
const CARDS = [
  { key: 'review', label: 'Needs review', dot: 'bg-indigo-500' },
  { key: 'needs_info', label: 'Waiting on requester', dot: 'bg-amber-500' },
  { key: 'approved', label: 'Approved', dot: 'bg-emerald-500' },
  { key: 'in_development', label: 'In development', dot: 'bg-sky-500' },
  { key: 'closed', label: 'Closed', dot: 'bg-slate-400' },
  { key: 'all', label: 'All requests', dot: 'bg-slate-300' },
]

const active = computed(() => FILTER_KEYS.filter((k) => k !== 'search' && filters[k] !== '').length)
const anyFilter = computed(() => FILTER_KEYS.some((k) => filters[k] !== ''))

const RISK = { low: 'bg-slate-300', medium: 'bg-amber-500', high: 'bg-red-500' }
const EFFORT = { S: 'Small', M: 'Medium', L: 'Large' }
const statusOptions = Object.entries(STATUS_META).map(([value, m]) => ({ value, label: m.label }))

function go(key) { router.get(route('software-requests.manage.queue'), { ...q.params(), tab: key }, { preserveState: false }) }
// Filters kept behind "More filters" open by themselves when one of them is in use.
const MORE_KEYS = ['status', 'triage_status', 'risk', 'effort', 'division', 'date_from', 'date_to']
const moreCount = computed(() => MORE_KEYS.filter((k) => filters[k] !== '').length)
const showMore = ref(moreCount.value > 0)
const exportOpen = ref(false)

async function remove(r) {
  const ok = await confirmDelete(
    `${r.request_no}: "${r.title}" will be removed from the queue and from ${r.requester ?? 'the requester'}'s list.`,
    { title: 'Delete this request?' },
  )
  if (!ok) return

  try {
    await axios.delete(route('software-requests.manage.destroy', r.id))
  } catch (e) {
    notifyError(errorMessage(e), 'Not deleted')
    return
  }
  notifySuccess(`${r.request_no} deleted`)

  // Deleting the only row on a later page would leave an empty one behind.
  const { current_page: page, data } = props.requests
  if (data.length === 1 && page > 1) q.apply({ page: page - 1 })
  else router.reload({ preserveScroll: true })
}

function clearAll() { q.reset(FILTER_KEYS) }
function open(r) { router.visit(route('software-requests.manage.review', r.id)) }

const exportUrl = (format) => q.url('software-requests.manage.export', { format })
const printUrl = computed(() => q.url('software-requests.manage.print'))

const SELECT = 'rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
</script>

<template>
  <Head title="Software Request Queue" />
  <AdminLayout title="Software Request Queue">
    <div class="space-y-5">
      <AppPageHeader title="Software Request Queue" subtitle="Review the analysis, edit the plan, and decide what gets built.">
        <template #actions>
          <div class="relative" @keydown.esc="exportOpen = false">
            <AppButton size="sm" variant="secondary" :aria-expanded="exportOpen" @click="exportOpen = !exportOpen">
              <ArrowDownTrayIcon class="mr-1 h-4 w-4" />Export<ChevronDownIcon class="ml-1 h-4 w-4" />
            </AppButton>
            <template v-if="exportOpen">
              <div class="fixed inset-0 z-10" @click="exportOpen = false" />
              <div class="absolute right-0 z-20 mt-1.5 w-36 overflow-hidden rounded-lg bg-white py-1 shadow-lg ring-1 ring-slate-200">
                <a :href="exportUrl('xlsx')" class="block px-3 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="exportOpen = false">Excel</a>
                <a :href="exportUrl('csv')" class="block px-3 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="exportOpen = false">CSV</a>
              </div>
            </template>
          </div>
          <a :href="printUrl" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">
            <PrinterIcon class="h-4 w-4" /> Print
          </a>
        </template>
      </AppPageHeader>

      <nav aria-label="Queues" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <button v-for="c in CARDS" :key="c.key" type="button" :aria-current="tab === c.key ? 'page' : undefined"
          class="rounded-xl bg-white px-4 py-3 text-left shadow-sm ring-1 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          :class="tab === c.key ? 'ring-2 ring-indigo-600' : 'ring-slate-200/70 hover:ring-indigo-300'"
          @click="go(c.key)">
          <span class="block font-heading text-2xl font-semibold tabular-nums" :class="tab === c.key ? 'text-indigo-700' : 'text-slate-900'">{{ counts[c.key] }}</span>
          <span class="mt-0.5 flex items-center gap-1.5 text-xs font-medium text-slate-600">
            <span class="h-2 w-2 shrink-0 rounded-full" :class="c.dot" aria-hidden="true" />{{ c.label }}
          </span>
        </button>
      </nav>

      <AppFilterBar class="!mb-0" :active-count="active" :result-label="`${requests.total} request${requests.total === 1 ? '' : 's'}`">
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
        <button type="button" class="hidden items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-50 sm:inline-flex" :aria-expanded="showMore" @click="showMore = !showMore">
          <AdjustmentsHorizontalIcon class="h-4 w-4" />{{ showMore ? 'Fewer filters' : 'More filters' }}
          <span v-if="moreCount" class="rounded-full bg-indigo-600 px-1.5 text-[11px] font-semibold text-white">{{ moreCount }}</span>
        </button>

        <!-- Always listed in the phone filter sheet; on desktop only when opened -->
        <div class="contents" :class="showMore ? '' : 'sm:!hidden'">
          <span class="hidden h-0 basis-full sm:block" aria-hidden="true" />
          <select v-if="tab === 'all' || ['review', 'closed'].includes(tab)" v-model="filters.status" :class="SELECT" aria-label="Stage" @change="q.apply()">
            <option value="">Any stage</option>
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
        </div>

        <template #actions>
          <AppButton v-if="anyFilter" size="sm" variant="secondary" @click="clearAll"><XMarkIcon class="mr-1 h-4 w-4" />Clear</AppButton>
        </template>
      </AppFilterBar>

      <AppTable :is-empty="!requests.data.length" :skeleton-cols="6">
        <template #head>
          <tr>
            <th :class="TH + ' w-full'">
              <span class="flex gap-3">
                <SortButton label="Request" field="title" :sort="sortField" :dir="sortDir" @sort="sortBy" />
                <SortButton label="No." field="request_no" :sort="sortField" :dir="sortDir" @sort="sortBy" />
                <SortButton label="Type" field="type" :sort="sortField" :dir="sortDir" @sort="sortBy" />
              </span>
            </th>
            <th :class="TH"><SortButton label="Requester" field="requester" :sort="sortField" :dir="sortDir" @sort="sortBy" /></th>
            <th :class="TH">
              <span class="flex gap-3">
                <SortButton label="Urgency" field="urgency" :sort="sortField" :dir="sortDir" @sort="sortBy" />
                <SortButton label="Effort" field="effort" :sort="sortField" :dir="sortDir" @sort="sortBy" />
                <SortButton label="Risk" field="risk" :sort="sortField" :dir="sortDir" @sort="sortBy" />
              </span>
            </th>
            <th :class="TH"><SortButton label="Status" field="status" :sort="sortField" :dir="sortDir" @sort="sortBy" /></th>
            <th :class="TH"><SortButton label="Filed" field="created_at" :sort="sortField" :dir="sortDir" @sort="sortBy" /></th>
            <th :class="TH_END">Actions</th>
          </tr>
        </template>

        <tr v-for="r in requests.data" :key="r.id" :class="TR_CLICK" @click="open(r)">
          <td :class="TD + ' w-full max-w-0'">
            <Link :href="route('software-requests.manage.review', r.id)" :title="r.title" class="line-clamp-2 font-semibold text-indigo-900 hover:underline" @click.stop>{{ r.title }}</Link>
            <p class="mt-0.5 truncate text-xs text-slate-500"><span class="font-mono">{{ r.request_no }}</span> · {{ TYPE_META[r.type]?.label }}</p>
          </td>
          <td :class="TD">
            <p class="max-w-[9.5rem] truncate">{{ r.requester }}</p>
            <p v-if="r.division" class="mt-0.5 max-w-[9.5rem] truncate text-xs text-slate-500" :title="r.division">{{ r.division }}</p>
          </td>
          <td :class="TD + ' whitespace-nowrap'">
            <p :class="r.urgency === 'high' ? 'font-semibold text-red-600' : ''">{{ URGENCY_META[r.urgency]?.label }}</p>
            <p class="mt-0.5 flex items-center gap-1.5 text-xs text-slate-500">
              <template v-if="['pending','running'].includes(r.triage_status) && !r.effort">Analysing…</template>
              <span v-else-if="r.triage_status === 'failed' && !r.effort" class="text-red-600">Analysis failed</span>
              <template v-else>
                <span v-if="r.effort">{{ EFFORT[r.effort] }}</span>
                <span v-if="r.effort && r.top_risk" aria-hidden="true">·</span>
                <span v-if="r.top_risk" class="inline-flex items-center gap-1"><span :class="['h-1.5 w-1.5 rounded-full', RISK[r.top_risk]]"></span>{{ r.top_risk }} risk</span>
                <span v-if="!r.effort && !r.top_risk">—</span>
              </template>
            </p>
          </td>
          <td :class="TD"><QueueStatusBadge :status="r.status" /></td>
          <td :class="TD_MUTED + ' whitespace-nowrap'">{{ formatDate(r.created_at) }}</td>
          <td :class="TD" @click.stop>
            <AppActionCell>
              <AppIconButton intent="view" :href="route('software-requests.manage.review', r.id)" />
              <AppIconButton intent="delete" :disabled="!r.deletable" :label="r.deletable ? 'Delete' : 'In development and released requests are kept'" @click="remove(r)" />
            </AppActionCell>
          </td>
        </tr>

        <template #mobileCard>
          <div class="divide-y divide-slate-100 sm:hidden">
            <div v-for="r in requests.data" :key="r.id" class="px-4 py-3">
              <Link :href="route('software-requests.manage.review', r.id)" class="block">
                <p class="text-xs text-slate-500">{{ r.request_no }} · {{ TYPE_META[r.type]?.label }}<template v-if="r.urgency === 'high'"> · <span class="font-semibold text-red-600">Urgent</span></template></p>
                <p class="mt-0.5 text-sm font-semibold text-indigo-900">{{ r.title }}</p>
                <p class="mt-0.5 text-xs text-slate-500">{{ r.requester }}<template v-if="r.division"> · {{ r.division }}</template> · {{ formatDate(r.created_at) }}</p>
              </Link>
              <div class="mt-2 flex items-center justify-between gap-2">
                <QueueStatusBadge :status="r.status" />
                <AppActionCell>
                  <AppIconButton intent="view" :href="route('software-requests.manage.review', r.id)" />
                  <AppIconButton v-if="r.deletable" intent="delete" @click="remove(r)" />
                </AppActionCell>
              </div>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState :icon="InboxIcon" :title="anyFilter ? 'No requests match these filters' : 'Nothing here'" :subtitle="anyFilter ? 'Try clearing a filter.' : 'New requests appear in Needs review once they are filed.'" />
        </template>

        <template #footer>
          <PaginationControl v-if="requests.data.length" :links="requests.links" :current-page="requests.current_page" :total-pages="requests.last_page" :total="requests.total" :per-page="requests.per_page" :from="requests.from" :to="requests.to" :page-sizes="[10, 15, 25, 50, 100]" />
        </template>
      </AppTable>
    </div>
  </AdminLayout>
</template>
