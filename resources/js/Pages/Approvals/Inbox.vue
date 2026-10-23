<template>
  <Head title="Approvals Inbox" />
  <AdminLayout title="Approvals Inbox">
    <div class="space-y-5">

      <AppPageHeader title="Approvals Inbox" subtitle="All pending requests awaiting your approval">
        <template #actions>
          <AppButton
            v-if="activeTabData && activeTabData.count > 0"
            as="a"
            :href="route('approvals.print', { type: activeTabData.type })"
            target="_blank"
            variant="secondary"
            size="sm"
          >
            <PrinterIcon class="w-4 h-4" /> Print {{ activeTabData.label }}
          </AppButton>
          <AppButton
            v-if="visibleTabs.length > 0"
            as="a"
            :href="route('approvals.print')"
            target="_blank"
            variant="secondary"
            size="sm"
          >
            <PrinterIcon class="w-4 h-4" /> Print all
          </AppButton>
          <AppBadge v-if="totalCount > 0" color="indigo">{{ totalCount }} pending</AppBadge>
        </template>
      </AppPageHeader>

      <!-- Empty state -->
      <EmptyState
        v-if="visibleTabs.length === 0"
        title="All clear!"
        subtitle="No pending requests require your approval."
        :icon="CheckCircleIcon"
      />

      <template v-else>
        <!-- Tab bar -->
        <div class="flex flex-wrap gap-2">
          <button
            v-for="tab in visibleTabs"
            :key="tab.type"
            @click="switchTab(tab.type)"
            :class="[
              'inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition-colors',
              activeTab === tab.type
                ? 'bg-indigo-600 text-white'
                : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50',
            ]"
          >
            {{ tab.label }}
            <span :class="[
              'inline-flex items-center justify-center w-5 h-5 rounded-full text-xs font-semibold',
              activeTab === tab.type ? 'bg-white/20 text-white' : 'bg-indigo-100 text-indigo-700',
            ]">{{ tab.count }}</span>
          </button>
        </div>

        <!-- Search bar -->
        <AppFilterBar>
          <div class="relative w-full sm:w-96">
            <MagnifyingGlassIcon class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
            <input
              v-model="search"
              type="text"
              placeholder="Search by requestor, reference no., or summary…"
              class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
          </div>
          <select v-if="activeTab !== 'wat_reviews'" v-model="sort" aria-label="Sort" class="rounded-lg border border-slate-200 bg-white py-2 pl-3 pr-9 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option value="oldest">Oldest first</option>
            <option value="newest">Newest first</option>
          </select>
        </AppFilterBar>

        <!-- Weekly Assessment Trackers: grouped cards with multi-select bulk sign -->
        <WatInboxPanel v-if="activeTab === 'wat_reviews' && filteredItems.length"
          :items="filteredItems" :has-pin="hasPin" :signature-uri="signatureUri"
          @open="openModal" @done="onWatBulkDone" />

        <!-- Table -->
        <AppTable v-else :is-empty="filteredItems.length === 0" :skeleton-cols="7">
          <template #head>
            <tr>
              <th class="w-10 px-4 py-3">
                <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  :checked="allSelected" :indeterminate.prop="someSelected && !allSelected"
                  aria-label="Select all in this view" @change="toggleAll" />
              </th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Requestor</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Reference No.</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Summary</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Filed At</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Status</th>
              <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Review</th>
            </tr>
          </template>

          <tr v-for="item in filteredItems" :key="item.id"
            :class="['transition-colors', selected.has(item.id) ? 'bg-indigo-50/60' : 'hover:bg-slate-50/70']">
            <td class="px-4 py-3">
              <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="selected.has(item.id)" :aria-label="`Select ${item.reference_no}`" @change="toggle(item)" />
            </td>
            <td class="px-4 py-3 text-slate-700">{{ item.requester_name }}</td>
            <td class="px-4 py-3 text-slate-700 font-mono text-xs">{{ item.reference_no }}</td>
            <td class="px-4 py-3 text-slate-700 max-w-xs truncate">{{ item.summary }}</td>
            <td class="px-4 py-3 whitespace-nowrap">
              <p class="text-xs text-slate-600">{{ formatDate(item.filed_at) }}</p>
              <p :class="['text-[11px]', item.overdue ? 'font-semibold text-rose-600' : 'text-slate-400']">{{ ageLabel(item.filed_at) }}</p>
            </td>
            <td class="px-4 py-3">
              <AppBadge :color="statusColor(item.status)">{{ item.status }}</AppBadge>
              <AppBadge v-if="item.overdue" color="red" class="ml-1">Overdue</AppBadge>
            </td>
            <td class="px-4 py-3 text-center">
              <AppButton size="sm" @click="openModal(item)" title="View details and take action">
                <EyeIcon class="w-3.5 h-3.5" />
                Review
              </AppButton>
            </td>
          </tr>

          <template #mobileCard>
            <div v-for="item in filteredItems" :key="item.id" :class="['p-4 space-y-2', selected.has(item.id) ? 'bg-indigo-50/60' : '']">
              <div class="flex items-start justify-between gap-2">
                <label class="flex items-start gap-3">
                  <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                    :checked="selected.has(item.id)" :aria-label="`Select ${item.reference_no}`" @change="toggle(item)" />
                  <span>
                    <span class="block text-xs text-slate-500">{{ item.requester_name }}</span>
                    <span class="block font-mono text-xs text-slate-700">{{ item.reference_no }}</span>
                  </span>
                </label>
                <AppBadge :color="statusColor(item.status)">{{ item.status }}</AppBadge>
              </div>
              <p class="text-sm text-slate-700">{{ item.summary }}</p>
              <div class="flex items-center justify-between pt-1">
                <span :class="['text-xs', item.overdue ? 'font-semibold text-rose-600' : 'text-slate-400']">Filed {{ formatDate(item.filed_at) }} · {{ ageLabel(item.filed_at) }}</span>
                <AppButton size="sm" @click="openModal(item)" title="View details and take action">
                  <EyeIcon class="w-3.5 h-3.5" />
                  Review
                </AppButton>
              </div>
            </div>
          </template>

          <template #empty>
            <EmptyState :title="search ? 'No results match your search.' : 'No pending items in this tab.'" />
          </template>
        </AppTable>
      </template>

      <!-- Detail Modal -->
      <div
        v-if="showModal && selectedItem"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50"
        @click.self="closeModal"
      >
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 max-h-[90vh] flex flex-col">
          <!-- Header -->
          <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between flex-shrink-0">
            <div>
              <h2 class="text-base font-semibold text-slate-800">{{ selectedItem.reference_no }}</h2>
              <p class="text-xs text-slate-500 mt-0.5">{{ activeTabData?.label }}</p>
            </div>
            <AppIconButton label="Close" @click="closeModal">
              <XMarkIcon class="w-4 h-4" />
            </AppIconButton>
          </div>

          <!-- Body -->
          <div class="px-6 py-5 overflow-y-auto flex-1">
            <!-- Always-visible header fields -->
            <div class="grid grid-cols-2 gap-3 text-sm mb-5">
              <div>
                <span class="text-xs font-medium text-slate-500 uppercase tracking-wide">Requestor</span>
                <p class="mt-0.5 text-slate-800 font-medium">{{ selectedItem.requester_name }}</p>
              </div>
              <div>
                <span class="text-xs font-medium text-slate-500 uppercase tracking-wide">Filed At</span>
                <p class="mt-0.5 text-slate-700">{{ formatDate(selectedItem.filed_at) }}</p>
              </div>
              <div>
                <span class="text-xs font-medium text-slate-500 uppercase tracking-wide">Status</span>
                <p class="mt-0.5"><AppBadge :color="statusColor(selectedItem.status)">{{ selectedItem.status }}</AppBadge></p>
              </div>
              <div>
                <span class="text-xs font-medium text-slate-500 uppercase tracking-wide">Summary</span>
                <p class="mt-0.5 text-slate-700">{{ selectedItem.summary }}</p>
              </div>
            </div>

            <!-- Dynamic sections per request type -->
            <template v-for="section in (selectedItem.sections ?? [])" :key="section.title">
              <div class="border-t border-slate-100 pt-4 mb-4">
                <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider mb-3">{{ section.title }}</p>
                <div class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                  <template v-for="field in section.fields" :key="field.label">
                    <div :class="field.full ? 'col-span-2' : 'col-span-1'">
                      <span class="text-xs font-medium text-slate-500 uppercase tracking-wide">{{ field.label }}</span>
                      <p class="mt-0.5 text-slate-700 whitespace-pre-wrap break-words">{{ field.value ?? '—' }}</p>
                    </div>
                  </template>
                </div>
              </div>
            </template>

            <!-- Class record quarter: how complete is it, and where is it in the chain -->
            <div v-if="selectedItem.stats" class="border-t border-slate-100 pt-4 mb-4">
              <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider mb-3">Quarter at a glance</p>
              <dl class="grid grid-cols-3 gap-3 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-center">
                <div><dt class="text-xs text-slate-500">Students</dt><dd class="text-lg font-semibold text-slate-900">{{ selectedItem.stats.enrolled }}</dd></div>
                <div><dt class="text-xs text-slate-500">Assessments</dt><dd class="text-lg font-semibold text-slate-900">{{ selectedItem.stats.assessments }}</dd></div>
                <div><dt class="text-xs text-slate-500">Scores entered</dt><dd class="text-lg font-semibold text-slate-900">{{ selectedItem.stats.completeness_pct == null ? '—' : selectedItem.stats.completeness_pct + '%' }}</dd></div>
              </dl>
            </div>
            <!-- Weekly Assessment Tracker: week totals and compliance -->
            <div v-if="selectedItem.wat_stats" class="border-t border-slate-100 pt-4 mb-4">
              <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider mb-3">Week at a glance</p>
              <dl class="grid grid-cols-3 gap-2.5 text-center">
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dd :class="['text-xl font-bold', selectedItem.wat_stats.over_weekly ? 'text-rose-600' : 'text-slate-900']">{{ selectedItem.wat_stats.graded }}<span class="text-xs font-medium text-slate-400">/{{ selectedItem.wat_stats.graded_limit }}</span></dd>
                  <dt class="text-[11px] text-slate-500">Graded</dt>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dd :class="['text-xl font-bold', selectedItem.wat_stats.over_weekly ? 'text-rose-600' : 'text-slate-900']">{{ selectedItem.wat_stats.major }}<span class="text-xs font-medium text-slate-400">/{{ selectedItem.wat_stats.major_limit }}</span></dd>
                  <dt class="text-[11px] text-slate-500">Major</dt>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dd class="text-xl font-bold text-slate-900">{{ selectedItem.wat_stats.teachers_plotted }}<span class="text-xs font-medium text-slate-400">/{{ selectedItem.wat_stats.teachers_total }}</span></dd>
                  <dt class="text-[11px] text-slate-500">Teachers plotted</dt>
                </div>
              </dl>
              <p v-if="selectedItem.wat_stats.over_weekly || selectedItem.wat_stats.over_daily" class="mt-2.5 rounded-lg border border-rose-100 bg-rose-50 px-3 py-2 text-xs text-rose-700">This week exceeds the WAT daily/weekly limits.</p>
              <p v-if="selectedItem.wat_stats.teachers_missing?.length" class="mt-2 text-xs text-amber-700">Not plotted: {{ selectedItem.wat_stats.teachers_missing.join(', ') }}</p>
              <p v-if="selectedItem.content_changed" class="mt-2.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">The plotted entries changed after the coordinator signed. Return this to the coordinator so it can be reviewed again.</p>
            </div>
            <div v-if="selectedItem.timeline?.length" class="border-t border-slate-100 pt-4 mb-4">
              <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider mb-3">Approval route</p>
              <WatStepper v-if="selectedItem.type === 'wat_reviews'" :steps="selectedItem.timeline" :verify-url="t => route('document.verify', t)" />
              <ApprovalTimeline v-else :steps="selectedItem.timeline" />
            </div>
            <div v-if="selectedItem.comments?.length" class="border-t border-slate-100 pt-4 mb-4">
              <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider mb-3">Coordinator thread</p>
              <ul class="space-y-2">
                <li v-for="c in selectedItem.comments" :key="c.id"
                  :class="['rounded-xl border px-3 py-2 text-sm', c.kind === 'return' ? 'border-rose-200 bg-rose-50/70' : (c.kind === 'note' ? 'border-slate-200 bg-slate-50' : 'border-amber-200 bg-amber-50/70')]">
                  <p class="text-[11px] font-semibold text-slate-500">{{ c.author }} · {{ c.kind === 'return' ? 'Returned' : (c.kind === 'note' ? 'Sign-off remark' : 'Revision request') }}</p>
                  <p class="mt-0.5 whitespace-pre-line text-slate-700">{{ c.body }}</p>
                </li>
              </ul>
            </div>

            <!-- Decline textarea (shown when showDecline is true) -->
            <div v-if="showDecline" class="border-t border-slate-100 pt-4 mt-2">
              <label class="block text-sm font-medium text-slate-700 mb-2">
                {{ isWat ? 'Reason for returning to the coordinator' : 'Reason for Decline' }} <span class="text-danger-600">*</span>
              </label>
              <textarea
                v-model="declineReason"
                rows="3"
                placeholder="Provide a reason for declining this request…"
                class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-danger-500"
              ></textarea>
            </div>
          </div>

          <!-- Footer -->
          <div class="px-6 py-4 border-t border-slate-100 flex items-center justify-end gap-2 flex-shrink-0">
            <template v-if="!showDecline">
              <AppButton variant="secondary" @click="closeModal">
                Close
              </AppButton>
              <AppButton v-if="selectedItem.view_url" variant="secondary" as="a" :href="selectedItem.view_url" target="_blank">
                <ArrowTopRightOnSquareIcon class="w-4 h-4" /> {{ selectedItem.stats ? 'Open record (read-only)' : 'View Full Record' }}
              </AppButton>
              <AppButton variant="danger" :disabled="isSubmitting" @click="showDecline = true">
                <XCircleIcon class="w-4 h-4" /> {{ isWat ? 'Return' : 'Decline' }}
              </AppButton>
              <AppButton :disabled="isSubmitting" @click="confirmApprove(selectedItem)">
                <CheckCircleIcon class="w-4 h-4" />
                {{ isSubmitting ? 'Processing…' : (isWat ? (selectedItem.wat?.stage === 'cid' ? 'Approve & sign' : 'Review & sign') : 'Approve') }}
              </AppButton>
            </template>
            <template v-else>
              <AppButton variant="secondary" @click="showDecline = false; declineReason = ''">
                Cancel
              </AppButton>
              <AppButton variant="danger" :disabled="!canSubmitDecline || isSubmitting" @click="submitDecline(selectedItem)">
                {{ isSubmitting ? (isWat ? 'Returning…' : 'Declining…') : (isWat ? 'Return for revision' : 'Submit Decline') }}
              </AppButton>
            </template>
          </div>
        </div>
      </div>
    </div>

    <ApprovalBulkBar v-if="activeTab !== 'wat_reviews'" :count="selectedItems.length" :noun="activeTabData?.label ? 'request' : 'item'"
      :busy="pinModalLoading" @clear="clearSelection" @approve="confirmBulk" />

    <!-- Digital Signature PIN modal for approvals -->
    <DigitalSignaturePin
      :show="showPinModal"
      :hasPin="hasPin"
      :signatureUri="signatureUri"
      :loading="pinModalLoading"
      :serverError="pinModalError"
      :confirmLabel="bulkMode ? `Approve ${selectedItems.length}` : (pendingApproveItem?.type === 'wat_reviews' ? 'Sign' : 'Approve')"
      @confirm="handlePinConfirm"
      @cancel="handlePinCancel"
    />
  </AdminLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowTopRightOnSquareIcon, MagnifyingGlassIcon, EyeIcon, CheckCircleIcon, XCircleIcon, XMarkIcon, PrinterIcon } from '@heroicons/vue/24/outline'
import Swal from 'sweetalert2'
import axios from 'axios'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import ApprovalTimeline from '@/Pages/ClassRecord/components/ApprovalTimeline.vue'
import WatInboxPanel from './WatInboxPanel.vue'
import ApprovalBulkBar from './ApprovalBulkBar.vue'
import WatStepper from '@/Pages/ClassRecord/Wat/components/WatStepper.vue'

const props = defineProps({
  tabs:         { type: Array,   default: () => [] },
  totalCount:   { type: Number,  default: 0 },
  filters:      { type: Object,  default: () => ({}) },
  hasPin:       { type: Boolean, default: false },
  signatureUri: { type: String,  default: null },
})

// ── Local state ───────────────────────────────────────────────────────────────
const localTabs    = ref(props.tabs.map(t => ({ ...t, items: [...t.items] })))
const activeTab    = ref(localTabs.value[0]?.type ?? null)
const search       = ref(props.filters?.search ?? '')
const showModal    = ref(false)
const selectedItem = ref(null)
const showDecline  = ref(false)
const declineReason = ref('')
const isSubmitting  = ref(false)

// PIN modal state
const showPinModal   = ref(false)
const pinModalLoading = ref(false)
const pendingApproveItem = ref(null)
const pinModalError  = ref('')
const bulkMode       = ref(false)

// Bulk selection: one tab at a time, cleared whenever the tab changes.
const selected = ref(new Set())
const sort     = ref('oldest')

// ── Computed ──────────────────────────────────────────────────────────────────
const visibleTabs = computed(() => localTabs.value.filter(t => t.count > 0))

const activeTabData = computed(() => localTabs.value.find(t => t.type === activeTab.value))

const filteredItems = computed(() => {
  const items = activeTabData.value?.items ?? []
  const q = search.value.trim().toLowerCase()
  const matched = !q ? items : items.filter(i =>
    (i.requester_name ?? '').toLowerCase().includes(q) ||
    (i.reference_no   ?? '').toLowerCase().includes(q) ||
    (i.summary        ?? '').toLowerCase().includes(q)
  )
  const time = i => (i.filed_at ? new Date(i.filed_at).getTime() : Infinity)
  return [...matched].sort((a, b) => (sort.value === 'newest' ? time(b) - time(a) : time(a) - time(b)))
})

// Only what is on screen can be approved in bulk — a selected row hidden by the search is not.
const selectedItems = computed(() => filteredItems.value.filter(i => selected.value.has(i.id)))
const allSelected   = computed(() => filteredItems.value.length > 0 && selectedItems.value.length === filteredItems.value.length)
const someSelected  = computed(() => selectedItems.value.length > 0)

const canSubmitDecline = computed(() => declineReason.value.trim().length > 0)

// ── Helpers ───────────────────────────────────────────────────────────────────
function formatDate(val) {
  if (!val) return '—'
  try {
    return new Date(val).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  } catch {
    return val
  }
}

function statusColor(status) {
  const s = (status ?? '').toString().toLowerCase().trim()

  if (s === 'in progress') return 'orange'

  if ([
    'approved', 'active', 'completed', 'request completed', 'ocd approved',
    'division approved', 'approved by pmt', 'awarded', 'screened', 'qualified',
    'outstanding', 'very satisfactory', 'pass', 'passed', 'enrolled',
    'confirmed', 'received', 'available', 'submitted to hr', 'released',
    'action taken', 'forwarded', 'published',
  ].includes(s)) return 'green'

  if ([
    'acted by mis', 'mis assessed the request',
    'submitted', 'submitted for rating', 'submitted to pmt',
    'evaluated', 'nominated', 'for review', 'under review',
    'scheduled', 'satisfactory', 'walk-in', 'in-transit',
  ].includes(s)) return 'blue'

  if ([
    'pending', 'pending approval', 'pending division chief approval',
    'pending ocd approval', 'pending fad approval',
    'draft', 'filed', 'needs improvement', 'unsatisfactory', 'under repair',
    'queued', 'for ocd review',
  ].includes(s)) return 'amber'

  if ([
    'rejected', 'declined', 'cancelled', 'returned', 'returned for revision',
    'fail', 'failed', 'disqualified', 'lost', 'damaged', 'overdue', 'dropped',
    'disposed', 'division declined', 'ocd declined',
  ].includes(s)) return 'red'

  if (['for rating', 'rated'].includes(s)) return 'purple'

  if (s.startsWith('awaiting')) return 'amber'

  return 'slate'
}

function ageLabel(iso) {
  if (!iso) return ''
  const s = Math.max(1, Math.round((Date.now() - new Date(iso).getTime()) / 1000))
  if (s < 3600) return `${Math.max(1, Math.floor(s / 60))}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}

function toggle(item) {
  const next = new Set(selected.value)
  next.has(item.id) ? next.delete(item.id) : next.add(item.id)
  selected.value = next
}
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(filteredItems.value.map(i => i.id))
}
function clearSelection() { selected.value = new Set() }
function switchTab(type) {
  activeTab.value = type
  clearSelection()
}

function removeItemFromTabs(type, id) {
  const tab = localTabs.value.find(t => t.type === type)
  if (!tab) return
  const idx = tab.items.findIndex(i => i.id === id)
  if (idx !== -1) {
    tab.items.splice(idx, 1)
    tab.count = tab.items.length
  }
  // If active tab is now empty, switch to first visible tab
  if (activeTab.value === type && tab.count === 0) {
    const next = visibleTabs.value.find(t => t.type !== type)
    activeTab.value = next?.type ?? null
  }
}

const isWat = computed(() => selectedItem.value?.type === 'wat_reviews')

// Bulk sign finished: drop the signed cards from the tab.
function onWatBulkDone(ids) {
  ids.forEach(id => removeItemFromTabs('wat_reviews', id))
}

// ── Modal ─────────────────────────────────────────────────────────────────────
function openModal(item) {
  selectedItem.value = item
  showDecline.value  = false
  declineReason.value = ''
  showModal.value    = true
  if (item.detail_url) loadDetail(item)
}

// Class record approvals list light; their quarter stats and signer timeline load when opened.
async function loadDetail(item) {
  try {
    const { data } = await axios.get(item.detail_url)
    if (selectedItem.value?.id === item.id && selectedItem.value?.type === item.type) {
      selectedItem.value = { ...selectedItem.value, ...data, status: data.status_label ?? selectedItem.value.status }
    }
  } catch { /* the drawer still works without the extras */ }
}

function closeModal() {
  showModal.value     = false
  selectedItem.value  = null
  showDecline.value   = false
  declineReason.value = ''
}

// ── Approve ───────────────────────────────────────────────────────────────────
function confirmApprove(item) {
  pendingApproveItem.value = item
  pinModalError.value = ''
  showPinModal.value = true
}

function confirmBulk() {
  bulkMode.value = true
  pendingApproveItem.value = null
  pinModalError.value = ''
  showPinModal.value = true
}

async function submitBulk(pin) {
  const type = activeTab.value
  const ids = selectedItems.value.map(i => i.id)
  pinModalError.value = ''
  pinModalLoading.value = true
  try {
    const { data } = await axios.post(route('approvals.bulk-approve'), { type, ids, pin })
    showPinModal.value = false
    bulkMode.value = false
    data.approved.forEach(id => removeItemFromTabs(type, id))
    clearSelection()
    if (data.skipped.length) {
      await Swal.fire({
        icon: data.approved.length ? 'warning' : 'error',
        title: `${data.approved.length} approved, ${data.skipped.length} skipped`,
        html: `<ul style="text-align:left;font-size:13px">${data.skipped.map(s => `<li>#${s.id}: ${s.reason}</li>`).join('')}</ul>`,
      })
    } else {
      Swal.fire({ icon: 'success', title: 'Approved', text: `${data.approved.length} request${data.approved.length === 1 ? '' : 's'} approved.`, timer: 2200, showConfirmButton: false })
    }
  } catch (err) {
    // A wrong PIN keeps the modal open for an immediate retry; nothing was approved.
    pinModalError.value = err.response?.data?.errors?.pin?.[0] ?? err.response?.data?.message ?? 'Could not approve the selected requests.'
  } finally {
    pinModalLoading.value = false
  }
}

function handlePinConfirm(pin) {
  if (bulkMode.value) return submitBulk(pin)
  const item = pendingApproveItem.value
  if (! item) return

  pinModalError.value = ''
  pinModalLoading.value = true
  isSubmitting.value = true
  Swal.fire({ title: 'Processing…', allowOutsideClick: false, showConfirmButton: false, didOpen: () => Swal.showLoading() })

  const payload = {}
  if (pin) payload.pin = pin

  router.post(
    route('approvals.approve', { type: item.type, id: item.id }),
    payload,
    {
      onSuccess: () => {
        removeItemFromTabs(item.type, item.id)
        closeModal()
        showPinModal.value = false
        pendingApproveItem.value = null
        Swal.fire({
          icon: 'success',
          title: 'Approved',
          text: `${item.reference_no} has been approved.`,
          timer: 2500,
          showConfirmButton: false,
        })
      },
      onError: (errors) => {
        // A wrong/missing signature PIN redirects back with a 'pin' session
        // error — surface that specific message and keep the PIN modal open
        // so the user can immediately retry, instead of closing it and
        // showing a generic "already acted upon" toast that misidentifies
        // the actual cause (mirrors HR/Leave/Show.vue's postApprove()).
        if (errors?.pin) {
          Swal.close()
          pinModalError.value = errors.pin
          return
        }
        showPinModal.value = false
        pendingApproveItem.value = null
        Swal.fire({
          icon: 'error',
          title: 'Error',
          text: errors?.message ?? 'Could not approve this request. It may have already been acted upon.',
        })
      },
      onFinish: () => {
        isSubmitting.value = false
        pinModalLoading.value = false
      },
    }
  )
}

function handlePinCancel() {
  bulkMode.value = false
  showPinModal.value = false
  pendingApproveItem.value = null
  pinModalError.value = ''
}

// ── Decline ───────────────────────────────────────────────────────────────────
function submitDecline(item) {
  if (!canSubmitDecline.value) return

  isSubmitting.value = true
  Swal.fire({ title: 'Processing…', allowOutsideClick: false, showConfirmButton: false, didOpen: () => Swal.showLoading() })

  router.post(
    route('approvals.decline', { type: item.type, id: item.id }),
    { reason: declineReason.value },
    {
      onSuccess: () => {
        removeItemFromTabs(item.type, item.id)
        closeModal()
        Swal.fire({
          icon: 'info',
          title: 'Declined',
          text: `${item.reference_no} has been declined.`,
          timer: 2500,
          showConfirmButton: false,
        })
      },
      onError: (errors) => {
        Swal.fire({
          icon: 'error',
          title: 'Error',
          text: errors?.message ?? errors?.reason ?? 'Could not decline this request. It may have already been acted upon.',
        })
      },
      onFinish: () => { isSubmitting.value = false },
    }
  )
}
</script>
