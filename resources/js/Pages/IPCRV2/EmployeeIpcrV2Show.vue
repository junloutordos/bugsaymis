<script setup>
import { Head, router, usePage } from "@inertiajs/vue3"
import { computed, ref } from "vue"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import IpcrV2JourneyBar from "@/Components/IPCRV2/IpcrV2JourneyBar.vue"
import { sentBackTitle } from "@/Utils/rowRating.js"
import RowRaterPanel from "@/Components/IPCRV2/RowRaterPanel.vue"
import AppButton from "@/Components/AppButton.vue"
import FlashMessage from "@/Components/FlashMessage.vue"
import { ArrowPathIcon } from "@heroicons/vue/24/outline"
import IpcrV2DocumentHeader from "@/Components/IPCRV2/IpcrV2DocumentHeader.vue"
import IpcrV2StrategicSection from "@/Components/IPCRV2/IpcrV2StrategicSection.vue"
import IpcrV2CoreItemsTable from "@/Components/IPCRV2/IpcrV2CoreItemsTable.vue"
import IpcrV2SupportItemsTable from "@/Components/IPCRV2/IpcrV2SupportItemsTable.vue"
import IpcrV2FunctionRequestPanel from "@/Components/IPCRV2/IpcrV2FunctionRequestPanel.vue"
import IpcrV2FunctionRequestForm from "@/Components/IPCRV2/IpcrV2FunctionRequestForm.vue"
import { pendingRemovalIds } from "@/Utils/ipcrFunctionRequests.js"
import IpcrV2SummarySection from "@/Components/IPCRV2/IpcrV2SummarySection.vue"
import IpcrV2StatusTimeline from "@/Components/IPCRV2/IpcrV2StatusTimeline.vue"
import DigitalSignaturePin from "@/Components/DigitalSignaturePin.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import { ipcrAdjectivalRating } from "@/Composables/ipcrAdjectivalRating"
import { useSubmit } from "@/Composables/useSubmit"
import { usePinConfirm } from "@/Composables/usePinConfirm"

const props = defineProps({
  rowRaters: { type: Array, default: null },
  entriesLocked: { type: Boolean, default: false },
  evidence: { type: Object, default: () => ({ core: {}, support: {} }) },
  ipcr: Object,
  strategicIndicators: Array,
  supervisor: Object,
  ocdUser: Object,
  summary: Object,
  isOwner: Boolean,
  isMutable: Boolean,
  functionRequests: { type: Array, default: () => [] },
  functionRequestMeta: { type: Object, default: () => ({ canRequest: false, approverName: null, lockedFunctions: {} }) },
  hasPin: Boolean,
  signatureUri: String,
})

const { isSubmitting, submit } = useSubmit()

// Function requests: the form is opened from the panel (add) or from a row's "Request removal".
const requestForm = ref({ show: false, mode: "add", target: null })
function openRequestForm(mode, target = null) {
  requestForm.value = { show: true, mode, target }
}
const requestMeta = computed(() => ({
  canRequest: props.isOwner && props.functionRequestMeta.canRequest,
  locked: props.functionRequestMeta.lockedFunctions ?? {},
  pendingRemoval: pendingRemovalIds(props.functionRequests),
}))
const { showPinModal, requestPin, confirmPin, cancelPin } = usePinConfirm()

const page = usePage()
const flash = computed(() => page.props.flash ?? {})
const syncError = ref(null)

function submitForReview() {
  requestPin((pin) => submit((opts) => router.post(route("employee-ipcr-v2.submitReview", props.ipcr.id), { pin }, opts)))
}
function submitForRating() {
  requestPin((pin) => submit((opts) => router.post(route("employee-ipcr-v2.submitRating", props.ipcr.id), { pin }, opts)))
}
function syncFunctions() {
  syncError.value = null
  submit((opts) => router.post(route("employee-ipcr-v2.syncFunctions", props.ipcr.id), {}, opts), {
    onError: (errors) => { syncError.value = Object.values(errors)[0] ?? "Sync failed." },
  })
}

// The journey bar repeats the page's own actions; each key calls the handler the bottom bar already uses.
function onJourneyAction(key) {
  if (key === "submitReview") submitForReview()
  else if (key === "submitRating") submitForRating()
}

// The reason shows while the latest thing that happened is the send back.
const sentBack = computed(() => {
  if (props.ipcr.status !== "Targets Approved") return null
  const last = [...(props.ipcr.status_logs ?? [])].sort((a, b) => b.id - a.id)[0]
  return last?.action_type === "sent_back" ? last : null
})
</script>

<template>
  <Head :title="`IPCR V2 — ${ipcr.period?.label}`" />
  <AdminLayout title="IPCR V2">
    <AppPageHeader :title="ipcr.user?.formatted_name" :subtitle="ipcr.period?.label">
      <template #actions>
        <a :href="route('ipcr-v2-pdf.show', ipcr.id)" target="_blank" rel="noopener">
          <AppButton variant="secondary">Print PDF</AppButton>
        </a>
        <AppButton v-if="isOwner && isMutable && !entriesLocked" variant="secondary" :disabled="isSubmitting" @click="syncFunctions">
          <ArrowPathIcon class="w-4 h-4 mr-1" /> Sync from Employee Functions
        </AppButton>
        <span class="text-xs px-2 py-1 rounded-full ml-2" :class="ipcrStatusClass(ipcr.status)">{{ ipcr.status }}</span>
        <span v-if="ipcr.final_numeric_rating" class="text-xs text-slate-500 ml-2">
          {{ ipcr.final_numeric_rating }} — {{ ipcrAdjectivalRating(ipcr.final_numeric_rating) }}
        </span>
      </template>
    </AppPageHeader>

    <FlashMessage :success="flash.success" :error="syncError || flash.error" />
    <IpcrV2JourneyBar
      viewer="employee"
      :status="ipcr.status"
      :employee-name="ipcr.user?.formatted_name"
      :items="[...(ipcr.core_items ?? []), ...(ipcr.support_items ?? [])]"
      :status-logs="ipcr.status_logs ?? []"
      :signed-at="ipcr.director_signed_at"
      :is-owner="isOwner"
      :is-mutable="isMutable"
      :supervisor-name="supervisor?.formatted_name"
      :busy="isSubmitting"
      @action="onJourneyAction"
    />

    <div v-if="sentBack" role="status" class="mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
      <p class="font-semibold">{{ sentBackTitle(isOwner, sentBack.actor?.name, ipcr.user?.formatted_name) }}</p>
      <p class="break-words">{{ sentBack.remarks }}</p>
      <p v-if="isOwner" class="mt-1 text-xs">Fix it, then submit for rating again. A row you change will be rated again.</p>
    </div>

    <RowRaterPanel v-if="rowRaters" :rows="rowRaters" class="mb-4" />

    <IpcrV2FunctionRequestPanel
      v-if="isOwner"
      class="mb-4"
      :requests="functionRequests"
      :meta="functionRequestMeta"
      @new-request="openRequestForm('add')"
    />
    <IpcrV2FunctionRequestForm
      v-if="isOwner"
      :show="requestForm.show"
      :ipcr-id="ipcr.id"
      :mode="requestForm.mode"
      :target="requestForm.target"
      :approver-name="functionRequestMeta.approverName"
      @close="requestForm.show = false"
    />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70">
      <IpcrV2DocumentHeader :employee="ipcr.user" :period="ipcr.period" :supervisor="supervisor" :ocd-user="ocdUser" :submitted-for-review-at="ipcr.submitted_for_review_at" :target-approved-at="ipcr.target_approved_at" />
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
          <IpcrV2CoreItemsTable :evidence="evidence.core" :ipcr-id="ipcr.id" :items="ipcr.core_items" :is-owner="isOwner" :is-mutable="isMutable && !entriesLocked" :ipcr-status="ipcr.status" :request-meta="requestMeta" @request-removal="openRequestForm('remove', $event)" />
          <IpcrV2SupportItemsTable :evidence="evidence.support" :ipcr-id="ipcr.id" :items="ipcr.support_items" :is-owner="isOwner" :is-mutable="isMutable && !entriesLocked" :ipcr-status="ipcr.status" :request-meta="requestMeta" @request-removal="openRequestForm('remove', $event)" />
        </table>
      </div>
    </div>

    <IpcrV2SummarySection
      :summary="summary"
      :rating-date="ipcr.director_signed_at"
      :comments="ipcr.comments_recommendations"
      :employee="ipcr.user"
      :supervisor="supervisor"
      :ocd-user="ocdUser"
      :final-numeric-rating="ipcr.final_numeric_rating"
      :final-adjectival-rating="ipcr.final_adjectival_rating"
      :submitted-for-review-at="ipcr.submitted_for_review_at"
      :submitted-rating-at="ipcr.submitted_rating_at"
      :director-signed-at="ipcr.director_signed_at"
    />
    <IpcrV2StatusTimeline :logs="ipcr.status_logs ?? []" />

    <div v-if="isOwner && isMutable && (ipcr.status === 'New Target' || ipcr.status === 'Targets Approved')" class="mt-6 flex justify-end gap-2">
      <AppButton v-if="ipcr.status === 'New Target'" :disabled="isSubmitting" @click="submitForReview">Submit for Review</AppButton>
      <AppButton v-if="ipcr.status === 'Targets Approved'" :disabled="isSubmitting" @click="submitForRating">Submit for Rating</AppButton>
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
