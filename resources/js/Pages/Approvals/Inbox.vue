<template>
  <Head title="Approvals Inbox" />
  <AdminLayout title="Approvals Inbox">
    <div class="space-y-6">

      <AppPageHeader title="Approvals Inbox" :subtitle="subtitle">
        <template #actions>
          <details v-if="visibleTabs.length" data-help="approvals-print" ref="printMenu" class="relative">
            <summary class="inline-flex cursor-pointer list-none items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50 [&::-webkit-details-marker]:hidden">
              <PrinterIcon class="h-4 w-4" /> Print <ChevronDownIcon class="h-3.5 w-3.5 text-slate-400" />
            </summary>
            <div class="absolute right-0 z-20 mt-1 w-60 rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
              <a v-if="activeTabData" :href="route('approvals.print', canPrintAllStages ? { type: activeTabData.type, scope: 'all' } : { type: activeTabData.type })" target="_blank" rel="noopener" class="block rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">This tab · {{ activeTabData.label }}<span v-if="canPrintAllStages" class="text-slate-400"> (all stages)</span></a>
              <a :href="route('approvals.print')" target="_blank" rel="noopener" class="block rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">Everything pending for me</a>
              <a v-if="canPrintAllStages" :href="route('approvals.print', { scope: 'all' })" target="_blank" rel="noopener" class="block rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">All stages (administrator)</a>
            </div>
          </details>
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
        <InboxTabs data-help="approvals-tabs" :tabs="visibleTabs" :active="activeTab" @select="switchTab" />

        <!-- Search bar -->
        <AppFilterBar>
          <div data-help="approvals-search" class="relative w-full sm:w-96">
            <MagnifyingGlassIcon class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
            <input
              v-model="search"
              type="text"
              placeholder="Search by requestor, reference no., or summary…"
              class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
          </div>
          <button v-if="overdueCount" type="button" :aria-pressed="overdueOnly"
            :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-sm font-medium transition-colors',
              overdueOnly ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50']"
            @click="overdueOnly = !overdueOnly">
            Overdue only <span class="rounded-full bg-rose-100 px-1.5 text-xs font-semibold text-rose-700">{{ overdueCount }}</span>
          </button>
          <select v-if="activeTab !== 'wat_reviews'" v-model="sort" aria-label="Sort" class="rounded-lg border border-slate-200 bg-white py-2 pl-3 pr-9 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option value="oldest">Oldest first</option>
            <option value="newest">Newest first</option>
            <option value="soonest">Schedule: soonest first</option>
          </select>
        </AppFilterBar>

        <!-- Weekly Assessment Trackers: grouped cards with multi-select bulk sign -->
        <WatInboxPanel v-if="activeTab === 'wat_reviews' && filteredItems.length"
          :items="filteredItems" :has-pin="hasPin" :signature-uri="signatureUri"
          @open="openModal" @done="onWatBulkDone" />

        <!-- Table -->
        <AppTable v-else data-help="approvals-table" :is-empty="filteredItems.length === 0" :skeleton-cols="8">
          <template #head>
            <tr>
              <th v-if="bulkAllowed" class="w-10 px-4 py-3">
                <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  :checked="allSelected" :indeterminate.prop="someSelected && !allSelected"
                  aria-label="Select all in this view" @change="toggleAll" />
              </th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Requestor</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Reference No.</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Summary</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Schedule / Details</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Filed At</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
              <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Review</th>
            </tr>
          </template>

          <tr v-for="item in filteredItems" :key="item.id"
            :class="['transition-all duration-200 motion-reduce:transition-none', leaving.has(item.id) ? 'opacity-0' : '', selected.has(item.id) ? 'bg-indigo-50/60' : 'hover:bg-slate-50/70']">
            <td v-if="bulkAllowed" class="px-4 py-3">
              <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-40"
                :checked="selected.has(item.id)" :disabled="item.cancellation_requested"
                :title="item.cancellation_requested ? 'The employee asked to cancel this — review it on its own' : undefined"
                :aria-label="`Select ${item.reference_no}`" @change="toggle(item)" />
            </td>
            <td class="px-4 py-3 text-slate-700">{{ item.requester_name }}</td>
            <td class="px-4 py-3 text-slate-700 font-mono text-xs">{{ item.reference_no }}<br v-if="item.delegated_for" /><span v-if="item.delegated_for" class="mt-1 inline-flex max-w-full items-center rounded-md bg-indigo-50 px-1.5 py-0.5 font-sans text-[11px] font-medium text-indigo-700" :title="`Acting for ${item.delegated_for.name} under ${item.delegated_for.so_number}`"><span class="truncate">for {{ item.delegated_for.name }} · {{ item.delegated_for.so_number }}</span></span></td>
            <td class="px-4 py-3 text-slate-700 max-w-xs">
              <p class="truncate">{{ item.summary }}</p>
            </td>
            <td class="px-4 py-3 min-w-[13rem] max-w-xs align-top">
              <KeyDetails :details="item.details" :when="item.event_when" />
            </td>
            <td class="px-4 py-3 whitespace-nowrap">
              <p class="text-xs text-slate-600">{{ formatDate(item.filed_at) }}</p>
              <p :class="['text-[11px]', item.overdue ? 'font-semibold text-rose-600' : 'text-slate-400']">{{ ageLabel(item.filed_at) }}</p>
            </td>
            <td class="px-4 py-3">
              <AppBadge :color="statusColor(item.status)">{{ item.status }}</AppBadge>
              <AppBadge v-if="item.cancellation_requested" color="amber" class="ml-1">Cancellation requested</AppBadge>
              <AppBadge v-if="item.overdue" color="red" class="ml-1">Overdue</AppBadge>
            </td>
            <td class="px-4 py-3 text-center">
              <AppActionCell>
                <AppIconButton intent="review" @click="openModal(item)" />
              </AppActionCell>
            </td>
          </tr>

          <template #mobileCard>
            <div v-for="item in filteredItems" :key="item.id" :class="['p-4 space-y-2', selected.has(item.id) ? 'bg-indigo-50/60' : '']">
              <div class="flex items-start justify-between gap-2">
                <label class="flex items-start gap-3">
                  <input v-if="bulkAllowed" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-40"
                    :checked="selected.has(item.id)" :disabled="item.cancellation_requested" :aria-label="`Select ${item.reference_no}`" @change="toggle(item)" />
                  <span>
                    <span class="block text-xs text-slate-500">{{ item.requester_name }}</span>
                    <span class="block font-mono text-xs text-slate-700">{{ item.reference_no }}</span>
                    <span v-if="item.delegated_for" class="mt-1 inline-flex max-w-full items-center rounded-md bg-indigo-50 px-1.5 py-0.5 font-sans text-[11px] font-medium text-indigo-700" :title="`Acting for ${item.delegated_for.name} under ${item.delegated_for.so_number}`"><span class="truncate">for {{ item.delegated_for.name }} · {{ item.delegated_for.so_number }}</span></span>
                  </span>
                </label>
                <div class="flex flex-col items-end gap-1">
                  <AppBadge :color="statusColor(item.status)">{{ item.status }}</AppBadge>
                  <AppBadge v-if="item.cancellation_requested" color="amber">Cancellation requested</AppBadge>
                </div>
              </div>
              <p class="text-sm text-slate-700">{{ item.summary }}</p>
              <KeyDetails :details="item.details" :when="item.event_when" />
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
            <EmptyState :title="filtersHideEverything ? 'Nothing matches your search or filter.' : 'No pending items in this tab.'">
              <AppButton v-if="filtersHideEverything" size="sm" variant="secondary" class="mt-3" @click="clearFilters">Clear filters</AppButton>
            </EmptyState>
          </template>
        </AppTable>
      </template>
    </div>

    <ApprovalBulkBar v-if="activeTab !== 'wat_reviews' && bulkAllowed" :count="selectedItems.length" :noun="activeTabData?.label ? 'request' : 'item'"
      :busy="pinModalLoading" @clear="clearSelection" @approve="confirmBulk" />

    <InboxDrawer :item="selectedItem" :tab-label="activeTabData?.label ?? ''" :position="drawerPosition" :total="filteredItems.length"
      :detail-loading="detailLoading" :busy="isSubmitting || pinModalLoading"
      @close="closeModal" @prev="goTo(-1)" @next="goTo(1)" @approve="confirmApprove" @decline="submitDecline" />

    <FunctionRequestChangePlanModal :show="!!functionRequestItem" :item="functionRequestItem" :busy="isSubmitting"
      @close="functionRequestItem = null" @confirm="approveFunctionRequest" />

    <!-- Digital Signature PIN modal for approvals -->
    <DigitalSignaturePin
      :show="showPinModal"
      :hasPin="hasPin"
      :signatureUri="signatureUri"
      :loading="pinModalLoading"
      :serverError="pinModalError"
      :confirmLabel="bulkMode ? `Approve ${bulkIds.length}` : (pendingApproveItem?.type === 'wat_reviews' ? 'Sign' : 'Approve')"
      @confirm="handlePinConfirm"
      @cancel="handlePinCancel"
    />
  </AdminLayout>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { MagnifyingGlassIcon, EyeIcon, CheckCircleIcon, PrinterIcon, ChevronDownIcon, CalendarDaysIcon } from '@heroicons/vue/24/outline'
import Swal from 'sweetalert2'
import axios from 'axios'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import WatInboxPanel from './WatInboxPanel.vue'
import ApprovalBulkBar from './ApprovalBulkBar.vue'
import InboxTabs from './InboxTabs.vue'
import InboxDrawer from './InboxDrawer.vue'
import FunctionRequestChangePlanModal from '@/Components/IPCRV2/FunctionRequestChangePlanModal.vue'
import KeyDetails from './KeyDetails.vue'
import { skippedListNode } from './skippedList.js'
import { formatDate, ageLabel, statusColor } from './inboxFormat.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  tabs:         { type: Array,   default: () => [] },
  initialTab:   { type: String,  default: null },
  totalCount:   { type: Number,  default: 0 },
  filters:      { type: Object,  default: () => ({}) },
  hasPin:       { type: Boolean, default: false },
  canPrintAllStages: { type: Boolean, default: false },
  signatureUri: { type: String,  default: null },
})

// Success is a small corner toast; only errors and bulk skip reports interrupt with a dialog.
const toast = Swal.mixin({ toast: true, position: 'bottom-start', showConfirmButton: false, timer: 2500 })

// ── Local state ───────────────────────────────────────────────────────────────
const localTabs    = ref(props.tabs.map(t => ({ ...t, items: [...t.items] })))
const activeTab    = ref(props.initialTab ?? localTabs.value[0]?.type ?? null)

// The server is the source of truth: whenever fresh tabs arrive (after an approve, a decline, a reload) rebuild the
// local copy, keep the open tab if it still has work, and drop selections that no longer exist.
watch(() => props.tabs, (fresh) => {
  localTabs.value = fresh.map(t => ({ ...t, items: [...t.items] }))
  const open = localTabs.value.find(t => t.type === activeTab.value)
  if (!open || open.count === 0) activeTab.value = localTabs.value.find(t => t.count > 0)?.type ?? null
  const live = new Set((localTabs.value.find(t => t.type === activeTab.value)?.items ?? []).map(i => i.id))
  selected.value = new Set([...selected.value].filter(id => live.has(id)))
})
const refreshFromServer = () => router.reload({ only: ['tabs', 'totalCount'] })
const search       = ref(props.filters?.search ?? '')
const selectedItem  = ref(null)      // the item open in the drawer
const detailLoading = ref(false)
const isSubmitting  = ref(false)

// PIN modal state
const showPinModal   = ref(false)
const pinModalLoading = ref(false)
const pendingApproveItem = ref(null)
const pinModalError  = ref('')
const bulkMode       = ref(false)
const bulkIds        = ref([])        // ids fixed when the PIN modal opens, so the label and the request can never disagree with the screen

// Whichever way the PIN modal closes, bulk mode ends with it.
watch(showPinModal, open => { if (!open) { bulkMode.value = false; bulkIds.value = [] } })

// Bulk selection: one tab at a time, cleared whenever the tab changes.
const selected    = ref(new Set())
const sort        = ref('oldest')
const overdueOnly = ref(false)
const leaving     = ref(new Set())   // rows fading out after an approval

// Print menu closes on any outside click.
const printMenu = ref(null)
const closePrintMenu = e => { if (printMenu.value?.open && !printMenu.value.contains(e.target)) printMenu.value.open = false }
onMounted(() => document.addEventListener('click', closePrintMenu))
onBeforeUnmount(() => document.removeEventListener('click', closePrintMenu))

// ── Computed ──────────────────────────────────────────────────────────────────
const visibleTabs = computed(() => localTabs.value.filter(t => t.count > 0))

const activeTabData = computed(() => localTabs.value.find(t => t.type === activeTab.value))

// Cancellation requests are decided one at a time — never bulk-approved.
const CANCELLATION_TYPES = ['leave_cancellations', 'gate_pass_cancellations', 'delegation_requests', 'leave_recalls']
const MIN_CANCELLATION_TEXT = 10
const pendingRemarks = ref('')
// A function request is decided one at a time: the approver may change its plans first.
const bulkAllowed = computed(() => !CANCELLATION_TYPES.includes(activeTab.value) && activeTab.value !== 'employee_function_requests')

const pendingTotal = computed(() => localTabs.value.reduce((n, t) => n + t.count, 0))
const overdueTotal = computed(() => localTabs.value.reduce((n, t) => n + t.items.filter(i => i.overdue).length, 0))
const subtitle = computed(() => pendingTotal.value
  ? `${pendingTotal.value} pending${overdueTotal.value ? ` · ${overdueTotal.value} overdue` : ''}`
  : 'Nothing is waiting for you')
const overdueCount = computed(() => (activeTabData.value?.items ?? []).filter(i => i.overdue).length)
// The "Overdue only" button goes away with the last overdue item, so the filter must go with it.
watch(overdueCount, n => { if (n === 0) overdueOnly.value = false })
const filtersHideEverything = computed(() => !!(search.value.trim() || overdueOnly.value) && (activeTabData.value?.items.length ?? 0) > 0)
function clearFilters() { search.value = ''; overdueOnly.value = false }

const filteredItems = computed(() => {
  const items = activeTabData.value?.items ?? []
  const q = search.value.trim().toLowerCase()
  const matched = items.filter(i =>
    (!overdueOnly.value || i.overdue) &&
    (!q ||
      (i.requester_name ?? '').toLowerCase().includes(q) ||
      (i.reference_no   ?? '').toLowerCase().includes(q) ||
      (i.summary        ?? '').toLowerCase().includes(q) ||
      (i.event_label    ?? '').toLowerCase().includes(q) ||
      (i.details ?? []).some(d => d.value.toLowerCase().includes(q)))
  )
  const time = i => (i.filed_at ? new Date(i.filed_at).getTime() : Infinity)
  // Soonest first: by the date the thing happens; undated rows go last, oldest filing first among themselves.
  if (sort.value === 'soonest') {
    return [...matched].sort((a, b) => (a.scheduled_at ?? '9999').localeCompare(b.scheduled_at ?? '9999') || time(a) - time(b))
  }
  return [...matched].sort((a, b) => (sort.value === 'newest' ? time(b) - time(a) : time(a) - time(b)))
})

// Only what is on screen can be approved in bulk — a selected row hidden by the search is not.
const selectedItems = computed(() => filteredItems.value.filter(i => selected.value.has(i.id)))
const allSelected   = computed(() => {
  const selectable = filteredItems.value.filter(i => !i.cancellation_requested)
  return selectable.length > 0 && selectedItems.value.length === selectable.length
})
const someSelected  = computed(() => selectedItems.value.length > 0)

// 1-based place of the open item in the visible list (0 when it is not in it).
const drawerPosition = computed(() => selectedItem.value ? filteredItems.value.findIndex(i => i.id === selectedItem.value.id) + 1 : 0)

// ── Helpers ───────────────────────────────────────────────────────────────────
function toggle(item) {
  const next = new Set(selected.value)
  next.has(item.id) ? next.delete(item.id) : next.add(item.id)
  selected.value = next
}
function toggleAll() {
  selected.value = allSelected.value ? new Set() : new Set(filteredItems.value.filter(i => !i.cancellation_requested).map(i => i.id))
}
function clearSelection() { selected.value = new Set() }
function switchTab(type) {
  activeTab.value = type
  overdueOnly.value = false
  clearSelection()
}

// The row fades out first, then leaves the list.
function removeItemFromTabs(type, id) {
  leaving.value = new Set(leaving.value).add(id)
  setTimeout(() => {
    const tab = localTabs.value.find(t => t.type === type)
    if (tab) {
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
    const rest = new Set(leaving.value); rest.delete(id); leaving.value = rest
  }, 200)
}

// Bulk sign finished: drop the signed cards from the tab.
function onWatBulkDone(ids) {
  ids.forEach(id => removeItemFromTabs('wat_reviews', id))
  refreshFromServer()
}

// ── Drawer ────────────────────────────────────────────────────────────────────
function openModal(item) {
  selectedItem.value = item
  if (item.detail_url) loadDetail(item)
  else detailLoading.value = false
}

// Class record approvals list light; their quarter stats and signer timeline load when opened.
async function loadDetail(item) {
  detailLoading.value = true
  try {
    const { data } = await axios.get(item.detail_url)
    if (selectedItem.value?.id === item.id && selectedItem.value?.type === item.type) {
      selectedItem.value = { ...selectedItem.value, ...data, status: data.status_label ?? selectedItem.value.status }
    }
  } catch { /* the drawer still works without the extras */ }
  finally {
    if (selectedItem.value?.id === item.id && selectedItem.value?.type === item.type) detailLoading.value = false
  }
}

function closeModal() {
  selectedItem.value = null
  detailLoading.value = false
}

// Previous / Next within the visible list.
function goTo(offset) {
  const target = filteredItems.value[drawerPosition.value - 1 + offset]
  if (target) openModal(target)
}

// After acting on an item the drawer moves on to its neighbour, and closes only when none is left.
function neighbourOf(item) {
  const list = filteredItems.value
  const i = list.findIndex(x => x.id === item.id)
  return list[i + 1] ?? list[i - 1] ?? null
}
function advanceFrom(item) {
  const next = neighbourOf(item)
  removeItemFromTabs(item.type, item.id)
  next ? openModal(next) : closeModal()
}

// ── Approve ───────────────────────────────────────────────────────────────────
async function confirmApprove(item) {
  bulkMode.value = false   // a single approval is never a bulk one, whatever happened before
  if (CANCELLATION_TYPES.includes(item.type)) {
    const force = item.approve_label === 'Cancel now'
    const recall = item.type === 'leave_recalls'
    const { isConfirmed, value: remarks } = await Swal.fire({
      icon: 'warning',
      title: recall ? 'Approve this recall?' : (force ? 'Cancel now?' : 'Approve this cancellation?'),
      text: recall
        ? 'The recalled dates are removed from the leave, the credits for them are restored, and the employee is notified with a recall memorandum.'
        : item.type === 'leave_cancellations'
        ? (item.partial_cancellation
            ? 'Only the requested dates are cancelled. The rest of the leave stays, and the credits for those dates are restored.'
            : 'The leave is cancelled and any deducted credits are restored.')
        : 'The gate pass is cancelled and its DTR deduction is reversed.',
      input: 'textarea',
      inputLabel: force ? 'Reason for cancelling' : 'Remarks',
      inputPlaceholder: recall ? 'Why is this recall being approved…' : (force ? 'Why is this being cancelled…' : 'Why is this cancellation being approved…'),
      inputAttributes: { 'aria-label': 'Remarks' },
      inputValidator: (v) => (v ?? '').trim().length >= MIN_CANCELLATION_TEXT ? undefined : `Enter at least ${MIN_CANCELLATION_TEXT} characters.`,
      showCancelButton: true,
      confirmButtonText: recall ? 'Approve recall' : (force ? 'Cancel now' : 'Approve cancellation'),
      cancelButtonText: 'Keep it',
    })
    if (!isConfirmed) return
    pendingRemarks.value = remarks.trim()
    pendingApproveItem.value = item
    return handlePinConfirm(null)
  }

  if (item.type === 'employee_function_requests') {
    functionRequestItem.value = item   // not a signature: no PIN, just the decision step
    return
  }

  pendingRemarks.value = ''
  if (item.takes_remarks) {
    const { isConfirmed, value } = await Swal.fire({
      title: 'Remarks (optional)',
      input: 'textarea',
      inputPlaceholder: 'Printed beside your signature on the form…',
      inputAttributes: { 'aria-label': 'Remarks', maxlength: 1000 },
      showCancelButton: true,
      confirmButtonText: 'Continue to sign',
    })
    if (!isConfirmed) return
    pendingRemarks.value = (value ?? '').trim()
  }

  pendingApproveItem.value = item
  pinModalError.value = ''
  showPinModal.value = true
}

// ── Function requests (decided in their own modal, never with a signing PIN) ──
const functionRequestItem = ref(null)

function approveFunctionRequest(planIds) {
  const item = functionRequestItem.value
  if (!item) return
  isSubmitting.value = true
  router.post(route('approvals.approve', { type: item.type, id: item.id }), planIds ? { plan_ids: planIds } : {}, {
    onSuccess: () => {
      functionRequestItem.value = null
      advanceFrom(item)
      toast.fire({ icon: 'success', title: `${item.reference_no} approved` })
    },
    onError: (errors) => {
      functionRequestItem.value = null
      Swal.fire({ icon: 'error', title: 'Could not approve', text: errors?.request ?? errors?.message ?? 'It may have already been acted upon.' })
    },
    onFinish: () => { isSubmitting.value = false },
  })
}

function confirmBulk() {
  if (selectedItems.value.length === 0) return   // nothing to sign — never open an "Approve 0" modal
  bulkIds.value = selectedItems.value.map(i => i.id)
  bulkMode.value = true
  pendingApproveItem.value = null
  pinModalError.value = ''
  showPinModal.value = true
}

async function submitBulk(pin) {
  const type = activeTab.value
  const ids = bulkIds.value
  // The version of each row as the approver saw it (only leave applications carry one).
  const revisions = Object.fromEntries(selectedItems.value.filter(i => ids.includes(i.id) && i.revision !== undefined).map(i => [i.id, i.revision]))
  if (ids.length === 0) { handlePinCancel(); return }
  pinModalError.value = ''
  pinModalLoading.value = true
  try {
    const { data } = await axios.post(route('approvals.bulk-approve'), { type, ids, pin, revisions })
    showPinModal.value = false
    bulkMode.value = false
    data.approved.forEach(id => removeItemFromTabs(type, id))
    // Approved rows leave the selection; anything skipped stays ticked so it can be retried or reviewed —
    // except an edited one, which must be opened again before it can be signed.
    const stale = data.skipped.filter(s => s.stale).map(s => s.id)
    selected.value = new Set([...selected.value].filter(id => !data.approved.includes(id) && !stale.includes(id)))
    bulkIds.value = []
    refreshFromServer()
    if (data.skipped.length) {
      await Swal.fire({
        icon: data.approved.length ? 'warning' : 'error',
        title: `${data.approved.length} approved, ${data.skipped.length} skipped`,
        html: skippedListNode(data.skipped),
      })
    } else {
      toast.fire({ icon: 'success', title: `${data.approved.length} request${data.approved.length === 1 ? '' : 's'} approved` })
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

  const payload = {}
  if (pin) payload.pin = pin
  if (item.revision !== undefined) payload.seen_revision = item.revision
  if (CANCELLATION_TYPES.includes(item.type) || item.takes_remarks) payload.remarks = pendingRemarks.value

  router.post(
    route('approvals.approve', { type: item.type, id: item.id }),
    payload,
    {
      onSuccess: () => {
        showPinModal.value = false
        pendingApproveItem.value = null
        advanceFrom(item)
        toast.fire({ icon: 'success', title: CANCELLATION_TYPES.includes(item.type) ? `${item.reference_no} cancelled` : `${item.reference_no} approved` })
      },
      onError: (errors) => {
        // A wrong/missing signature PIN redirects back with a 'pin' session
        // error — surface that specific message and keep the PIN modal open
        // so the user can immediately retry, instead of closing it and
        // showing a generic "already acted upon" toast that misidentifies
        // the actual cause (mirrors HR/Leave/Show.vue's postApprove()).
        if (errors?.pin) {
          pinModalError.value = errors.pin
          return
        }
        showPinModal.value = false
        pendingApproveItem.value = null
        Swal.fire({
          icon: 'error',
          title: 'Error',
          text: errors?.revision ?? errors?.message ?? 'Could not approve this request. It may have already been acted upon.',
        })
        // The open item is the old version: close it so the edited one has to be opened.
        if (errors?.revision) { closeModal(); refreshFromServer() }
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
  bulkIds.value = []
  showPinModal.value = false
  pendingApproveItem.value = null
  pinModalError.value = ''
}

// ── Decline ───────────────────────────────────────────────────────────────────
function submitDecline({ item, reason }) {
  if (!reason?.trim()) return
  if (CANCELLATION_TYPES.includes(item.type) && reason.trim().length < MIN_CANCELLATION_TEXT) {
    Swal.fire({ icon: 'error', title: 'Reason too short', text: `Enter at least ${MIN_CANCELLATION_TEXT} characters.` })
    return
  }

  isSubmitting.value = true

  router.post(
    route('approvals.decline', { type: item.type, id: item.id }),
    { reason, ...(item.revision !== undefined ? { seen_revision: item.revision } : {}) },
    {
      onSuccess: () => {
        advanceFrom(item)
        toast.fire({ icon: 'info', title: `${item.reference_no} declined` })
      },
      onError: (errors) => {
        Swal.fire({
          icon: 'error',
          title: 'Error',
          text: errors?.revision ?? errors?.request ?? errors?.message ?? errors?.reason ?? 'Could not decline this request. It may have already been acted upon.',
        })
        // The open item is the old version: close it so the edited one has to be opened.
        if (errors?.revision) { closeModal(); refreshFromServer() }
      },
      onFinish: () => { isSubmitting.value = false },
    }
  )
}
</script>
