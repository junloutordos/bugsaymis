<template>
  <Head title="Error Reports" />
  <AdminLayout title="Error Reports">
    <div class="space-y-6">

      <AppPageHeader title="Error Reports" subtitle="Review and resolve user-reported system errors">
        <template #actions>
          <a :href="exportUrl('csv')" class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-4 w-4" /> CSV
          </a>
          <a :href="exportUrl('xlsx')" class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-4 w-4" /> Excel
          </a>
          <a :href="printLogUrl" target="_blank" rel="noopener"
            class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            <PrinterIcon class="h-4 w-4" /> Print
          </a>
          <a :href="route('error-reports.dashboard')"
            class="text-xs font-medium text-indigo-600 hover:underline">
            View Dashboard →
          </a>
        </template>
      </AppPageHeader>

      <!-- Bugs vs help requests -->
      <div class="flex gap-1 border-b border-slate-200" role="tablist" aria-label="Report type">
        <button v-for="t in kindTabs" :key="t.id" type="button" role="tab" :aria-selected="kind === t.id"
          class="-mb-px flex min-h-[40px] items-center gap-2 border-b-2 px-4 text-sm font-medium transition-colors"
          :class="kind === t.id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
          @click="setKind(t.id)">
          {{ t.label }}
          <span v-if="kindCounts[t.id]" class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">{{ kindCounts[t.id] }}</span>
        </button>
      </div>

      <!-- Stat cards -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <AppCard :padded="false">
          <div class="px-4 py-3 flex items-center gap-3">
            <div class="h-9 w-9 rounded-full bg-danger-50 flex items-center justify-center shrink-0">
              <BugAntIcon class="h-5 w-5 text-danger-500" />
            </div>
            <div>
              <p class="text-2xl font-bold text-danger-600">{{ counts.open }}</p>
              <p class="text-xs text-slate-500">Open</p>
            </div>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3 flex items-center gap-3">
            <div class="h-9 w-9 rounded-full bg-warning-50 flex items-center justify-center shrink-0">
              <ArrowPathIcon class="h-5 w-5 text-warning-500" />
            </div>
            <div>
              <p class="text-2xl font-bold text-warning-600">{{ counts.in_progress }}</p>
              <p class="text-xs text-slate-500">In Progress</p>
            </div>
          </div>
        </AppCard>
        <AppCard :padded="false">
          <div class="px-4 py-3 flex items-center gap-3">
            <div class="h-9 w-9 rounded-full bg-success-50 flex items-center justify-center shrink-0">
              <CheckCircleIcon class="h-5 w-5 text-success-500" />
            </div>
            <div>
              <p class="text-2xl font-bold text-success-600">{{ counts.resolved }}</p>
              <p class="text-xs text-slate-500">Resolved</p>
            </div>
          </div>
        </AppCard>
      </div>

      <!-- Filters -->
      <AppFilterBar :active-count="activeCount" :result-label="`${reports.total} report${reports.total === 1 ? '' : 's'}`">
        <template #search>
          <SearchInput v-model="filters.search" placeholder="Search no., title, description, reporter…" @search="applyFilters" />
        </template>

        <select v-model="filters.status" :class="SELECT" aria-label="Status" @change="applyFilters">
          <option value="">All statuses</option>
          <option value="open">Open</option>
          <option value="in_progress">In Progress</option>
          <option value="resolved">Resolved</option>
        </select>
        <select v-model="filters.priority" :class="SELECT" aria-label="Priority" @change="applyFilters">
          <option value="">All priorities</option>
          <option value="critical">Critical</option>
          <option value="high">High</option>
          <option value="medium">Medium</option>
          <option value="low">Low</option>
        </select>
        <select v-model="filters.evidence" :class="SELECT" aria-label="Evidence" @change="applyFilters">
          <option value="">Any evidence</option>
          <option value="server_confirmed">Verified</option>
          <option value="client_captured">Captured</option>
          <option value="user_described">Described</option>
        </select>
        <select v-model="filters.assignee" :class="SELECT" aria-label="Assignee" @change="applyFilters">
          <option value="">Anyone</option>
          <option value="unassigned">Unassigned</option>
          <option v-for="m in misList" :key="m.id" :value="String(m.id)">{{ m.name }}</option>
        </select>
        <select v-if="classifications.length" v-model="filters.classification" :class="SELECT" aria-label="Classification" @change="applyFilters">
          <option value="">Any classification</option>
          <option v-for="c in classifications" :key="c" :value="c">{{ classLabel(c) }}</option>
        </select>
        <label class="flex items-center gap-1.5 text-xs text-slate-500">From
          <input v-model="filters.date_from" type="date" :class="SELECT" @change="applyFilters" />
        </label>
        <label class="flex items-center gap-1.5 text-xs text-slate-500">To
          <input v-model="filters.date_to" type="date" :class="SELECT" @change="applyFilters" />
        </label>

        <template #actions>
          <AppButton v-if="anyFilter" size="sm" variant="secondary" @click="clearAll"><XMarkIcon class="mr-1 h-4 w-4" />Clear</AppButton>
        </template>
      </AppFilterBar>

      <!-- Flash -->
      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>

      <AppTable :is-empty="reports.data.length === 0" :skeleton-cols="9">
        <template #head>
          <th class="w-8 px-2 py-3"><span class="sr-only">Details</span></th>
          <SortableTh label="Report" field="report_no" :sort="filters.sort" :dir="filters.dir" @sort="setSort" />
          <SortableTh label="Title" field="title" :sort="filters.sort" :dir="filters.dir" @sort="setSort" />
          <th :class="TH">Reporter</th>
          <SortableTh label="Priority" field="priority" :sort="filters.sort" :dir="filters.dir" @sort="setSort" />
          <SortableTh label="Status" field="status" :sort="filters.sort" :dir="filters.dir" @sort="setSort" />
          <th :class="TH">Evidence</th>
          <th :class="TH">Assigned to</th>
          <SortableTh label="Filed" field="created_at" :sort="filters.sort" :dir="filters.dir" @sort="setSort" />
        </template>

        <template v-for="r in reports.data" :key="r.id">
          <tr :class="TR_CLICK" @click="toggle(r.id)">
            <td class="px-2 py-3">
              <button type="button" class="rounded p-1 text-slate-400 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                :aria-expanded="expanded === r.id" :aria-label="`Details for ${r.report_no}`" @click.stop="toggle(r.id)">
                <ChevronDownIcon class="h-4 w-4 transition-transform" :class="expanded === r.id ? 'rotate-180' : ''" />
              </button>
            </td>
            <td :class="TD_MONO + ' whitespace-nowrap'">{{ r.report_no }}</td>
            <td :class="TD + ' max-w-xs'">
              <span class="flex items-center gap-1.5">
                <span class="truncate font-medium text-slate-800">{{ r.title }}</span>
                <CameraIcon v-if="r.has_screenshot" class="h-3.5 w-3.5 shrink-0 text-slate-400" title="Has screenshot" />
                <AppBadge v-if="r.affected_count > 1" color="indigo">{{ r.affected_count }}</AppBadge>
              </span>
              <span v-if="r.classification" class="text-xs text-slate-400">{{ classLabel(r.classification) }}</span>
            </td>
            <td :class="TD_MUTED">{{ r.reporter?.name ?? '—' }}<span v-if="r.reporter?.position" class="block text-slate-400">{{ r.reporter.position }}</span></td>
            <td :class="TD"><AppBadge :color="priorityBadge(r.priority)">{{ r.priority.toUpperCase() }}</AppBadge></td>
            <td :class="TD"><AppBadge :color="statusBadge(r.status)">{{ statusLabel(r.status) }}</AppBadge></td>
            <td :class="TD"><AppBadge v-if="evidenceBadge(r)" :color="evidenceBadge(r).color">{{ evidenceBadge(r).label }}</AppBadge><span v-else class="text-slate-300">—</span></td>
            <td :class="TD_MUTED">{{ r.assignee_name ?? 'Unassigned' }}</td>
            <td :class="TD_MUTED + ' whitespace-nowrap'">{{ formatDate(r.created_at) }}</td>
          </tr>
          <tr v-if="expanded === r.id" class="bg-white">
            <td colspan="9" class="p-0">
              <ReportDetail :r="r" :edit="edits[r.id]" :mis-list="misList" @save="saveEdit(r)" />
            </td>
          </tr>
        </template>

        <template #mobileCard>
          <div v-for="r in reports.data" :key="r.id">
            <button type="button" class="block w-full px-4 py-3 text-left" :aria-expanded="expanded === r.id" @click="toggle(r.id)">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono text-xs font-semibold text-slate-400">{{ r.report_no }}</span>
                <AppBadge :color="priorityBadge(r.priority)">{{ r.priority.toUpperCase() }}</AppBadge>
                <AppBadge :color="statusBadge(r.status)">{{ statusLabel(r.status) }}</AppBadge>
                <AppBadge v-if="evidenceBadge(r)" :color="evidenceBadge(r).color">{{ evidenceBadge(r).label }}</AppBadge>
              </div>
              <p class="mt-1 text-sm font-semibold text-slate-800">{{ r.title }}</p>
              <p class="mt-0.5 text-xs text-slate-500">{{ r.reporter?.name ?? '—' }} · {{ formatDate(r.created_at) }}<template v-if="r.assignee_name"> · {{ r.assignee_name }}</template></p>
            </button>
            <ReportDetail v-if="expanded === r.id" :r="r" :edit="edits[r.id]" :mis-list="misList" @save="saveEdit(r)" />
          </div>
        </template>

        <template #empty>
          <EmptyState :title="anyFilter ? 'No reports match these filters' : 'No reports found'" :icon="BugAntIcon" />
        </template>

        <template #footer>
          <PaginationControl v-if="reports.data.length"
            :links="reports.links" :current-page="reports.current_page"
            :total-pages="reports.last_page" :total="reports.total" :per-page="reports.per_page" :from="reports.from" :to="reports.to" :page-sizes="[10, 15, 25, 50, 100]" />
        </template>
      </AppTable>

    </div>
  </AdminLayout>
</template>

<script setup>
import SearchInput from '@/Components/SearchInput.vue'
import { computed, reactive, ref, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppCard from '@/Components/AppCard.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import AppTable from '@/Components/AppTable.vue'
import SortableTh from '@/Components/SortableTh.vue'
import ReportDetail from './ReportDetail.vue'
import { useTableQuery } from '@/Composables/useTableQuery'
import { TH, TD, TD_MUTED, TD_MONO, TR_CLICK } from '@/Composables/useTableClasses'
import {
  BugAntIcon, CheckCircleIcon, ArrowPathIcon, ChevronDownIcon,
  CameraIcon, ArrowDownTrayIcon, PrinterIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  reports:  { type: Object, default: () => ({ data: [] }) },
  misList:  { type: Array,  default: () => [] },
  classifications: { type: Array, default: () => [] },
  filters:  { type: Object, default: () => ({}) },
  counts:   { type: Object, default: () => ({}) },
  kindCounts: { type: Object, default: () => ({}) },
})

const FILTER_KEYS = ['status', 'priority', 'search', 'evidence', 'assignee', 'classification', 'date_from', 'date_to']
const kind = ref(props.filters.kind ?? 'bug')
const { filters, apply, setSort, reset, url } = useTableQuery(
  'error-reports.index',
  Object.fromEntries([...FILTER_KEYS, 'sort', 'dir'].map((k) => [k, props.filters[k] ?? ''])),
  () => ({ kind: kind.value }),
)
const SELECT = 'rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
const activeCount = computed(() => FILTER_KEYS.filter((k) => k !== 'search' && filters[k] !== '').length)
const anyFilter = computed(() => FILTER_KEYS.some((k) => filters[k] !== ''))
const clearAll = () => reset(FILTER_KEYS)

const kindTabs = [
  { id: 'bug', label: 'Bugs' },
  { id: 'help_request', label: 'Help requests' },
]

function setKind(id) {
  if (kind.value === id) return
  kind.value = id
  applyFilters()
}

function evidenceBadge(r) {
  return {
    server_confirmed: { label: 'Verified', color: 'green' },
    client_captured:  { label: 'Captured', color: 'blue' },
    user_described:   { label: 'Described', color: 'slate' },
  }[r.evidence_level] ?? null
}

function classLabel(c) {
  return String(c).replace(/_/g, ' ').replace(/^./, (x) => x.toUpperCase())
}

function applyFilters() { apply() }

const exportUrl = (format) => url('error-reports.export', { format })
const printLogUrl = computed(() => url('error-reports.print.log'))

// Expanded row
const expanded = ref(null)
function toggle(id) {
  expanded.value = expanded.value === id ? null : id
}

// Per-report edit state (initialized from props)
const edits = reactive({})
// Rebuilt whenever the list changes: tab/filter/page switches keep this component
// mounted (preserveState), so one-time init left new report IDs without an entry.
function syncEdits() {
  props.reports.data.forEach(r => {
    edits[r.id] = {
      status:       r.status,
      priority:     r.priority,
      assigned_to:  r.assigned_to ?? null,
      action_taken: r.action_taken ?? '',
    }
  })
}
syncEdits()
watch(() => props.reports.data, () => {
  syncEdits()
  expanded.value = null
})

function saveEdit(r) {
  useForm(edits[r.id]).put(route('error-reports.update', r.id), {
    preserveScroll: true,
    onSuccess: () => { expanded.value = null },
  })
}

function statusLabel(s) {
  return { open: 'Open', in_progress: 'In Progress', resolved: 'Resolved' }[s] ?? s
}

function statusBadge(s) {
  return {
    open:        'red',
    in_progress: 'amber',
    resolved:    'green',
  }[s] ?? 'slate'
}

function priorityBadge(p) {
  return {
    critical: 'red',
    high:     'red',
    medium:   'amber',
    low:      'slate',
  }[p] ?? 'slate'
}

function formatDate(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
}
</script>
