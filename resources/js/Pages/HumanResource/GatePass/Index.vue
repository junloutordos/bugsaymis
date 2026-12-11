<template>
  <Head title="Gate Pass" />
  <AdminLayout title="Gate Pass">
    <div class="space-y-6">

      <AppPageHeader
        :title="isDivisionChief ? 'Division Gate Pass Requests' : 'Gate Pass'"
        :subtitle="isDivisionChief ? 'Review pending gate pass requests from your division, and file or manage your own.' : 'Manage your gate pass applications.'"
      >
        <template #actions>
          <AppButton v-if="canManageReturns" variant="secondary" @click="router.visit(route('gatepass.returns.index'))">
            <ClockIcon class="w-4 h-4" /> Returns
          </AppButton>
          <AppButton v-if="ocdQueueCount !== null" variant="secondary" @click="router.visit(route('gatepass.ocd-approval'))">
            <InboxArrowDownIcon class="w-4 h-4" /> OCD review
            <span v-if="ocdQueueCount" class="ml-1 rounded-full bg-indigo-600 px-1.5 py-px text-[10px] font-semibold text-white">{{ ocdQueueCount }}</span>
          </AppButton>
          <AppButton v-if="canFile" @click="openAdd">
            <PlusIcon class="w-4 h-4" /> New Gate Pass
          </AppButton>
        </template>
      </AppPageHeader>

      <UnreturnedBanner :notice="$page.props.unreturned" />

      <!-- Search -->
      <AppFilterBar>
        <input v-model="searchQuery" placeholder="Search by name, control no, destination, purpose…"
               @keydown.enter.prevent="applyFilters"
               class="app-input sm:w-80" />
        <select v-model="activeStatus"
                class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option v-for="s in statusOptions" :key="s.value" :value="s.value">
            {{ s.label }}{{ s.value ? ` (${countByStatus(s.value)})` : '' }}
          </option>
        </select>
        <label class="flex items-center gap-2 text-xs font-semibold text-slate-500">
          <span>From</span>
          <input v-model="dateFrom" type="date" :max="dateTo || undefined" aria-label="Gate pass date from"
                 @keydown.enter.prevent="applyFilters"
                 class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
        <label class="flex items-center gap-2 text-xs font-semibold text-slate-500">
          <span>To</span>
          <input v-model="dateTo" type="date" :min="dateFrom || undefined" aria-label="Gate pass date to"
                 @keydown.enter.prevent="applyFilters"
                 class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
        <template #actions>
          <AppButton size="sm" @click="applyFilters">Search</AppButton>
          <AppButton v-if="searchQuery || activeStatus || dateFrom || dateTo" size="sm" variant="secondary" @click="clearFilters">Clear</AppButton>
        </template>
      </AppFilterBar>

      <!-- Table -->
      <AppTable :is-empty="!paginated.length" :skeleton-cols="isSelf ? 7 : 8">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Control No.</th>
            <th v-if="!isSelf" class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Employee</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Type</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Gate pass date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Destination</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Purpose</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
            <th class="px-4 py-3"></th>
          </tr>
        </template>

        <tr v-for="r in paginated" :key="r.id" class="hover:bg-indigo-50/40">
          <td class="px-4 py-3 font-mono text-xs text-slate-600">{{ r.controlno || '—' }}</td>
          <td v-if="!isSelf" class="px-4 py-3">
            <p class="font-medium text-slate-800">{{ r.name || '—' }}</p>
            <p class="text-xs text-slate-400">{{ r.position || '' }}</p>
          </td>
          <td class="px-4 py-3 text-slate-700">{{ r.gatepass_type || '—' }}</td>
          <td class="px-4 py-3">
            <div class="flex items-center gap-3">
              <GatePassDateTile :tile="r.g?.date_tile" :when="isOpenRequest(r) ? r.g?.when : null" />
              <div class="min-w-0 whitespace-nowrap">
                <p class="font-medium text-slate-800">{{ r.g?.date_label || r.gatepass_date || '—' }}</p>
                <p class="text-xs text-slate-500">{{ r.g?.time_range || '—' }}</p>
                <p v-if="r.actual_timeout || r.actual_timein" class="text-xs font-medium text-success-600">
                  Actual: {{ r.actual_timeout || '—' }} → {{ r.actual_timein || '—' }}
                </p>
              </div>
            </div>
          </td>
          <td class="px-4 py-3 text-slate-700 max-w-[160px] truncate">{{ r.destination || '—' }}</td>
          <td class="px-4 py-3 text-slate-600 max-w-[200px] truncate">{{ r.purpose || '—' }}</td>
          <td class="px-4 py-3">
            <div class="flex items-center gap-1.5">
              <AppBadge :color="statusColor(r.status)">{{ statusLabel(r.status) || '—' }}</AppBadge>
              <AppBadge v-if="r.cancellation_status === 'pending'" color="amber">Cancellation Pending</AppBadge>
            </div>
          </td>
          <td class="px-4 py-3">
            <div class="flex items-center gap-1">
              <!-- Division Chief actions — only on someone else's gate pass in a division I chief -->
              <!-- Unit Head actions (QMS 4.10): check and sign before it goes to the Division Chief -->
              <template v-if="r.is_my_unit_head">
                <AppButton size="sm" variant="success" @click="recommendUH(r)">Recommend</AppButton>
                <AppButton size="sm" variant="danger" @click="openDecline(r, 'unit_head')">Decline</AppButton>
              </template>
              <template v-else-if="r.is_my_division">
                <template v-if="r.status === 'Pending'">
                  <AppButton size="sm" variant="success" @click="approveDC(r)">Approve</AppButton>
                  <AppButton size="sm" variant="danger" @click="openDecline(r)">Decline</AppButton>
                </template>
                <template v-if="r.cancellation_status === 'pending'">
                  <AppButton size="sm" variant="success" @click="openCancellationDecision(r, 'approve')">Approve Cancellation</AppButton>
                  <AppButton size="sm" variant="danger" @click="openCancellationDecision(r, 'reject')">Decline</AppButton>
                </template>
              </template>

              <!-- Owner / HR / Admin actions (a chief gets these on their own gate passes) -->
              <template v-else>
                <AppIconButton intent="edit" v-if="['Pending', 'Unit Head Pending'].includes(r.status) && (r.is_own || isAdmin)" label="Edit gate pass" @click="openEdit(r)" />
                <AppIconButton v-if="canRecordActualTime && !r.is_own && isFinalApproved(r)" label="Record actual time" variant="success" @click="openActual(r)">
                  <ClockIcon class="w-4 h-4" />
                </AppIconButton>
                <AppIconButton intent="print" v-if="isFinalApproved(r)" label="Gate pass PDF" @click="printGatepass(r)" />
                <AppIconButton intent="delete" v-if="r.status === 'Pending' && isAdmin" label="Delete gate pass" @click="confirmDelete(r)" />
                <AppIconButton v-if="r.is_own && r.cancellation_status === 'pending'" label="Withdraw cancellation request" @click="withdrawCancellation(r)">
                  <ArrowUturnLeftIcon class="w-4 h-4" />
                </AppIconButton>
                <AppIconButton v-else-if="(r.is_own || isForceCanceller) && isCancellable(r)" :label="r.is_own && !isForceCanceller ? 'Request cancellation' : 'Cancel gate pass'" variant="danger" @click="confirmCancellation(r)">
                  <XCircleIcon class="w-4 h-4" />
                </AppIconButton>
              </template>

              <!-- View detail button for everyone -->
              <AppIconButton intent="view" label="View gate pass detail" @click="openView(r)" />
            </div>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="r in paginated" :key="r.id" class="p-4 space-y-2">
            <div class="flex items-start justify-between gap-2">
              <div class="flex min-w-0 items-start gap-3">
                <GatePassDateTile :tile="r.g?.date_tile" :when="isOpenRequest(r) ? r.g?.when : null" />
                <div class="min-w-0">
                  <p class="font-mono text-xs text-slate-500">{{ r.controlno || '—' }}</p>
                  <p v-if="!isSelf" class="font-medium text-slate-800">{{ r.name || '—' }}</p>
                  <p class="text-sm text-slate-700">{{ r.gatepass_type || '—' }} &middot; {{ r.g?.date_label || r.gatepass_date || '—' }}</p>
                </div>
              </div>
              <div class="flex items-center gap-1.5">
                <AppBadge :color="statusColor(r.status)">{{ statusLabel(r.status) || '—' }}</AppBadge>
                <AppBadge v-if="r.cancellation_status === 'pending'" color="amber">Cancellation Pending</AppBadge>
              </div>
            </div>
            <p class="text-xs text-slate-500">{{ r.g?.time_range || '—' }}</p>
            <p v-if="r.actual_timeout || r.actual_timein" class="text-xs text-success-600 font-medium">
              Actual: {{ r.actual_timeout || '—' }} → {{ r.actual_timein || '—' }}
            </p>
            <p class="text-xs text-slate-600 truncate">{{ r.destination || '—' }}</p>
            <div class="flex flex-wrap items-center gap-2 pt-1">
              <!-- Unit Head actions (QMS 4.10): check and sign before it goes to the Division Chief -->
              <template v-if="r.is_my_unit_head">
                <AppButton size="sm" variant="success" @click="recommendUH(r)">Recommend</AppButton>
                <AppButton size="sm" variant="danger" @click="openDecline(r, 'unit_head')">Decline</AppButton>
              </template>
              <template v-else-if="r.is_my_division">
                <template v-if="r.status === 'Pending'">
                  <AppButton size="sm" variant="success" @click="approveDC(r)">Approve</AppButton>
                  <AppButton size="sm" variant="danger" @click="openDecline(r)">Decline</AppButton>
                </template>
                <template v-if="r.cancellation_status === 'pending'">
                  <AppButton size="sm" variant="success" @click="openCancellationDecision(r, 'approve')">Approve Cancellation</AppButton>
                  <AppButton size="sm" variant="danger" @click="openCancellationDecision(r, 'reject')">Decline</AppButton>
                </template>
              </template>
              <template v-else>
                <AppIconButton intent="edit" v-if="['Pending', 'Unit Head Pending'].includes(r.status) && (r.is_own || isAdmin)" label="Edit gate pass" @click="openEdit(r)" />
                <AppIconButton v-if="canRecordActualTime && !r.is_own && isFinalApproved(r)" label="Record actual time" variant="success" @click="openActual(r)">
                  <ClockIcon class="w-4 h-4" />
                </AppIconButton>
                <AppIconButton intent="print" v-if="isFinalApproved(r)" label="Gate pass PDF" @click="printGatepass(r)" />
                <AppIconButton intent="delete" v-if="r.status === 'Pending' && isAdmin" label="Delete gate pass" @click="confirmDelete(r)" />
                <AppIconButton v-if="r.is_own && r.cancellation_status === 'pending'" label="Withdraw cancellation request" @click="withdrawCancellation(r)">
                  <ArrowUturnLeftIcon class="w-4 h-4" />
                </AppIconButton>
                <AppIconButton v-else-if="(r.is_own || isForceCanceller) && isCancellable(r)" :label="r.is_own && !isForceCanceller ? 'Request cancellation' : 'Cancel gate pass'" variant="danger" @click="confirmCancellation(r)">
                  <XCircleIcon class="w-4 h-4" />
                </AppIconButton>
              </template>
              <AppIconButton intent="view" label="View gate pass detail" @click="openView(r)" />
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState title="No gate passes found" />
        </template>

        <template #footer>
          <PaginationControl
            :current-page="currentPage"
            :total-pages="totalPages"
            :total="filtered.length"
            @prev="goToPage(currentPage - 1)"
            @next="goToPage(currentPage + 1)"
            @page="goToPage" :per-page="perPage" :page-sizes="[10, 15, 25, 50, 100]" @per-page="perPage = $event; currentPage = 1"
          />
        </template>
      </AppTable>

    </div>

    <!-- Add / Edit Modal -->
    <AppModal :show="formModal" :title="editingId ? 'Edit Gate Pass' : 'New Gate Pass'" size="lg" @close="formModal = false">
      <div class="space-y-4">
        <div>
          <label class="app-label">Type <span class="text-danger-500">*</span></label>
          <select v-model="form.gatepass_type"
                  class="app-input">
            <option value="">— Select type —</option>
            <option value="Official Business">Official Business</option>
            <option value="Personal">Personal</option>
            <option value="Official Time">Official Time</option>
          </select>
        </div>
        <div>
          <label class="app-label">Date <span class="text-danger-500">*</span></label>
          <input v-model="form.gatepass_date" type="date" :min="todayDate"
                 class="app-input" />
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Time Out</label>
            <input v-model="form.gatepass_timeout" type="time"
                   class="app-input" />
          </div>
          <div>
            <label class="app-label">Time In (Return)</label>
            <input v-model="form.gatepass_timein" type="time"
                   class="app-input" />
          </div>
        </div>
        <div>
          <label class="app-label">Destination <span class="text-danger-500">*</span></label>
          <input v-model="form.destination" type="text" placeholder="Where are you going?"
                 class="app-input" />
        </div>
        <div>
          <label class="app-label">Purpose <span class="text-danger-500">*</span></label>
          <textarea v-model="form.purpose" rows="3" placeholder="Reason for leaving…"
                    class="app-input resize-none"></textarea>
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="formModal = false">Cancel</AppButton>
        <AppButton :loading="saving" @click="editingId ? saveForm() : openPinModal()">
          {{ editingId ? 'Update' : 'Submit' }}
        </AppButton>
      </template>
    </AppModal>

    <!-- Decline Modal -->
    <AppModal :show="declineModal" :title="declineBy === 'unit_head' ? 'Decline Gate Pass (Unit Head)' : 'Decline Gate Pass'" @close="declineModal = false">
      <p class="text-sm text-slate-600 mb-3">
        Declining gate pass <span class="font-medium">{{ declineTarget?.controlno }}</span> for <span class="font-medium">{{ declineTarget?.name }}</span>.
      </p>
      <label class="app-label">Reason <span class="text-danger-500">*</span></label>
      <textarea v-model="declineReason" rows="3" placeholder="Provide a reason for declining…"
                class="app-input resize-none"></textarea>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="declineModal = false">Cancel</AppButton>
        <AppButton variant="danger" :loading="saving" :disabled="!declineReason.trim()" @click="submitDecline">
          Confirm Decline
        </AppButton>
      </template>
    </AppModal>

    <!-- View Detail Modal -->
    <AppModal :show="viewModal && !!viewTarget" title="Gate Pass Detail" :subtitle="viewTarget?.controlno || '—'" size="2xl" @close="viewModal = false">
      <template #header>
        <AppBadge :color="statusColor(viewTarget?.status)">{{ statusLabel(viewTarget?.status) }}</AppBadge>
      </template>
      <GatePassDetails v-if="viewTarget?.g" :g="{ ...viewTarget.g, remarks: viewTarget.remarks || viewTarget.g.remarks }"
                       :actual="{ timeout: viewTarget.actual_timeout, timein: viewTarget.actual_timein }" />
      <template #footer>
        <AppButton v-if="isFinalApproved(viewTarget)" variant="secondary" @click="printGatepass(viewTarget)">
          <PrinterIcon class="w-4 h-4" /> PDF
        </AppButton>
        <AppButton variant="secondary" @click="viewModal = false">Close</AppButton>
      </template>
    </AppModal>

    <!-- Record Actual Time Modal -->
    <AppModal :show="actualModal && !!actualTarget" title="Record Actual Time" :subtitle="actualTarget ? `${actualTarget.name} — ${actualTarget.controlno}` : ''" size="sm" @close="actualModal = false">
      <div class="space-y-4">
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Actual Time Out</label>
            <input v-model="actualForm.actual_timeout" type="time"
                   class="app-input font-mono" />
          </div>
          <div>
            <label class="app-label">Actual Time In <span class="font-normal normal-case text-slate-400">(optional)</span></label>
            <input v-model="actualForm.actual_timein" type="time"
                   class="app-input font-mono" />
          </div>
        </div>
        <p v-if="!actualForm.actual_timein && actualTarget?.gatepass_timein" class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
          Left blank, the applied time in <span class="font-mono font-semibold">{{ actualTarget.gatepass_timein }}</span> counts as the return time.
        </p>
        <p class="text-xs text-slate-400">
          Requested: <span class="font-mono font-medium text-slate-600">{{ actualTarget?.gatepass_timeout || '—' }} → {{ actualTarget?.gatepass_timein || '—' }}</span>
        </p>
      </div>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="actualModal = false">Cancel</AppButton>
        <AppButton variant="success" :loading="saving" @click="submitActual">Save</AppButton>
      </template>
    </AppModal>

    <!-- Delete Confirm Modal -->
    <AppModal :show="!!deleteTarget" title="Delete Gate Pass" size="sm" @close="deleteTarget = null">
      <p class="text-sm text-slate-600">Remove gate pass <strong>{{ deleteTarget?.controlno }}</strong>? This cannot be undone.</p>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="deleteTarget = null">Cancel</AppButton>
        <AppButton variant="danger" :loading="saving" @click="doDelete">Delete</AppButton>
      </template>
    </AppModal>

    <!-- Request Cancellation Modal -->
    <AppModal :show="cancelRequestModal" :title="isForceCanceller ? 'Cancel Gate Pass' : 'Request Cancellation'" @close="cancelRequestModal = false">
      <p class="text-sm text-slate-600 mb-3">
        {{ isForceCanceller
          ? 'This cancels the gate pass immediately.'
          : 'Your Division Chief will need to approve this before the gate pass is cancelled.' }}
        <span class="font-medium">{{ cancelRequestTarget?.controlno }}</span>
      </p>
      <label class="app-label">Reason <span class="text-danger-500">*</span></label>
      <textarea v-model="cancelRequestReason" rows="3" placeholder="Why is this gate pass being cancelled…"
                class="app-input resize-none"></textarea>
      <p class="mt-1 text-xs text-slate-500">At least {{ MIN_CANCEL_TEXT }} characters.</p>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="cancelRequestModal = false">Back</AppButton>
        <AppButton variant="danger" :loading="saving" :disabled="!cancelRequestValid" @click="submitCancellationRequest">
          {{ isForceCanceller ? 'Cancel Gate Pass' : 'Request Cancellation' }}
        </AppButton>
      </template>
    </AppModal>

    <!-- Decide Cancellation Request Modal -->
    <AppModal :show="cancellationDecisionModal" :title="cancellationDecisionAction === 'approve' ? 'Approve Cancellation Request' : 'Decline Cancellation Request'" @close="cancellationDecisionModal = false">
      <p class="text-sm text-slate-600 mb-3">
        <template v-if="cancellationDecisionAction === 'approve'">
          Approving the cancellation request for <span class="font-medium">{{ cancellationDecisionTarget?.controlno }}</span>. The gate pass will be cancelled.
        </template>
        <template v-else>
          Declining the cancellation request for <span class="font-medium">{{ cancellationDecisionTarget?.controlno }}</span>. The gate pass remains in effect.
        </template>
      </p>
      <label class="app-label">Remarks <span class="text-danger-500">*</span></label>
      <textarea v-model="cancellationDecisionRemarks" rows="3"
                :placeholder="cancellationDecisionAction === 'approve' ? 'Why is this cancellation being approved…' : 'Why is this cancellation request being declined…'"
                class="app-input resize-none"></textarea>
      <p class="mt-1 text-xs text-slate-500">At least {{ MIN_CANCEL_TEXT }} characters.</p>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="cancellationDecisionModal = false">Back</AppButton>
        <AppButton :variant="cancellationDecisionAction === 'approve' ? 'success' : 'danger'" :loading="saving" :disabled="!cancellationDecisionValid" @click="submitCancellationDecision">
          {{ cancellationDecisionAction === 'approve' ? 'Confirm Approval' : 'Confirm Decline' }}
        </AppButton>
      </template>
    </AppModal>

    <DigitalSignaturePin
      :show="showDcPin"
      :hasPin="hasPin"
      :signatureUri="signatureUri"
      :loading="dcPinLoading"
      confirmLabel="Sign & Approve"
      @confirm="handleDcPinConfirm"
      @cancel="showDcPin = false"
    />
    <DigitalSignaturePin
      :show="showUhPin"
      :hasPin="hasPin"
      :signatureUri="signatureUri"
      :loading="uhPinLoading"
      confirmLabel="Sign & Recommend"
      @confirm="handleUhPinConfirm"
      @cancel="showUhPin = false"
    />
    <DigitalSignaturePin
      :show="showSubmitPin"
      :hasPin="hasPin"
      :signatureUri="signatureUri"
      :loading="pinLoading"
      confirmLabel="Sign & Submit"
      @confirm="handlePinConfirm"
      @cancel="handlePinCancel"
    />
  </AdminLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Head, usePage, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, PencilSquareIcon, TrashIcon, PrinterIcon, EyeIcon, ClockIcon, XCircleIcon, ArrowUturnLeftIcon, InboxArrowDownIcon } from '@heroicons/vue/24/outline'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { confirmAction, notifyError, errorMessage } from '@/Composables/useConfirm'
import GatePassDateTile from '@/Components/GatePass/GatePassDateTile.vue'
import GatePassDetails from '@/Components/GatePass/GatePassDetails.vue'
import UnreturnedBanner from '@/Components/GatePass/UnreturnedBanner.vue'
import PaginationControl from '@/Components/PaginationControl.vue'

const page        = usePage()
const rows        = computed(() => page.props.rows ?? [])
const hasPin      = computed(() => page.props.hasPin ?? false)
const signatureUri = computed(() => page.props.signatureUri ?? null)
const currentUser = computed(() => page.props.auth?.user ?? {})
// Every row is the viewer's own → the Employee column is redundant.
const isSelf      = computed(() => rows.value.length > 0 && rows.value.every(r => r.is_own))
// Server-computed: the viewer is the chief of at least one division (not a role-name check —
// users hold several roles at once).
const isDivisionChief = computed(() => page.props.isDivisionChief ?? false)
const isAdmin     = computed(() => (currentUser.value.roleNames ?? []).includes('Administrator'))
// Any active employee may file their own gate pass, whatever approver roles they also hold.
const canFile     = computed(() => currentUser.value.isEmployee ?? false)
const canManageReturns = computed(() => currentUser.value.permissions?.includes('hr.gatepass.returns.manage') ?? false)
const canRecordActualTime = computed(() => canManageReturns.value || (currentUser.value.permissions?.includes('hr.gatepass.approve') ?? false))
const isForceCanceller = computed(() => page.props.isForceCanceller ?? false)
// Set only for the OCD / Administrator: how many gate passes are waiting for them.
const ocdQueueCount = computed(() => page.props.ocdQueueCount ?? null)

// "Today" / "Past" only mean something while the pass can still be used; a declined or cancelled one is just history.
// Final approval: Division Chief / Campus Director signed (QMS 4.10). 'OCD Approved' is the legacy final status.
const isFinalApproved = (r) => ['Approved', 'OCD Approved'].includes(r?.status)
const isOpenRequest = (r) => ['Unit Head Pending', 'Pending', 'Division Approved', 'Approved', 'OCD Approved'].includes(r.status)

const NON_CANCELLABLE_STATUSES = ['Unit Head Declined', 'Division Declined', 'OCD Declined', 'Cancelled']
function isCancellable(r) {
  return !NON_CANCELLABLE_STATUSES.includes(r.status)
}

// Gate passes can only be filed/edited for today or a future date — never
// the past. Used as the native date-input's `min` so the browser's own
// picker won't offer earlier dates (server also enforces this).
const todayDate = computed(() => new Date().toLocaleDateString('en-CA')) // en-CA => YYYY-MM-DD

// 'Division Approved' means the pass is now waiting for the Campus Director (a Division Chief's own request, or an
// older pass); show that on screen. The stored value and the filter keep the real status.
const statusLabel = (status) => (status === 'Division Approved' ? 'For Campus Director' : status)

// ── Status badge color mapping ────────────────────────────────────────────────
function statusColor(status) {
  const map = {
    'Unit Head Pending':  'amber',
    'Pending':            'amber',
    'Division Approved':  'green',
    'Approved':           'green',
    'OCD Approved':       'green',
    'Unit Head Declined': 'red',
    'Division Declined':  'red',
    'OCD Declined':       'red',
    'Cancelled':          'slate',
  }
  return map[status] ?? 'slate'
}

// ── Filters ──────────────────────────────────────────────────────────────────
const statusOptions = [
  { value: '',                  label: 'All' },
  { value: 'Unit Head Pending', label: 'Unit Head Pending' },
  { value: 'Pending',           label: 'Pending' },
  { value: 'Approved',          label: 'Approved' },
  { value: 'Division Approved', label: 'For Campus Director' },
  { value: 'OCD Approved',      label: 'OCD Approved' },
  { value: 'Unit Head Declined', label: 'Unit Head Declined' },
  { value: 'Division Declined', label: 'Div. Declined' },
  { value: 'OCD Declined',      label: 'OCD Declined' },
  { value: 'Cancelled',         label: 'Cancelled' },
]
const activeStatus = ref('')
const searchQuery  = ref('')
const appliedStatus = ref('')
const appliedSearch = ref('')
const dateFrom = ref('')
const dateTo = ref('')
const appliedFrom = ref('')
const appliedTo = ref('')
const currentPage  = ref(1)
const perPage = ref(10)

function countByStatus(status) {
  return rows.value.filter(r => r.status === status).length
}

const filtered = computed(() => {
  let list = rows.value
  if (appliedStatus.value) list = list.filter(r => r.status === appliedStatus.value)
  if (appliedFrom.value || appliedTo.value) {
    // g.date is the server-parsed ISO date (legacy gatepass_date strings vary).
    list = list.filter(r => {
      const d = r.g?.date
      if (!d) return false
      return (!appliedFrom.value || d >= appliedFrom.value) && (!appliedTo.value || d <= appliedTo.value)
    })
  }
  const q = appliedSearch.value.trim().toLowerCase()
  if (q) {
    list = list.filter(r =>
      [r.controlno, r.name, r.gatepass_type, r.destination, r.purpose, r.status, r.g?.date, r.g?.date_label, r.gatepass_date]
        .join(' ').toLowerCase().includes(q)
    )
  }
  return list
})

const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / perPage.value)))
const paginated  = computed(() => {
  const start = (currentPage.value - 1) * perPage.value
  return filtered.value.slice(start, start + perPage.value)
})

function applyFilters() {
  appliedSearch.value = searchQuery.value
  appliedStatus.value = activeStatus.value
  appliedFrom.value = dateFrom.value
  appliedTo.value = dateTo.value
  currentPage.value = 1
}

function clearFilters() {
  searchQuery.value = ''
  activeStatus.value = ''
  appliedSearch.value = ''
  appliedStatus.value = ''
  dateFrom.value = ''
  dateTo.value = ''
  appliedFrom.value = ''
  appliedTo.value = ''
  currentPage.value = 1
}

function goToPage(page) {
  currentPage.value = Math.min(Math.max(Number(page) || 1, 1), totalPages.value)
}

// ── Add / Edit form ───────────────────────────────────────────────────────────
const formModal = ref(false)
const editingId = ref(null)
const saving    = ref(false)
const form      = ref({ gatepass_type: '', gatepass_date: '', gatepass_timeout: '', gatepass_timein: '', destination: '', purpose: '' })

// Without `Accept: application/json` a refusal (e.g. wrong signature PIN) comes back as a redirect that
// fetch() follows to a 200 page, so it looks saved when nothing was.
const jsonHeaders = () => ({
  'Content-Type': 'application/json',
  'Accept': 'application/json',
  'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
})

const showSubmitPin = ref(false)
const pinLoading = ref(false)

const openPinModal = () => { showSubmitPin.value = true }
const handlePinCancel = () => { showSubmitPin.value = false }
const handlePinConfirm = async (pin) => {
  form.value.pin = pin || null
  showSubmitPin.value = false
  await saveForm()
}

function openAdd() {
  editingId.value = null
  form.value = { gatepass_type: '', gatepass_date: '', gatepass_timeout: '', gatepass_timein: '', destination: '', purpose: '' }
  formModal.value = true
}

function openEdit(r) {
  editingId.value = r.id
  form.value = {
    gatepass_type:    r.gatepass_type    ?? '',
    gatepass_date:    r.gatepass_date    ?? '',
    gatepass_timeout: r.gatepass_timeout ?? '',
    gatepass_timein:  r.gatepass_timein  ?? '',
    destination:      r.destination      ?? '',
    purpose:          r.purpose          ?? '',
  }
  formModal.value = true
}

async function saveForm() {
  if (saving.value) return
  saving.value = true
  const url    = editingId.value ? `/hr/gatepass/${editingId.value}` : '/hr/gatepass'
  const method = editingId.value ? 'PUT' : 'POST'
  try {
    const res = await fetch(url, {
      method,
      headers: jsonHeaders(),
      body: JSON.stringify(form.value),
    })
    if (res.ok) {
      formModal.value = false
      router.reload({ only: ['rows'] })
    } else {
      const data = await res.json().catch(() => ({}))
      notifyError(errorMessage({ data }, 'Save failed'), 'Could not save')
    }
  } catch (e) { notifyError(e.message || 'Save failed', 'Could not save') }
  finally { saving.value = false }
}

// ── Delete ────────────────────────────────────────────────────────────────────
const deleteTarget = ref(null)
function confirmDelete(r) { deleteTarget.value = r }
async function doDelete() {
  if (saving.value) return
  saving.value = true
  try {
    const res = await fetch(`/hr/gatepass/${deleteTarget.value.id}`, {
      method: 'DELETE',
      headers: jsonHeaders(),
    })
    if (res.ok) {
      deleteTarget.value = null
      router.reload({ only: ['rows'] })
    } else {
      const body = await res.json().catch(() => ({}))
      notifyError(body.message || `Delete failed (HTTP ${res.status}).`, 'Could not delete')
    }
  } catch (e) { notifyError(e.message || 'Delete failed', 'Could not delete') }
  finally { saving.value = false }
}

// ── Division Chief approve (signs with the PIN) ───────────────────────────────
const showDcPin    = ref(false)
const dcPinLoading = ref(false)
const dcTarget     = ref(null)

async function approveDC(r) {
  if (saving.value) return
  const ok = await confirmAction({
    title: 'Approve this gate pass?',
    text: [r.name, r.g?.date_label, r.g?.time_range].filter(Boolean).join(' · '),
    confirmText: 'Approve',
  })
  if (!ok) return
  dcTarget.value = r
  showDcPin.value = true
}

async function handleDcPinConfirm(pin) {
  if (saving.value || !dcTarget.value) return
  saving.value = true
  dcPinLoading.value = true
  try {
    const res = await fetch(`/hr/gatepass/${dcTarget.value.id}`, {
      method: 'PUT',
      headers: jsonHeaders(),
      body: JSON.stringify({ status: 'Division Approved', date_time_approved: new Date().toISOString(), pin: pin || null }),
    })
    if (res.ok) {
      showDcPin.value = false
      router.reload({ only: ['rows'] })
    } else {
      const body = await res.json().catch(() => ({}))
      notifyError(body.message || `Approval failed (HTTP ${res.status}). Please try again.`, 'Not approved')
    }
  } catch (e) { notifyError(e.message || 'Approve failed', 'Not approved') }
  finally { saving.value = false; dcPinLoading.value = false }
}

// ── Unit Head recommend (signs with the PIN) ──────────────────────────────────
const showUhPin   = ref(false)
const uhPinLoading = ref(false)
const uhTarget    = ref(null)

function recommendUH(r) {
  uhTarget.value = r
  showUhPin.value = true
}

async function handleUhPinConfirm(pin) {
  if (saving.value || !uhTarget.value) return
  uhPinLoading.value = true
  saving.value = true
  try {
    const res = await fetch(`/hr/gatepass/${uhTarget.value.id}/unit-head`, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify({ action: 'approve', pin: pin || null }),
    })
    if (res.ok) {
      showUhPin.value = false
      router.reload({ only: ['rows'] })
    } else {
      const body = await res.json().catch(() => ({}))
      notifyError(body.message || `Could not sign (HTTP ${res.status}). Please try again.`, 'Not recommended')
    }
  } catch (e) { notifyError(e.message || 'Could not sign', 'Not recommended') }
  finally { saving.value = false; uhPinLoading.value = false }
}

// ── Division Chief decline ────────────────────────────────────────────────────
const declineModal  = ref(false)
const declineTarget = ref(null)
const declineReason = ref('')
const declineBy     = ref('division_chief') // or 'unit_head'

function openDecline(r, by = 'division_chief') {
  declineTarget.value = r
  declineReason.value = ''
  declineBy.value     = by
  declineModal.value  = true
}

async function submitDecline() {
  if (!declineReason.value.trim() || saving.value) return
  saving.value = true
  const byUnitHead = declineBy.value === 'unit_head'
  try {
    const res = await fetch(byUnitHead ? `/hr/gatepass/${declineTarget.value.id}/unit-head` : `/hr/gatepass/${declineTarget.value.id}`, {
      method: byUnitHead ? 'POST' : 'PUT',
      headers: jsonHeaders(),
      body: JSON.stringify(byUnitHead
        ? { action: 'reject', reason: declineReason.value }
        : { status: 'Division Declined', decline_reason: declineReason.value, date_time_declined: new Date().toISOString() }),
    })
    if (res.ok) {
      declineModal.value = false
      router.reload({ only: ['rows'] })
    } else {
      const body = await res.json().catch(() => ({}))
      notifyError(body.message || `Decline failed (HTTP ${res.status}). Please try again.`, 'Not declined')
    }
  } catch (e) { notifyError(e.message || 'Decline failed', 'Not declined') }
  finally { saving.value = false }
}

// ── View detail ───────────────────────────────────────────────────────────────
const viewModal  = ref(false)
const viewTarget = ref(null)
function openView(r) { viewTarget.value = r; viewModal.value = true }

// ── Record Actual Times (Admin/HR only) ───────────────────────────────────────
const actualModal  = ref(false)
const actualTarget = ref(null)
const actualForm   = ref({ actual_timeout: '', actual_timein: '' })

function openActual(r) {
  actualTarget.value = r
  actualForm.value = {
    actual_timeout: r.actual_timeout ?? '',
    actual_timein:  r.actual_timein  ?? '',
  }
  actualModal.value = true
}

async function submitActual() {
  if (saving.value) return
  saving.value = true
  try {
    const res = await fetch(`/hr/gatepass/${actualTarget.value.id}`, {
      method: 'PUT',
      headers: jsonHeaders(),
      body: JSON.stringify(actualForm.value),
    })
    if (res.ok) {
      actualModal.value = false
      router.reload({ only: ['rows'] })
    } else {
      const data = await res.json().catch(() => ({}))
      notifyError(errorMessage({ data }, 'Save failed'), 'Could not save')
    }
  } catch (e) { notifyError(e.message || 'Save failed', 'Could not save') }
  finally { saving.value = false }
}

// ── PDF ─────────────────────────────────────────────────────────────────────
function printGatepass(r) {
  window.open(`/hr/gatepass/${r.id}/pdf`, '_blank')
}

// ── Cancellation ──────────────────────────────────────────────────────────────
async function postCancelAction(url, body) {
  if (saving.value) return
  saving.value = true
  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: jsonHeaders(),
      body: JSON.stringify(body),
    })
    if (res.ok) {
      router.reload({ only: ['rows'] })
      return true
    }
    const data = await res.json().catch(() => ({}))
    notifyError(errorMessage({ data }, 'Action failed'), 'Could not complete that')
    return false
  } catch (e) {
    notifyError(e.message || 'Action failed', 'Could not complete that')
    return false
  } finally {
    saving.value = false
  }
}

const MIN_CANCEL_TEXT = 10

const cancelRequestModal  = ref(false)
const cancelRequestTarget = ref(null)
const cancelRequestReason = ref('')
const cancelRequestValid  = computed(() => cancelRequestReason.value.trim().length >= MIN_CANCEL_TEXT)

function confirmCancellation(r) {
  cancelRequestTarget.value = r
  cancelRequestReason.value = ''
  cancelRequestModal.value  = true
}

async function submitCancellationRequest() {
  if (!cancelRequestValid.value) return
  const ok = await postCancelAction(`/hr/gatepass/${cancelRequestTarget.value.id}/cancel/request`, {
    reason: cancelRequestReason.value.trim(),
  })
  if (ok) cancelRequestModal.value = false
}

async function withdrawCancellation(r) {
  const ok = await confirmAction({ title: 'Withdraw this cancellation request?', confirmText: 'Withdraw' })
  if (!ok) return
  await postCancelAction(`/hr/gatepass/${r.id}/cancel/withdraw`, {})
}

const cancellationDecisionModal   = ref(false)
const cancellationDecisionTarget  = ref(null)
const cancellationDecisionAction  = ref('approve')
const cancellationDecisionRemarks = ref('')
const cancellationDecisionValid   = computed(() => cancellationDecisionRemarks.value.trim().length >= MIN_CANCEL_TEXT)

function openCancellationDecision(r, action) {
  cancellationDecisionTarget.value  = r
  cancellationDecisionAction.value  = action
  cancellationDecisionRemarks.value = ''
  cancellationDecisionModal.value   = true
}

async function submitCancellationDecision() {
  if (!cancellationDecisionValid.value) return
  const ok = await postCancelAction(`/hr/gatepass/${cancellationDecisionTarget.value.id}/cancel/decide`, {
    action: cancellationDecisionAction.value,
    remarks: cancellationDecisionRemarks.value.trim(),
  })
  if (ok) cancellationDecisionModal.value = false
}
</script>
