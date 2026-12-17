<template>
  <Head :title="`Leave — ${application.control_no ?? 'Application'}`" />
  <AdminLayout title="Leave Application">
    <div class="max-w-2xl mx-auto space-y-6">

      <!-- Header -->
      <div class="flex items-center justify-between">
        <div>
          <Link :href="route('hr.leave.index')"
                class="text-xs text-slate-400 hover:text-slate-600 mb-1 inline-block">← Back to list</Link>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ application.control_no ?? 'Leave Application' }}</h1>
          <p v-if="application.edited_at" class="mt-0.5 text-xs font-medium text-amber-700">
            Edited on {{ new Date(application.edited_at).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) }}
          </p>
        </div>
        <AppBadge :color="statusColor(application.status)" class="!text-sm !px-3 !py-1">
          {{ statusLabel(application.status) }}
        </AppBadge>
      </div>

      <!-- Flash -->
      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm">
        {{ $page.props.flash.success }}
      </div>
      <div v-if="$page.props.flash?.error" class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-4 py-3 text-sm">
        {{ $page.props.flash.error }}
      </div>

      <div v-for="key in ['warning', 'credit_warning', 'credit_info']" :key="key">
        <p v-if="$page.props.flash?.[key]" class="bg-amber-50 border border-amber-200 text-amber-700 rounded-lg px-4 py-3 text-sm">{{ $page.props.flash[key] }}</p>
      </div>
      <p v-if="$page.props.errors?.revision" class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-4 py-3 text-sm" role="alert">
        {{ $page.props.errors.revision }}
      </p>

      <!-- Declined: who, when and why, where the employee cannot miss it -->
      <div v-if="declined" class="rounded-xl border border-red-200 bg-red-50/60 p-4 sm:p-5" role="alert">
        <p class="text-xs font-semibold uppercase tracking-wide text-red-700">Declined by {{ declined.label }}</p>
        <p v-if="declined.by || declined.at" class="mt-0.5 text-xs text-slate-500">
          <template v-if="declined.by">{{ declined.by }}</template><template v-if="declined.by && declined.at"> · </template><template v-if="declined.at">{{ fmtDate(declined.at) }}</template>
        </p>
        <p v-if="declined.reason" class="mt-3 text-sm leading-relaxed text-slate-800 whitespace-pre-line">{{ declined.reason }}</p>
        <p v-else class="mt-3 text-sm text-slate-600">No reason was recorded for this decision. Please ask the {{ declined.label }}.</p>
        <p v-if="isOwner" class="mt-3 text-xs text-slate-500">You can file a new application if you still need this leave.</p>
      </div>

      <!-- Recall for exigency of service -->
      <RecallBanner v-for="r in recalls" :key="r.id" :recall="r" />
      <div v-if="recallTarget" class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-slate-900">Recall for exigency of service</p>
          <p class="text-xs text-slate-500">Recommend that the Campus Director recalls this employee on duty. Credits for recalled days are restored.</p>
        </div>
        <AppButton variant="secondary" size="sm" @click="recallOpen = true">Recommend recall</AppButton>
      </div>
      <RecallModal :show="recallOpen" :leave="recallTarget" @close="recallOpen = false" />

      <!-- Assign Substitute -->
      <div v-if="application.status === 'approved'" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 space-y-3 shadow-sm">
        <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Assign Substitute</h3>
        <select v-model="substituteForm.substitute_user_id" class="app-input">
          <option value="" disabled>Select a substitute…</option>
          <option v-for="u in eligibleSubstitutes" :key="u.id" :value="u.id">{{ u.name }}</option>
        </select>
        <textarea v-model="substituteForm.notes" placeholder="Handoff notes (optional)" rows="2" class="app-input" />
        <button
          @click="submitSubstitute"
          :disabled="!substituteForm.substitute_user_id || substituteForm.processing"
          class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50"
        >
          Nominate Substitute
        </button>
        <p v-if="substituteForm.errors.substitution" class="text-xs text-danger-500">{{ substituteForm.errors.substitution }}</p>
      </div>

      <!-- Details Card -->
      <AppCard title="Application Details">
        <div class="grid grid-cols-2 gap-x-8 gap-y-3 text-sm">
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Employee</p>
            <p class="font-medium text-slate-800">{{ application.user?.name }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Leave Type</p>
            <p class="font-medium text-slate-800">{{ application.leave_type?.name }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Inclusive Date(s)</p>
            <p class="font-medium text-slate-800">{{ formatLeaveDates(application) }}</p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Days Applied</p>
            <p class="font-medium text-slate-800">{{ application.days_applied }} day(s)</p>
          </div>
          <div v-if="application.filing_label" class="col-span-2">
            <p class="text-xs text-slate-400 mb-0.5">Filing</p>
            <p class="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">
              <ExclamationTriangleIcon class="h-4 w-4 shrink-0" />{{ application.filing_label }}
            </p>
          </div>
          <div>
            <p class="text-xs text-slate-400 mb-0.5">Filed</p>
            <p class="font-medium text-slate-800">{{ fmtDate(application.filed_at) }}</p>
          </div>
          <div v-if="application.leave_details" class="col-span-2">
            <p class="text-xs text-slate-400 mb-0.5">Leave Details</p>
            <p class="font-medium text-slate-800">{{ leaveDetailLabel(application.leave_details) }}
              <span v-if="application.leave_details_specify" class="text-slate-500"> — {{ application.leave_details_specify }}</span>
            </p>
          </div>
          <div v-if="application.reason" class="col-span-2">
            <p class="text-xs text-slate-400 mb-0.5">Reason / Remarks</p>
            <p class="text-slate-700">{{ application.reason }}</p>
          </div>
          <div v-if="application.supporting_document" class="col-span-2">
            <p class="text-xs text-slate-400 mb-0.5">Supporting Document</p>
            <a :href="route('hr.leave.document', application.id)" target="_blank" rel="noopener"
               class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-800 hover:underline">
              <PaperClipIcon class="h-3.5 w-3.5" /> Open supporting document
            </a>
          </div>
        </div>
      </AppCard>

      <!-- Dates dropped from this leave (partial cancellations) -->
      <AppCard v-if="application.partial_cancellations?.length" title="Cancelled Dates">
        <p v-if="application.original_dates?.length" class="text-xs text-slate-500 mb-3">
          Originally filed: {{ application.original_dates.map(fmtYmd).join(', ') }}
          ({{ application.original_days_applied }} day(s)). This leave now covers {{ application.days_applied }} day(s).
        </p>
        <ul class="space-y-3">
          <li v-for="c in application.partial_cancellations" :key="c.id" class="text-sm border-l-2 border-slate-200 pl-3">
            <p class="font-medium text-slate-800">{{ c.dates.map(fmtYmd).join(', ') }}</p>
            <p class="text-xs text-slate-500">
              {{ c.days }} day(s) cancelled<template v-if="Number(c.credits_restored) > 0"> · {{ Number(c.credits_restored) }} day(s) credited back to the leave balance</template><template v-else> · no credits to return</template>
              <template v-if="c.decided_by"> · approved by {{ c.decided_by.name }}</template>
              · {{ fmtDate(c.decided_at) }}
            </p>
            <p v-if="c.reason" class="text-xs text-slate-500 italic">"{{ c.reason }}"</p>
          </li>
        </ul>
      </AppCard>

      <!-- Approval Timeline -->
      <AppCard title="Approval History">
        <div class="space-y-4">
          <!-- Filed -->
          <div class="flex items-start gap-3">
            <div class="w-7 h-7 rounded-full bg-slate-200 flex items-center justify-center text-xs font-bold text-slate-600 shrink-0">1</div>
            <div>
              <p class="text-sm font-medium text-slate-700">Filed by {{ application.user?.name }}</p>
              <p class="text-xs text-slate-400">{{ fmtDate(application.filed_at) }}</p>
            </div>
          </div>

          <!-- Stage 1: HR Officer -->
          <div class="flex items-start gap-3">
            <div class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0"
                 :class="application.hr_officer_id ? 'bg-indigo-100 text-indigo-600' : 'bg-slate-100 text-slate-400'">2</div>
            <div>
              <p class="text-sm font-medium text-slate-700">HR Officer — Certification of Leave Credits</p>
              <template v-if="application.hr_officer_id">
                <p class="text-xs text-slate-600">
                  <span :class="actionClass(application.hr_officer_action)" class="font-semibold capitalize">
                    {{ application.hr_officer_action }}
                  </span>
                  by {{ application.hr_officer?.name }} &bull; {{ fmtDate(application.hr_officer_at) }}
                  <button v-if="missingSignatureStages.includes('hr_officer')" type="button"
                          class="ml-1.5 text-amber-600 hover:text-amber-700 underline text-xs"
                          @click="openResign('hr_officer')">Re-sign</button>
                </p>
                <p v-if="application.hr_officer_remarks" class="text-xs text-slate-500 mt-0.5 italic">"{{ application.hr_officer_remarks }}"</p>
              </template>
              <p v-else class="text-xs text-slate-400">Awaiting HR certification</p>
            </div>
          </div>

          <!-- Stage 2: Academic Unit Head (CID teaching faculty only) -->
          <div v-if="requiresAuh" class="flex items-start gap-3">
            <div class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0"
                 :class="application.auh_id ? 'bg-indigo-100 text-indigo-600' : 'bg-slate-100 text-slate-400'">3</div>
            <div>
              <p class="text-sm font-medium text-slate-700">Academic Unit Head — Recommendation</p>
              <template v-if="application.auh_id">
                <p class="text-xs text-slate-600">
                  <span :class="actionClass(application.auh_action)" class="font-semibold capitalize">
                    {{ application.auh_action }}
                  </span>
                  by {{ application.academic_unit_head?.name }} &bull; {{ fmtDate(application.auh_at) }}
                  <button v-if="missingSignatureStages.includes('academic_unit_head')" type="button"
                          class="ml-1.5 text-amber-600 hover:text-amber-700 underline text-xs"
                          @click="openResign('academic_unit_head')">Re-sign</button>
                </p>
                <p v-if="application.auh_remarks" class="text-xs text-slate-500 mt-0.5 italic">"{{ application.auh_remarks }}"</p>
              </template>
              <p v-else class="text-xs text-slate-400">Awaiting Academic Unit Head recommendation</p>
            </div>
          </div>

          <!-- Stage 3: Division Chief -->
          <div class="flex items-start gap-3">
            <div class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0"
                 :class="application.division_chief_id ? 'bg-indigo-100 text-indigo-600' : 'bg-slate-100 text-slate-400'">{{ requiresAuh ? 4 : 3 }}</div>
            <div>
              <p class="text-sm font-medium text-slate-700">Division Chief — Recommendation</p>
              <template v-if="application.division_chief_id">
                <p class="text-xs text-slate-600">
                  <span :class="actionClass(application.division_chief_action)" class="font-semibold capitalize">
                    {{ application.division_chief_action }}
                  </span>
                  by {{ application.division_chief?.name }} &bull; {{ fmtDate(application.division_chief_at) }}
                  <button v-if="missingSignatureStages.includes('division_chief')" type="button"
                          class="ml-1.5 text-amber-600 hover:text-amber-700 underline text-xs"
                          @click="openResign('division_chief')">Re-sign</button>
                </p>
                <p v-if="application.division_chief_remarks" class="text-xs text-slate-500 mt-0.5 italic">"{{ application.division_chief_remarks }}"</p>
              </template>
              <p v-else-if="application.is_auto_approved || isHeadOfAgency" class="text-xs text-slate-400">Not required (Head of Agency)</p>
              <p v-else class="text-xs text-slate-400">Awaiting Division Chief recommendation</p>
            </div>
          </div>

          <!-- Stage 4: Campus Director -->
          <div class="flex items-start gap-3">
            <div class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0"
                 :class="application.approved_by ? 'bg-indigo-100 text-indigo-600' : 'bg-slate-100 text-slate-400'">{{ requiresAuh ? 5 : 4 }}</div>
            <div>
              <p class="text-sm font-medium text-slate-700">Campus Director — Final Approval</p>
              <template v-if="application.approved_by">
                <p class="text-xs text-slate-600">
                  <span :class="actionClass(application.approval_action)" class="font-semibold capitalize">
                    {{ application.approval_action }}
                  </span>
                  by {{ application.approved_by?.name }} &bull; {{ fmtDate(application.approved_at) }}
                  <button v-if="missingSignatureStages.includes('campus_director')" type="button"
                          class="ml-1.5 text-amber-600 hover:text-amber-700 underline text-xs"
                          @click="openResign('campus_director')">Re-sign</button>
                </p>
                <p v-if="application.approval_remarks" class="text-xs text-slate-500 mt-0.5 italic">"{{ application.approval_remarks }}"</p>
                <p v-if="application.is_auto_approved" class="text-xs text-slate-500 mt-0.5">Automatic approval: no approver above HR certification.</p>
              </template>
              <p v-else-if="isHeadOfAgency" class="text-xs text-slate-400">
                Approved automatically once HR certifies the leave credits (Head of Agency)
              </p>
              <p v-else class="text-xs text-slate-400">
                {{ application.status === 'forwarded' ? 'Awaiting Campus Director approval' : 'Pending' }}
              </p>
            </div>
          </div>
        </div>
      </AppCard>

      <!-- Pending cancellation banner -->
      <div v-if="hasPendingCancellation" class="bg-amber-50 border border-amber-100 text-amber-700 rounded-lg px-4 py-3 text-sm flex items-center justify-between gap-3 flex-wrap">
        <span>
          Cancellation requested{{ application.cancellation_requested_by ? ` by ${application.cancellation_requested_by.name}` : '' }} — awaiting {{ isHeadOfAgency ? 'HR' : 'Division Chief' }} approval.
          <template v-if="application.cancellation_dates?.length">
            Only {{ application.cancellation_dates.map(fmtYmd).join(', ') }} — the rest of the leave stays.
          </template>
          <template v-if="application.cancellation_reason">"{{ application.cancellation_reason }}"</template>
        </span>
        <div class="flex gap-2 shrink-0">
          <AppButton v-if="canDecideCancellation" size="sm" variant="success" @click="openCancellationDecide">Decide</AppButton>
          <AppButton v-if="isOwner" size="sm" variant="secondary" @click="withdrawCancellation">Withdraw</AppButton>
        </div>
      </div>

      <!-- Actions -->
      <div class="flex gap-3 flex-wrap">
        <AppButton v-if="canEdit" as="link" :href="route('hr.leave.edit', application.id)">
          <PencilSquareIcon class="h-4 w-4" />
          Edit
        </AppButton>

        <!-- Cancel (owner) — force-cancels instantly for Administrator/HR, otherwise requests cancellation -->
        <AppButton v-if="canCancel" variant="danger" @click="cancelApp">
          {{ isForceCanceller ? 'Cancel Application' : 'Request Cancellation' }}
        </AppButton>

        <!-- Approve/Reject (Division Chief, AUH, or HR) -->
        <AppButton v-if="canApprove && ['pending','hr_verified','auh_verified','forwarded'].includes(application.status)"
                   @click="approveModal = true">
          Review Application
        </AppButton>

        <!-- Print CS Form 6 — only available once Campus Director has given final approval -->
        <AppButton v-if="application.status === 'approved'"
                   as="a" variant="secondary" :href="route('hr.leave.print', application.id)" target="_blank">
          <PrinterIcon class="h-4 w-4" />
          Print CS Form 6
        </AppButton>
      </div>

      <!-- Request Cancellation Modal -->
      <AppModal :show="cancelRequestModal" :title="isForceCanceller ? 'Cancel Application' : 'Request Cancellation'" @close="cancelRequestModal = false">
        <p class="text-sm text-slate-600 mb-3">
          {{ isForceCanceller
            ? 'This cancels the application immediately.'
            : `Your ${isHeadOfAgency ? 'HR Officer' : 'Division Chief'} will need to approve this before the application is cancelled.` }}
        </p>
        <!-- Cancel the whole leave, or only some of its dates -->
        <div v-if="canPickDates" class="mb-4 space-y-2">
          <label class="flex items-center gap-2 cursor-pointer text-sm text-slate-700">
            <input type="radio" v-model="cancelScope" value="all" class="accent-indigo-600" />
            Cancel the whole application
          </label>
          <label class="flex items-center gap-2 cursor-pointer text-sm text-slate-700">
            <input type="radio" v-model="cancelScope" value="selected" class="accent-indigo-600" />
            Cancel only some dates
          </label>
          <div v-if="cancelScope === 'selected'" class="ml-6 rounded-lg border border-slate-200 p-3 space-y-1.5">
            <label v-for="d in cancellableDates" :key="d.date" class="flex items-center gap-2 cursor-pointer text-sm text-slate-700">
              <input type="checkbox" v-model="selectedCancelDates" :value="d.date" class="accent-indigo-600" />
              {{ fmtYmd(d.date) }}
              <span v-if="!d.days" class="text-xs text-slate-400">(weekend, no leave day)</span>
            </label>
            <p class="pt-1 text-xs text-slate-500">
              {{ selectedCancelDays }} leave day(s) selected<template v-if="application.status === 'approved'"> — these are credited back to your balance once approved</template>.
              The other dates stay on leave.
            </p>
            <p v-if="cancelRequestForm.errors.dates" class="text-xs text-danger-500">{{ cancelRequestForm.errors.dates }}</p>
          </div>
        </div>
        <p v-else-if="partialCancelBlockedReason && cancellableDates.length > 1" class="mb-3 text-xs text-slate-500">
          {{ partialCancelBlockedReason }}
        </p>
        <AppTextarea v-model="cancelRequestForm.reason" label="Reason" required :rows="3"
                     placeholder="Why is this leave being cancelled…" :error="cancelRequestForm.errors.reason" />
        <p class="mt-1 text-xs text-slate-500">At least {{ MIN_CANCEL_TEXT }} characters.</p>
        <template #footer>
          <AppButton variant="secondary" @click="cancelRequestModal = false">Back</AppButton>
          <AppButton variant="danger" :loading="cancelRequestForm.processing" :disabled="!cancelRequestValid || !cancelSelectionValid" @click="submitCancelRequest">
            {{ isForceCanceller ? 'Cancel Application' : 'Request Cancellation' }}
          </AppButton>
        </template>
      </AppModal>

      <!-- Decide Cancellation Modal -->
      <AppModal :show="cancellationDecideModal" title="Decide Cancellation Request" @close="cancellationDecideModal = false">
        <div class="space-y-4">
          <p v-if="application.cancellation_dates?.length" class="rounded-lg bg-amber-50 border border-amber-100 px-3 py-2 text-sm text-amber-800">
            Only these dates are to be cancelled: {{ application.cancellation_dates.map(fmtYmd).join(', ') }}.
            The rest of the leave stays, and the credits for these dates are returned.
          </p>
          <div>
            <label class="app-label">Decision</label>
            <div class="flex gap-3">
              <label class="flex items-center gap-2 cursor-pointer">
                <input type="radio" v-model="cancellationDecideForm.action" value="approve" class="accent-indigo-600" />
                <span class="text-sm text-slate-700">Approve — {{ application.cancellation_dates?.length ? 'cancel these dates' : 'cancel the application' }}</span>
              </label>
              <label class="flex items-center gap-2 cursor-pointer">
                <input type="radio" v-model="cancellationDecideForm.action" value="reject" class="accent-indigo-600" />
                <span class="text-sm text-slate-700">Reject — keep the application active</span>
              </label>
            </div>
          </div>
          <AppTextarea v-model="cancellationDecideForm.remarks" label="Remarks" required :rows="3"
                       placeholder="Why are you approving or rejecting this request…" :error="cancellationDecideForm.errors.remarks" />
          <p class="-mt-2 text-xs text-slate-500">At least {{ MIN_CANCEL_TEXT }} characters.</p>
        </div>
        <template #footer>
          <AppButton variant="secondary" @click="cancellationDecideModal = false">Cancel</AppButton>
          <AppButton :loading="cancellationDecideForm.processing" :disabled="!cancellationDecideValid" @click="submitCancellationDecide">Submit</AppButton>
        </template>
      </AppModal>

      <!-- Approve Modal -->
      <AppModal :show="approveModal" title="Review Leave Application" @close="approveModal = false">
        <div class="space-y-4">
          <!-- Stage — fixed to whatever stage this application is actually at;
               not user-selectable, so a reviewer can't skip ahead of the workflow. -->
          <div>
            <label class="app-label">Review Stage</label>
            <p class="text-sm font-medium text-slate-800">{{ stageLabel(approveForm.stage) }}</p>
          </div>

          <!-- Action -->
          <div>
            <label class="app-label">Action</label>
            <div class="flex gap-3">
              <label v-for="opt in actionOptions" :key="opt.value"
                     class="flex items-center gap-2 cursor-pointer">
                <input type="radio" v-model="approveForm.action" :value="opt.value" class="accent-indigo-600" />
                <span class="text-sm text-slate-700">{{ opt.label }}</span>
              </label>
            </div>
          </div>

          <!-- Remarks -->
          <AppTextarea v-model="approveForm.remarks" :label="declining ? 'Reason for declining' : 'Remarks'" :rows="3" :required="declining"
                       :placeholder="declining ? 'Tell the employee why this is being declined…' : 'Optional…'" :error="approveForm.errors.remarks" />
          <p v-if="declining" class="-mt-2 text-xs" :class="reasonLeft ? 'text-slate-400' : 'text-success-700'">
            {{ reasonLeft ? `${reasonLeft} more character${reasonLeft === 1 ? '' : 's'} needed. The employee will read this.` : 'The employee will read this.' }}
          </p>
        </div>

        <template #footer>
          <AppButton variant="secondary" @click="approveModal = false">Cancel</AppButton>
          <AppButton :loading="approveForm.processing" :disabled="declining && reasonLeft > 0" @click="submitApprove">
            {{ approveForm.processing ? 'Saving…' : 'Submit Review' }}
          </AppButton>
        </template>
      </AppModal>

      <!-- Digital Signature PIN -->
      <DigitalSignaturePin
        :show="showPinModal"
        :hasPin="hasPin"
        :signatureUri="signatureUri"
        :loading="pinModalLoading"
        :serverError="resigningStage ? resignForm.errors.pin : approveForm.errors.pin"
        :confirmLabel="resigningStage ? 'Sign' : 'Sign & Submit'"
        @confirm="handlePinConfirm"
        @cancel="handlePinCancel"
      />

    </div>
  </AdminLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { PrinterIcon, PaperClipIcon, ExclamationTriangleIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import { confirmAction } from '@/Composables/useConfirm'
import { formatLeaveDates } from '@/Utils/leaveDates'
import RecallBanner from '@/Components/Leave/RecallBanner.vue'
import RecallModal from '@/Components/Leave/RecallModal.vue'

const props = defineProps({
  application:       Object,
  hasPin:            Boolean,
  signatureUri:      String,
  requiresAuh:       Boolean,
  isAuhRecommender:  Boolean,
  eligibleSubstitutes: { type: Array, default: () => [] },
  missingSignatureStages: { type: Array, default: () => [] },
  isForceCanceller:      { type: Boolean, default: false },
  isHeadOfAgency:        { type: Boolean, default: false },
  canDecideCancellation: { type: Boolean, default: false },
  // [{ date, days }] the leave's dates (days 0 = weekend) and why picking dates isn't available, if so
  cancellableDates:           { type: Array, default: () => [] },
  canEdit:                    { type: Boolean, default: false },
  partialCancelBlockedReason: { type: String, default: null },
  // Recall for exigency of service: what the chief can still recall, and the recalls made on this leave
  recallTarget: { type: Object, default: null },
  recalls:      { type: Array, default: () => [] },
  // { label, by, at, reason } when the application was declined; reason is null for an old decline recorded without one
  declined:     { type: Object, default: null },
})

const recallOpen = ref(false)

const substituteForm = useForm({
  substitute_user_id: '',
  leave_application_id: props.application.id,
  notes: '',
})

function submitSubstitute() {
  substituteForm.post(route('hr.substitutions.store'), {
    preserveScroll: true,
    onSuccess: () => { substituteForm.reset('notes') },
  })
}

const page = usePage()
const me = page.props.auth?.user

const canApprove = (me?.permissions?.includes('hr.leave.approve') || props.isAuhRecommender)
  && props.application.user_id !== me?.id

// Cancellation is available to the owner at any stage before it's already
// cancelled/rejected. A normal owner only ever *requests* it (needs Division
// Chief approval); an Administrator/HR holder of hr.leave.cancel.force
// cancels immediately instead — see cancelApp().
const isOwner = computed(() => props.application.user_id === me?.id)
const canCancel = computed(() =>
  isOwner.value &&
  ['pending', 'hr_verified', 'auh_verified', 'forwarded', 'approved'].includes(props.application.status) &&
  props.application.cancellation_status !== 'pending'
)
const hasPendingCancellation = computed(() => props.application.cancellation_status === 'pending')

// Approve modal
const approveModal = ref(false)

function defaultStage() {
  const s = props.application.status
  if (s === 'pending')      return 'hr_officer'
  if (s === 'hr_verified')  return props.requiresAuh ? 'academic_unit_head' : 'division_chief'
  if (s === 'auh_verified') return 'division_chief'
  if (s === 'forwarded')    return 'campus_director'
  return 'hr_officer'
}

function stageLabel(stage) {
  return {
    hr_officer:          'HR Officer — Certification of Leave Credits',
    academic_unit_head:  'Academic Unit Head — Recommendation',
    division_chief:      'Division Chief — Recommendation',
    campus_director:     'Campus Director — Final Approval',
  }[stage] ?? stage
}

function defaultAction(stage) {
  if (stage === 'hr_officer')          return 'certified'
  if (stage === 'academic_unit_head')  return 'recommended'
  if (stage === 'division_chief')      return 'forwarded'
  return 'approved'
}

const approveForm = useForm({
  stage:   defaultStage(),
  action:  defaultAction(defaultStage()),
  remarks: '',
  pin:     null,
})

// Digital signature PIN
const showPinModal   = ref(false)
const pinModalLoading = ref(false)

const SIGNING_ACTIONS = ['certified', 'recommended', 'forwarded', 'approved']

const actionOptions = computed(() => {
  if (approveForm.stage === 'hr_officer') {
    return [
      { value: 'certified', label: 'Certify Credits' },
      { value: 'rejected',  label: 'Reject' },
    ]
  }
  if (approveForm.stage === 'academic_unit_head') {
    return [
      { value: 'recommended', label: 'Recommend to Division Chief' },
      { value: 'rejected',    label: 'Reject' },
    ]
  }
  if (approveForm.stage === 'division_chief') {
    return [
      { value: 'forwarded', label: 'Forward to Campus Director' },
      { value: 'rejected',  label: 'Reject' },
    ]
  }
  return [
    { value: 'approved', label: 'Approve' },
    { value: 'rejected', label: 'Reject' },
  ]
})

// Declining needs a reason the employee can read (server enforces the same minimum)
const MIN_DECLINE_REASON = 10
const declining = computed(() => approveForm.action === 'rejected')
const reasonLeft = computed(() => Math.max(0, MIN_DECLINE_REASON - approveForm.remarks.trim().length))

function submitApprove() {
  if (SIGNING_ACTIONS.includes(approveForm.action)) {
    approveModal.value = false
    showPinModal.value = true
    return
  }
  approveForm.pin = null
  postApprove()
}

function postApprove() {
  // The version on screen when the approver decides; the server refuses if the employee has edited it since.
  approveForm.transform(data => ({ ...data, seen_revision: props.application.revision })).post(route('hr.leave.approve', props.application.id), {
    onError: (errors) => {
      if (!errors.revision) return
      approveModal.value = false
      showPinModal.value = false
    },
    onSuccess: () => {
      // A wrong/missing PIN redirects back with a 'pin' session error but is
      // still an Inertia "success" navigation — keep the PIN modal open so
      // the HR officer sees the message and can retry immediately, instead
      // of it silently closing as if nothing happened.
      if (approveForm.errors.pin) return
      approveModal.value = false
      showPinModal.value = false
    },
    onFinish: () => { pinModalLoading.value = false },
  })
}

// Re-sign — fills in a missing DigitalSignature for a stage that already
// recorded its action (see missingSignatureStages prop), without re-running
// the approval workflow.
const resignForm = useForm({ stage: null, pin: null })
const resigningStage = ref(null)

function openResign(stage) {
  resigningStage.value = stage
  resignForm.stage = stage
  resignForm.pin = null
  showPinModal.value = true
}

function postResign() {
  resignForm.post(route('hr.leave.resign', props.application.id), {
    onSuccess: () => {
      if (resignForm.errors.pin) return
      showPinModal.value = false
      resigningStage.value = null
    },
    onFinish: () => { pinModalLoading.value = false },
  })
}

function handlePinConfirm(pin) {
  if (resigningStage.value) {
    resignForm.pin = pin
    pinModalLoading.value = true
    postResign()
    return
  }
  approveForm.pin = pin
  pinModalLoading.value = true
  postApprove()
}

function handlePinCancel() {
  showPinModal.value = false
  resigningStage.value = null
}

const MIN_CANCEL_TEXT = 10

const cancelRequestModal = ref(false)
const cancelRequestForm = useForm({ reason: '' })
const cancelRequestValid = computed(() => cancelRequestForm.reason.trim().length >= MIN_CANCEL_TEXT)

// Cancel the whole leave (default) or only some of its dates.
const cancelScope = ref('all')
const selectedCancelDates = ref([])
const canPickDates = computed(() => props.cancellableDates.length > 1 && !props.partialCancelBlockedReason)
const selectedCancelDays = computed(() =>
  props.cancellableDates.filter(d => selectedCancelDates.value.includes(d.date)).reduce((n, d) => n + d.days, 0)
)
const cancelSelectionValid = computed(() => cancelScope.value !== 'selected' || selectedCancelDates.value.length > 0)

function cancelApp() {
  cancelRequestForm.reset()
  cancelRequestForm.clearErrors()
  cancelScope.value = 'all'
  selectedCancelDates.value = []
  cancelRequestModal.value = true
}

function submitCancelRequest() {
  if (!cancelRequestValid.value || !cancelSelectionValid.value) return
  // Ticking every date is the same as cancelling the whole application; the server treats it that way.
  cancelRequestForm
    .transform(data => ({
      ...data,
      ...(cancelScope.value === 'selected' ? { dates: [...selectedCancelDates.value].sort() } : {}),
    }))
    .post(route('hr.leave.cancel.request', props.application.id), {
      preserveScroll: true,
      onSuccess: () => { cancelRequestModal.value = false },
    })
}

async function withdrawCancellation() {
  const ok = await confirmAction({ title: 'Withdraw this cancellation request?', confirmText: 'Withdraw' })
  if (ok) {
    router.post(route('hr.leave.cancel.withdraw', props.application.id))
  }
}

const cancellationDecideModal = ref(false)
const cancellationDecideForm = useForm({ action: 'approve', remarks: '' })
const cancellationDecideValid = computed(() => cancellationDecideForm.remarks.trim().length >= MIN_CANCEL_TEXT)

function openCancellationDecide() {
  cancellationDecideForm.reset()
  cancellationDecideForm.action = 'approve'
  cancellationDecideModal.value = true
}

function submitCancellationDecide() {
  cancellationDecideForm.post(route('hr.leave.cancel.decide', props.application.id), {
    preserveScroll: true,
    onSuccess: () => { cancellationDecideModal.value = false },
  })
}

// Helpers
const leaveDetailMap = {
  within_philippines: 'Within the Philippines',
  abroad:             'Abroad',
  in_hospital:        'In Hospital',
  out_patient:        'Out Patient',
  master_degree:      "Master's Degree",
  bar_board_review:   'Bar/Board Review',
  other:              'Other',
}
function leaveDetailLabel(v) { return leaveDetailMap[v] ?? v }

function statusColor(s) {
  const map = {
    pending:      'amber',
    hr_verified:  'purple',
    auh_verified: 'indigo',
    forwarded:    'blue',
    approved:     'green',
    rejected:     'red',
    cancelled:    'slate',
  }
  return map[s] ?? 'slate'
}

function statusLabel(s) {
  const map = {
    pending:      'Pending',
    hr_verified:  props.requiresAuh ? 'For Academic Unit Head' : 'For Division Chief',
    auh_verified: 'For Division Chief',
    forwarded:    'For Campus Director',
    approved:     'Approved',
    rejected:     'Rejected',
    cancelled:    'Cancelled',
  }
  return map[s] ?? s
}

function actionClass(a) {
  return a === 'approved' || a === 'forwarded' ? 'text-success-600' : 'text-danger-500'
}

// A plain Y-m-d date (leave dates), shown with its weekday
function fmtYmd(d) {
  if (!d) return '—'
  return new Date(String(d).slice(0, 10) + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' })
}

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}
</script>
