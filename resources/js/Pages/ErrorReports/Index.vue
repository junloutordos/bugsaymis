<template>
  <Head title="Error Reports" />
  <AdminLayout title="Error Reports">
    <div class="space-y-6">

      <AppPageHeader title="Error Reports" subtitle="Review and resolve user-reported system errors">
        <template #actions>
          <a :href="printLogUrl" target="_blank" rel="noopener"
            class="text-xs font-medium text-slate-500 hover:text-slate-700 border border-slate-200 rounded-lg px-3 py-1.5 hover:bg-slate-50">
            Print Log
          </a>
          <a :href="route('error-reports.dashboard')"
            class="text-xs font-medium text-indigo-600 hover:underline">
            View Dashboard →
          </a>
        </template>
      </AppPageHeader>

      <!-- Bugs vs help requests -->
      <div class="flex gap-1 border-b border-slate-200" role="tablist" aria-label="Report type">
        <button v-for="t in kindTabs" :key="t.id" type="button" role="tab" :aria-selected="filters.kind === t.id"
          class="-mb-px flex min-h-[40px] items-center gap-2 border-b-2 px-4 text-sm font-medium transition-colors"
          :class="filters.kind === t.id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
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
      <AppFilterBar>
        <select v-model="filters.status" @change="applyFilters"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option value="">All Statuses</option>
          <option value="open">Open</option>
          <option value="in_progress">In Progress</option>
          <option value="resolved">Resolved</option>
        </select>
        <select v-model="filters.priority" @change="applyFilters"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option value="">All Priorities</option>
          <option value="critical">Critical</option>
          <option value="high">High</option>
          <option value="medium">Medium</option>
          <option value="low">Low</option>
        </select>
        <SearchInput v-model="filters.search" placeholder="Search reports…" @search="applyFilters" />

        <template #actions>
          <AppButton size="sm" @click="applyFilters">Filter</AppButton>
        </template>
      </AppFilterBar>

      <!-- Flash -->
      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>

      <!-- Empty -->
      <AppCard v-if="reports.data.length === 0">
        <EmptyState title="No reports found" :icon="BugAntIcon" />
      </AppCard>

      <!-- Reports list -->
      <div v-else class="space-y-3">
        <AppCard v-for="r in reports.data" :key="r.id" :padded="false" class="overflow-hidden">

          <!-- Report header row -->
          <div class="px-5 py-4 flex flex-col sm:flex-row sm:items-start gap-3 cursor-pointer"
            @click="toggle(r.id)">
            <div class="flex-1 min-w-0">
              <div class="flex items-center gap-2 flex-wrap">
                <span class="font-mono text-xs font-semibold text-slate-400">{{ r.report_no }}</span>
                <AppBadge :color="priorityBadge(r.priority)">{{ r.priority.toUpperCase() }}</AppBadge>
                <AppBadge :color="statusBadge(r.status)">{{ statusLabel(r.status) }}</AppBadge>
                <AppBadge v-if="evidenceBadge(r)" :color="evidenceBadge(r).color">{{ evidenceBadge(r).label }}</AppBadge>
                <AppBadge v-if="r.affected_count > 1" color="indigo">{{ r.affected_count }} affected</AppBadge>
                <AppBadge v-if="r.classification" color="slate">{{ classLabel(r.classification) }}</AppBadge>
                <CameraIcon v-if="r.has_screenshot" class="h-3.5 w-3.5 text-slate-400" title="Has screenshot" />
              </div>
              <p class="text-sm font-semibold text-slate-800 mt-1 truncate">{{ r.title }}</p>
              <p class="text-xs text-slate-500 mt-0.5">
                {{ r.reporter?.name ?? '—' }}
                <span v-if="r.reporter?.position" class="text-slate-400"> · {{ r.reporter.position }}</span>
                · {{ formatDate(r.created_at) }}
              </p>
            </div>
            <ChevronDownIcon class="h-4 w-4 text-slate-400 shrink-0 mt-1 transition-transform"
              :class="expanded === r.id ? 'rotate-180' : ''" />
          </div>

          <!-- Expanded detail + edit panel -->
          <div v-if="expanded === r.id" class="border-t border-slate-100">

            <!-- Description + screenshot -->
            <div class="px-5 py-4 space-y-3">
              <div>
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1.5">Description</p>
                <p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.description }}</p>
              </div>
              <div v-if="r.page_url" class="text-xs text-slate-400">
                <span class="font-semibold text-slate-500">Page:</span>
                <a :href="r.page_url" target="_blank" class="text-indigo-500 hover:underline ml-1 break-all">{{ r.page_url }}</a>
              </div>
              <div v-if="r.browser_info?.error" class="text-xs text-slate-400">
                <span class="font-semibold text-slate-500">Error:</span>
                <span class="ml-1 text-slate-600">
                  {{ [r.browser_info.error.status, r.browser_info.error.code, r.browser_info.error.reference].filter(Boolean).join(' · ') }}
                </span>
                <span v-if="r.browser_info.error.message" class="ml-1">— {{ r.browser_info.error.message }}</span>
              </div>
              <div v-if="r.browser_info" class="text-xs text-slate-400">
                <span class="font-semibold text-slate-500">Browser:</span>
                {{ r.browser_info.browser }} on {{ r.browser_info.os }}
                <span v-if="r.browser_info.viewport" class="ml-1">({{ r.browser_info.viewport }})</span>
              </div>
              <div v-if="r.has_screenshot">
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1.5">Screenshot</p>
                <img :src="r.screenshot_url" alt="Error screenshot"
                  class="rounded-lg border border-slate-200 max-h-72 object-contain bg-slate-50 w-full" />
              </div>
            </div>

            <!-- AI analysis (read-only; the model proposes, MIS decides) -->
            <div v-if="r.triage_status" class="border-t border-slate-100 px-5 py-4 space-y-3">
              <div class="flex items-center gap-2">
                <SparklesIcon class="h-4 w-4 text-indigo-500" />
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">AI analysis</p>
              </div>

              <p v-if="r.triage_status === 'running'" class="flex items-center gap-2 text-sm text-slate-500">
                <ArrowPathIcon class="h-4 w-4 animate-spin motion-reduce:animate-none" /> Analysing this report…
              </p>
              <p v-else-if="r.triage_status === 'failed'" class="rounded-lg bg-danger-50 px-3 py-2 text-sm text-danger-600" role="alert">
                The analysis did not complete{{ r.triage_error ? ` (${r.triage_error})` : '' }}. Review this report manually.
              </p>

              <template v-else-if="r.triage">
                <div class="flex flex-wrap items-center gap-2">
                  <AppBadge color="indigo">{{ classLabel(r.triage.classification) }}</AppBadge>
                  <AppBadge color="slate">{{ r.triage.confidence }} confidence</AppBadge>
                  <AppBadge :color="severityBadge(r.triage.severity)">{{ r.triage.severity }} severity</AppBadge>
                  <span v-if="r.triage.module_key" class="font-mono text-xs text-slate-500">{{ r.triage.module_key }}</span>
                </div>
                <p v-if="r.triage.severity_reason" class="text-xs text-slate-500">{{ r.triage.severity_reason }}</p>

                <div v-if="r.triage.summary"><p class="app-label">Summary</p><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.triage.summary }}</p></div>
                <div v-if="r.triage.root_cause"><p class="app-label">Likely root cause</p><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.triage.root_cause }}</p></div>
                <div v-if="r.triage.suspected_files?.length">
                  <p class="app-label">Suspected files</p>
                  <ul class="space-y-0.5"><li v-for="f in r.triage.suspected_files" :key="f" class="font-mono text-xs text-slate-600 break-all">{{ f }}</li></ul>
                </div>
                <div v-if="r.triage.suggested_fix"><p class="app-label">Suggested fix</p><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.triage.suggested_fix }}</p></div>
                <div v-if="r.triage.plan?.length">
                  <p class="app-label">Plan</p>
                  <ol class="list-decimal space-y-1 pl-5 text-sm text-slate-700"><li v-for="(step, i) in r.triage.plan" :key="i">{{ step }}</li></ol>
                </div>
                <div v-if="r.triage.test_to_add"><p class="app-label">Test to add</p><p class="text-sm text-slate-700">{{ r.triage.test_to_add }}</p></div>
                <div v-if="r.triage.questions?.length">
                  <p class="app-label">Open questions</p>
                  <ul class="list-disc space-y-1 pl-5 text-sm text-slate-700"><li v-for="(q, i) in r.triage.questions" :key="i">{{ q }}</li></ul>
                </div>
                <div v-if="r.triage.reporter_reply" class="rounded-lg border border-slate-200 bg-white px-3 py-2">
                  <p class="app-label">Draft reply to the reporter</p>
                  <p class="text-sm text-slate-600 whitespace-pre-wrap">{{ r.triage.reporter_reply }}</p>
                </div>
              </template>
            </div>

            <!-- MIS action panel -->
            <div class="border-t border-slate-100 bg-slate-50/60 px-5 py-4 space-y-3">
              <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">MIS Response</p>

              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label class="app-label">Status</label>
                  <select v-model="edits[r.id].status"
                    class="app-input focus:border-transparent">
                    <option value="open">Open</option>
                    <option value="in_progress">In Progress</option>
                    <option value="resolved">Resolved</option>
                  </select>
                </div>
                <div>
                  <label class="app-label">Priority</label>
                  <select v-model="edits[r.id].priority"
                    class="app-input focus:border-transparent">
                    <option value="low">Low</option>
                    <option value="medium">Medium</option>
                    <option value="high">High</option>
                    <option value="critical">Critical</option>
                  </select>
                </div>
                <div>
                  <label class="app-label">Assigned To</label>
                  <select v-model="edits[r.id].assigned_to"
                    class="app-input focus:border-transparent">
                    <option :value="null">Unassigned</option>
                    <option v-for="m in misList" :key="m.id" :value="m.id">{{ m.name }}</option>
                  </select>
                </div>
              </div>

              <div>
                <label class="app-label">Action Taken</label>
                <textarea v-model="edits[r.id].action_taken" rows="3"
                  placeholder="Describe what was done to fix this issue…"
                  class="app-input focus:border-transparent resize-none"></textarea>
              </div>

              <div v-if="r.resolved_at" class="text-xs text-success-600 flex items-center gap-1">
                <CheckCircleIcon class="h-3.5 w-3.5" /> Resolved on {{ formatDate(r.resolved_at) }}
              </div>

              <div class="flex justify-end">
                <AppButton @click="saveEdit(r)">Save Changes</AppButton>
              </div>
            </div>

          </div>
        </AppCard>
      </div>

      <PaginationControl v-if="reports.data.length"
        :links="reports.links" :current-page="reports.current_page"
        :total-pages="reports.last_page" :total="reports.total" :per-page="reports.per_page" :from="reports.from" :to="reports.to" :page-sizes="[10, 15, 25, 50, 100]" />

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
import {
  BugAntIcon, CheckCircleIcon, ArrowPathIcon, ChevronDownIcon,
  CameraIcon, SparklesIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  reports:  { type: Object, default: () => ({ data: [] }) },
  misList:  { type: Array,  default: () => [] },
  filters:  { type: Object, default: () => ({}) },
  counts:   { type: Object, default: () => ({}) },
  kindCounts: { type: Object, default: () => ({}) },
})

const filters = reactive({
  kind:     props.filters.kind     ?? 'bug',
  status:   props.filters.status   ?? '',
  priority: props.filters.priority ?? '',
  search:   props.filters.search   ?? '',
})

const kindTabs = [
  { id: 'bug', label: 'Bugs' },
  { id: 'help_request', label: 'Help requests' },
]

function setKind(id) {
  if (filters.kind === id) return
  filters.kind = id
  applyFilters()
}

function evidenceBadge(r) {
  return {
    server_confirmed: { label: 'Verified', color: 'green' },
    client_captured:  { label: 'Captured', color: 'blue' },
    user_described:   { label: 'Described', color: 'slate' },
  }[r.evidence_level] ?? null
}

function severityBadge(v) {
  return { critical: 'red', high: 'red', medium: 'amber', low: 'slate' }[v] ?? 'slate'
}

function classLabel(c) {
  return String(c).replace(/_/g, ' ').replace(/^./, (x) => x.toUpperCase())
}

function applyFilters() {
  router.get(route('error-reports.index'), filters, { preserveState: true })
}

const printLogUrl = computed(() => {
  const params = new URLSearchParams()
  if (filters.kind)     params.set('kind', filters.kind)
  if (filters.status)   params.set('status', filters.status)
  if (filters.priority) params.set('priority', filters.priority)
  if (filters.search)   params.set('search', filters.search)
  return `${route('error-reports.print.log')}?${params.toString()}`
})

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
