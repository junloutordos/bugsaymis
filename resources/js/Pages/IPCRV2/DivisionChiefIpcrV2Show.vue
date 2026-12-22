<script setup>
import { ref } from "vue"
import { Head, router } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import IpcrV2JourneyBar from "@/Components/IPCRV2/IpcrV2JourneyBar.vue"
import RowRaterPanel from "@/Components/IPCRV2/RowRaterPanel.vue"
import FunctionRequestDecisionCard from "@/Components/IPCRV2/FunctionRequestDecisionCard.vue"
import AppButton from "@/Components/AppButton.vue"
import IpcrV2DocumentHeader from "@/Components/IPCRV2/IpcrV2DocumentHeader.vue"
import IpcrV2StrategicSection from "@/Components/IPCRV2/IpcrV2StrategicSection.vue"
import IpcrV2CoreItemsTable from "@/Components/IPCRV2/IpcrV2CoreItemsTable.vue"
import IpcrV2SupportItemsTable from "@/Components/IPCRV2/IpcrV2SupportItemsTable.vue"
import IpcrV2SummarySection from "@/Components/IPCRV2/IpcrV2SummarySection.vue"
import IpcrV2StatusTimeline from "@/Components/IPCRV2/IpcrV2StatusTimeline.vue"
import IpcrV2SubmissionEvidence from "@/Components/IPCRV2/IpcrV2SubmissionEvidence.vue"
import IpcrV2ProgressTrail from "@/Components/IPCRV2/IpcrV2ProgressTrail.vue"
import DigitalSignaturePin from "@/Components/DigitalSignaturePin.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import { useSubmit } from "@/Composables/useSubmit"
import { usePinConfirm } from "@/Composables/usePinConfirm"
import Swal from "sweetalert2"
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({
  rowRaters: { type: Array, default: null },
  evidence: { type: Object, default: () => ({ core: {}, support: {} }) },
  ipcr: Object,
  functionRequests: { type: Array, default: () => [] },
  strategicIndicators: Array,
  ocdUser: Object,
  summary: Object,
  isMutable: Boolean,
  hasPin: Boolean,
  signatureUri: String,
  submissionEvidence: { type: Object, default: null },
  trail: { type: Object, default: null },
})

const { isSubmitting, submit } = useSubmit()
const summarySection = ref(null)
const { showPinModal, requestPin, confirmPin, cancelPin } = usePinConfirm()

function approveTargets() {
  requestPin((pin) => submit((opts) => router.post(route("division-chief-ipcr-v2.approveTargets", props.ipcr.id), { pin }, opts)))
}

async function disapproveTargets() {
  const { value: remarks, isConfirmed } = await Swal.fire({
    title: "Return targets for revision?",
    input: "textarea",
    inputLabel: "Remarks",
    inputPlaceholder: "Explain what needs to change...",
    showCancelButton: true,
    inputValidator: (value) => (!value ? "Remarks are required when returning for revision." : undefined),
  })
  if (!isConfirmed || !remarks) return
  submit((opts) => router.post(route("division-chief-ipcr-v2.disapproveTargets", props.ipcr.id), { remarks }, opts))
}

async function submitToPMT() {
  if (!(await confirmAction({ title: 'Submit to the PMT?', text: 'This IPCR will be sent to the Performance Management Team for review.', confirmText: 'Submit' }))) return
  const draft = summarySection.value?.draftComments
  const payload = props.isMutable && draft !== undefined ? { comments_recommendations: draft } : {}
  submit((opts) => router.post(route("division-chief-ipcr-v2.submitToPMT", props.ipcr.id), payload, opts))
}

async function reopenForRevision() {
  if (!(await confirmAction({ title: 'Reopen for revision?', text: 'The employee will be notified and must submit for rating again. Student-evaluation scores are cleared and freeze again at the next rating.', confirmText: 'Reopen' }))) return
  submit((opts) => router.post(route("division-chief-ipcr-v2.reopenAfterPmtReturn", props.ipcr.id), {}, opts))
}

function saveComments(text) {
  submit((opts) => router.put(route("division-chief-ipcr-v2.updateComments", props.ipcr.id), { comments_recommendations: text }, opts))
}

// The journey bar repeats the page's own actions; each key calls the handler the bottom bar already uses.
function onJourneyAction(key) {
  if (key === "returnTargets") disapproveTargets()
  else if (key === "approveTargets") approveTargets()
  else if (key === "submitToPMT") submitToPMT()
  else if (key === "reopenForRevision") reopenForRevision()
}
</script>

<template>
  <Head :title="`IPCR V2 — ${ipcr.user?.formatted_name}`" />
  <AdminLayout title="IPCR V2 Review">
    <AppPageHeader :title="ipcr.user?.formatted_name" :subtitle="ipcr.period?.label">
      <template #actions>
        <a :href="route('ipcr-v2-pdf.show', ipcr.id)" target="_blank" rel="noopener">
          <AppButton variant="secondary">Print PDF</AppButton>
        </a>
        <span class="text-xs px-2 py-1 rounded-full" :class="ipcrStatusClass(ipcr.status)">{{ ipcr.status }}</span>
      </template>
    </AppPageHeader>
    <IpcrV2JourneyBar
      viewer="division_chief"
      :status="ipcr.status"
      :employee-name="ipcr.user?.formatted_name"
      :items="[...(ipcr.core_items ?? []), ...(ipcr.support_items ?? [])]"
      :status-logs="ipcr.status_logs ?? []"
      :signed-at="ipcr.director_signed_at"
      :is-mutable="isMutable"
      :busy="isSubmitting"
      @action="onJourneyAction"
    />

    <RowRaterPanel v-if="rowRaters" :rows="rowRaters" class="mb-4" />

    <FunctionRequestDecisionCard :requests="functionRequests" />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70">
      <IpcrV2DocumentHeader :employee="ipcr.user" :period="ipcr.period" :supervisor="null" :ocd-user="ocdUser" :submitted-for-review-at="ipcr.submitted_for_review_at" :target-approved-at="ipcr.target_approved_at" />
      <div class="overflow-x-auto">
        <table class="min-w-full border-collapse border border-slate-200 text-sm">
          <thead class="bg-slate-50/80">
            <tr>
              <th rowspan="2" class="border border-slate-200 px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase align-bottom">Function</th>
              <th colspan="2" class="border border-slate-200 px-4 py-3 text-center text-[11px] font-semibold text-slate-400 uppercase">Output/Outcomes</th>
              <th rowspan="2" class="border border-slate-200 px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase align-bottom">Success Indicator</th>
              <th rowspan="2" class="border border-slate-200 px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase align-bottom">Target</th>
              <th rowspan="2" class="border border-slate-200 px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase align-bottom">Actual Accomplishment</th>
              <th colspan="4" class="border border-slate-200 px-4 py-3 text-center text-[11px] font-semibold text-slate-400 uppercase">Rating</th>
              <th rowspan="2" class="border border-slate-200 px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase align-bottom">Remarks</th>
            </tr>
            <tr>
              <th class="border border-slate-200 px-4 py-2 text-center text-[11px] font-semibold text-slate-400 uppercase">Sub Strategy</th>
              <th class="border border-slate-200 px-4 py-2 text-center text-[11px] font-semibold text-slate-400 uppercase">Program</th>
              <th class="border border-slate-200 px-4 py-2 text-center text-[11px] font-semibold text-slate-400 uppercase">Q</th>
              <th class="border border-slate-200 px-4 py-2 text-center text-[11px] font-semibold text-slate-400 uppercase">E</th>
              <th class="border border-slate-200 px-4 py-2 text-center text-[11px] font-semibold text-slate-400 uppercase">T</th>
              <th class="border border-slate-200 px-4 py-2 text-center text-[11px] font-semibold text-slate-400 uppercase">A</th>
            </tr>
          </thead>
          <IpcrV2StrategicSection :indicators="strategicIndicators" />
          <IpcrV2CoreItemsTable :evidence="evidence.core" :ipcr-id="ipcr.id" :items="ipcr.core_items" :is-owner="false" :is-mutable="isMutable" :ipcr-status="ipcr.status" :can-rate="!rowRaters" />
          <IpcrV2SupportItemsTable :evidence="evidence.support" :ipcr-id="ipcr.id" :items="ipcr.support_items" :is-owner="false" :is-mutable="isMutable" :ipcr-status="ipcr.status" :can-rate="!rowRaters" />
        </table>
      </div>
    </div>

    <IpcrV2ProgressTrail :trail="trail" />

    <IpcrV2SubmissionEvidence :evidence="submissionEvidence" />

    <IpcrV2SummarySection
      ref="summarySection"
      :summary="summary"
      :rating-date="ipcr.director_signed_at"
      :comments="ipcr.comments_recommendations"
      :editable="isMutable"
      :employee="ipcr.user"
      :supervisor="null"
      :ocd-user="ocdUser"
      :final-numeric-rating="ipcr.final_numeric_rating"
      :final-adjectival-rating="ipcr.final_adjectival_rating"
      :submitted-for-review-at="ipcr.submitted_for_review_at"
      :submitted-rating-at="ipcr.submitted_rating_at"
      :director-signed-at="ipcr.director_signed_at"
      @save-comments="saveComments"
    />
    <IpcrV2StatusTimeline :logs="ipcr.status_logs ?? []" />

    <div v-if="isMutable" class="mt-6 flex justify-end gap-2">
      <AppButton v-if="ipcr.status === 'For Review'" variant="secondary" :disabled="isSubmitting" @click="disapproveTargets">Return for Revision</AppButton>
      <AppButton v-if="ipcr.status === 'For Review'" :disabled="isSubmitting" @click="approveTargets">Approve Targets</AppButton>
      <AppButton v-if="['Submitted for Rating', 'Rated & For PMT Review'].includes(ipcr.status)" :disabled="isSubmitting" @click="submitToPMT">Submit to PMT</AppButton>
      <AppButton v-if="ipcr.status === 'PMT Returned for Revision'" :disabled="isSubmitting" @click="reopenForRevision">Reopen for Revision</AppButton>
    </div>

    <DigitalSignaturePin
      :show="showPinModal"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      :loading="isSubmitting"
      @confirm="confirmPin"
      @cancel="cancelPin"
    />
  </AdminLayout>
</template>
