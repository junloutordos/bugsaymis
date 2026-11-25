<template>
  <Head title="Gate Pass Review" />
  <AdminLayout title="Gate Pass Review">
    <div class="space-y-6">

      <AppPageHeader
        title="Gate Pass Review"
        subtitle="Gate passes filed by Division Chiefs and Campus Director staff, and passes a Division Chief approved before the new process, waiting for the Campus Director. Soonest gate pass date first."
      />

      <!-- What is waiting, across the whole queue -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div v-for="card in statCards" :key="card.label" :class="['rounded-xl border bg-white px-4 py-3 shadow-sm', card.border]">
          <p class="text-xs font-medium text-slate-500">{{ card.label }}</p>
          <p :class="['mt-1 text-2xl font-semibold tabular-nums', card.tone]">{{ card.value }}</p>
          <p class="mt-0.5 text-[11px] text-slate-400">{{ card.hint }}</p>
        </div>
      </div>

      <!-- Search -->
      <AppFilterBar>
        <input v-model="search" type="text" placeholder="Search by employee, control no., destination or purpose…"
               @keydown.enter.prevent="applyFilters"
               class="app-input sm:w-96" />
        <template #actions>
          <span v-if="isLoading" class="text-xs text-slate-400">Searching…</span>
          <AppButton size="sm" :disabled="isLoading" @click="applyFilters">Search</AppButton>
          <AppButton v-if="search" size="sm" variant="secondary" :disabled="isLoading" @click="clearFilters">Clear</AppButton>
        </template>
      </AppFilterBar>

      <!-- Queue -->
      <AppTable :is-empty="!filteredRequests.length" :skeleton-cols="5">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Gate pass date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Employee</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Destination &amp; purpose</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Filed &amp; approved</th>
            <th class="px-4 py-3"></th>
          </tr>
        </template>

        <tr v-for="req in filteredRequests" :key="req.id" class="align-top hover:bg-indigo-50/40">
          <td class="px-4 py-3">
            <div class="flex items-center gap-3">
              <GatePassDateTile :tile="req.date_tile" :when="req.when" />
              <div class="min-w-0">
                <p class="whitespace-nowrap font-semibold text-slate-900">{{ req.date_label || 'No date given' }}</p>
                <p class="mt-0.5 whitespace-nowrap text-xs font-medium text-slate-600">{{ req.time_range || '—' }}</p>
                <span v-if="req.when && req.when.key !== 'upcoming'" :class="['mt-1 inline-block rounded-full px-2 py-px text-[10px] font-semibold', eventWhenClass(req.when)]">{{ req.when.label }}</span>
              </div>
            </div>
          </td>
          <td class="px-4 py-3">
            <p class="font-medium text-slate-900">{{ req.requester_name ?? '—' }}</p>
            <p class="text-xs text-slate-500">{{ req.requester_position || '' }}</p>
            <p v-if="req.division_name" class="text-xs text-slate-400">{{ req.division_name }}</p>
            <span v-if="req.type" class="mt-1 inline-block rounded-full bg-slate-100 px-2 py-px text-[10px] font-medium text-slate-600">{{ req.type }}</span>
          </td>
          <td class="px-4 py-3 max-w-xs">
            <p class="truncate font-medium text-slate-800" :title="req.destination">{{ req.destination || '—' }}</p>
            <p class="line-clamp-2 text-xs text-slate-500" :title="req.purpose">{{ req.purpose || '—' }}</p>
          </td>
          <td class="px-4 py-3 whitespace-nowrap">
            <p class="text-xs text-slate-700"><span class="text-slate-400">Filed</span> {{ req.filed_label || '—' }}</p>
            <p v-if="req.dc_approved_label" class="text-xs text-slate-700"><span class="text-slate-400">Chief OK</span> {{ req.dc_approved_label }}</p>
            <p class="mt-0.5 font-mono text-[11px] text-slate-400">{{ req.controlno || '—' }}</p>
          </td>
          <td class="px-4 py-3">
            <div class="flex items-center justify-end gap-2">
              <AppButton size="sm" variant="secondary" @click="openView(req)">
                <EyeIcon class="h-3.5 w-3.5" /> Review
              </AppButton>
              <AppButton size="sm" variant="success" :disabled="isSubmitting" @click="approveRequest(req)">Approve</AppButton>
              <AppButton size="sm" variant="danger" :disabled="isSubmitting" @click="declineRequest(req)">Decline</AppButton>
            </div>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="req in filteredRequests" :key="req.id" class="space-y-3 p-4">
            <div class="flex items-start gap-3">
              <GatePassDateTile :tile="req.date_tile" :when="req.when" />
              <div class="min-w-0 flex-1">
                <p class="font-semibold text-slate-900">{{ req.date_label || 'No date given' }}</p>
                <p class="text-xs font-medium text-slate-600">{{ req.time_range || '—' }}</p>
                <span v-if="req.when && req.when.key !== 'upcoming'" :class="['mt-1 inline-block rounded-full px-2 py-px text-[10px] font-semibold', eventWhenClass(req.when)]">{{ req.when.label }}</span>
              </div>
              <span v-if="req.type" class="shrink-0 rounded-full bg-slate-100 px-2 py-px text-[10px] font-medium text-slate-600">{{ req.type }}</span>
            </div>
            <div>
              <p class="font-medium text-slate-900">{{ req.requester_name ?? '—' }}</p>
              <p class="text-xs text-slate-500">{{ [req.requester_position, req.division_name].filter(Boolean).join(' · ') }}</p>
            </div>
            <div class="rounded-lg bg-slate-50 px-3 py-2">
              <p class="text-sm font-medium text-slate-800">{{ req.destination || '—' }}</p>
              <p class="text-xs text-slate-500">{{ req.purpose || '—' }}</p>
            </div>
            <p class="text-xs text-slate-400">
              Filed {{ req.filed_label || '—' }}<template v-if="req.dc_approved_label"> · Chief OK {{ req.dc_approved_label }}</template>
              · <span class="font-mono">{{ req.controlno || '—' }}</span>
            </p>
            <div class="flex items-center gap-2">
              <AppButton size="sm" variant="secondary" @click="openView(req)">
                <EyeIcon class="h-3.5 w-3.5" /> Review
              </AppButton>
              <AppButton size="sm" variant="success" :disabled="isSubmitting" @click="approveRequest(req)">Approve</AppButton>
              <AppButton size="sm" variant="danger" :disabled="isSubmitting" @click="declineRequest(req)">Decline</AppButton>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState :title="search ? 'No gate passes match your search' : 'No gate passes waiting for the Campus Director'" />
        </template>

        <template #footer>
          <PaginationControl
            :current-page="currentPage"
            :total-pages="totalPages"
            :total="props.requests?.total ?? 0"
            @prev="goToPage(currentPage - 1)"
            @next="goToPage(currentPage + 1)"
            @page="goToPage" :page-sizes="[10, 15, 25, 50, 100]"
          />
        </template>
      </AppTable>

    </div>

    <!-- Review: everything about the gate pass, with the decision buttons beside it -->
    <AppModal :show="viewModal && !!viewTarget" title="Review gate pass" :subtitle="viewTarget?.controlno || '—'" size="2xl" @close="viewModal = false">
      <template #header>
        <AppBadge :color="statusColor(viewTarget?.status)">{{ viewTarget?.status }}</AppBadge>
      </template>
      <div v-if="viewTarget" class="space-y-4">
        <p v-if="viewTarget.when?.key === 'past'" class="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
          <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
          The gate pass date ({{ viewTarget.date_label }}) has already passed. Approving it now records permission after the fact.
        </p>
        <GatePassDetails :g="viewTarget" />
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="viewModal = false">Close</AppButton>
        <AppButton variant="danger" :disabled="isSubmitting" @click="declineFromView">Decline</AppButton>
        <AppButton variant="success" :disabled="isSubmitting" @click="approveFromView">Approve</AppButton>
      </template>
    </AppModal>

    <DigitalSignaturePin
      :show="showPinModal"
      :hasPin="props.has_pin"
      :signatureUri="props.signature_uri"
      :loading="pinLoading"
      confirmLabel="Sign & Approve"
      @confirm="handlePinConfirm"
      @cancel="handlePinCancel"
    />

  </AdminLayout>
</template>

<script setup>
import { ref, computed } from "vue"
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { EyeIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import GatePassDateTile from '@/Components/GatePass/GatePassDateTile.vue'
import GatePassDetails from '@/Components/GatePass/GatePassDetails.vue'
import { eventWhenClass, statusColor } from '@/Pages/Approvals/inboxFormat.js'
import { confirmAction, promptReason, notifyError, notifySuccess } from '@/Composables/useConfirm'

const props = defineProps({
  requests:      Object,
  filters:       Object,
  stats:         { type: Object,  default: () => ({ total: 0, today: 0, upcoming: 0, past: 0 }) },
  has_pin:       { type: Boolean, default: false },
  signature_uri: { type: String,  default: null },
})

const search       = ref(props.filters?.search ?? '')
const isLoading    = ref(false)
const isSubmitting = ref(false)

const statCards = computed(() => [
  { label: 'Waiting for you',   value: props.stats.total,    hint: 'Needs the Campus Director',  tone: 'text-slate-900',  border: 'border-slate-200' },
  { label: 'For today',         value: props.stats.today,    hint: 'Employee leaves today',          tone: 'text-amber-600',  border: props.stats.today ? 'border-amber-200' : 'border-slate-200' },
  { label: 'Upcoming',          value: props.stats.upcoming, hint: 'Gate pass date is ahead',        tone: 'text-indigo-600', border: 'border-slate-200' },
  { label: 'Date has passed',   value: props.stats.past,     hint: 'Still waiting past its date',    tone: 'text-rose-600',   border: props.stats.past ? 'border-rose-200' : 'border-slate-200' },
])

// ── Filters / paging ──────────────────────────────────────────────────────────
function applyFilters() {
  isLoading.value = true
  router.get(route('gatepass.ocd-approval'), { search: search.value || undefined }, {
    preserveState: true, replace: true,
    only: ['requests', 'filters', 'stats'],
    onFinish: () => { isLoading.value = false },
  })
}

function clearFilters() {
  search.value = ''
  isLoading.value = true
  router.get(route('gatepass.ocd-approval'), {}, {
    preserveState: true, replace: true,
    only: ['requests', 'filters', 'stats'],
    onFinish: () => { isLoading.value = false },
  })
}

function goToPage(pageNum) {
  isLoading.value = true
  router.get(route('gatepass.ocd-approval'), { search: search.value || undefined, page: pageNum }, {
    preserveState: true, replace: true,
    only: ['requests', 'filters', 'stats'],
    onFinish: () => { isLoading.value = false },
  })
}

const currentPage      = computed(() => props.requests?.current_page ?? 1)
const totalPages       = computed(() => props.requests?.last_page ?? 1)
const filteredRequests = computed(() => props.requests?.data ?? [])

// ── Review ────────────────────────────────────────────────────────────────────
const viewModal  = ref(false)
const viewTarget = ref(null)
function openView(req) { viewTarget.value = req; viewModal.value = true }

// ── Approve ───────────────────────────────────────────────────────────────────
const showPinModal    = ref(false)
const pendingApproval = ref(null)
const pinLoading      = ref(false)

function summaryOf(req) {
  return [req.requester_name, req.date_label, req.time_range].filter(Boolean).join(' · ')
}

// From the list: confirm with the facts on screen first, since the row alone is easy to mis-click.
async function approveRequest(req) {
  const ok = await confirmAction({
    title: 'Approve this gate pass?',
    text: summaryOf(req),
    confirmText: 'Approve',
  })
  if (ok) startApprove(req)
}

// From the review panel the approver has just read the details, so go straight to signing.
function approveFromView() {
  const req = viewTarget.value
  viewModal.value = false
  if (req) startApprove(req)
}

function startApprove(req) {
  if (props.has_pin) {
    pendingApproval.value = req
    showPinModal.value = true
    return
  }
  submitApprove(req, null)
}

function handlePinConfirm(pin) {
  showPinModal.value = false
  submitApprove(pendingApproval.value, pin)
}

function handlePinCancel() {
  showPinModal.value = false
  pendingApproval.value = null
}

function firstError(errors, fallback) {
  return errors?.pin ?? errors?.message ?? errors?.reason ?? Object.values(errors ?? {})[0] ?? fallback
}

function submitApprove(req, pin) {
  isSubmitting.value = true
  pinLoading.value = true
  router.post(route('gatepass.ocd-action', req.id), { action: 'approve', pin: pin ?? undefined }, {
    preserveScroll: true,
    onSuccess: () => notifySuccess(`${req.controlno || 'Gate pass'} approved`),
    onError: (errors) => notifyError(firstError(errors, 'Could not approve this gate pass.'), 'Not approved'),
    onFinish: () => { isSubmitting.value = false; pinLoading.value = false; pendingApproval.value = null },
  })
}

// ── Decline ───────────────────────────────────────────────────────────────────
function declineFromView() {
  const req = viewTarget.value
  viewModal.value = false
  if (req) declineRequest(req)
}

async function declineRequest(req) {
  const reason = await promptReason({
    title: 'Decline this gate pass?',
    text: summaryOf(req),
    label: 'Reason',
    placeholder: 'Tell the employee why this is declined…',
    confirmText: 'Decline',
    destructive: true,
  })
  if (reason === null) return

  isSubmitting.value = true
  router.post(route('gatepass.ocd-action', req.id), { action: 'reject', reason }, {
    preserveScroll: true,
    onSuccess: () => notifySuccess(`${req.controlno || 'Gate pass'} declined`),
    onError: (errors) => notifyError(firstError(errors, 'Could not decline this gate pass.'), 'Not declined'),
    onFinish: () => { isSubmitting.value = false },
  })
}
</script>
