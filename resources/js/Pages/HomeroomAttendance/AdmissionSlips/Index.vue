<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import { PencilSquareIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTabs from '@/Components/AppTabs.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import SlipKpis from './components/SlipKpis.vue'
import QuarterTabs from './components/QuarterTabs.vue'
import SectionSelect from './components/SectionSelect.vue'
import PendingPanel from './components/PendingPanel.vue'
import IssuedPanel from './components/IssuedPanel.vue'
import ClosedPanel from './components/ClosedPanel.vue'
import RequestsPanel from './components/RequestsPanel.vue'
import IssueSlideOver from './components/IssueSlideOver.vue'
import EditSlipSlideOver from './components/EditSlipSlideOver.vue'
import VoidSlipDialog from './components/VoidSlipDialog.vue'
import CloseDialog from './components/CloseDialog.vue'
import ReviewRequestModal from './components/ReviewRequestModal.vue'
import { formatDate, quarterEnded } from './components/slipUi'

const { showError } = useErrorHandler()

const props = defineProps({
  sections: { type: Array, required: true },
  quarters: { type: Array, required: true },
  quarter: { type: Number, required: true },
  sectionId: { type: Number, default: null },
  pending: { type: Array, default: () => [] },
  issued: { type: Array, default: () => [] },
  closed: { type: Array, default: () => [] },
  requests: { type: Array, default: () => [] },
  closeReasons: { type: Object, required: true },
  registrarSigner: { type: Object, default: () => ({ name: null, isMe: false, hasPin: false, hasSignatureImage: false }) },
})

// ── Navigation (quarter / section) ───────────────────────────────────────────
const VALID_TABS = ['pending', 'issued', 'closed', 'requests']
const initialTab = new URLSearchParams(window.location.search).get('tab')
const tab = ref(VALID_TABS.includes(initialTab) ? initialTab : 'pending')
const loading = ref(false)
const selected = ref([])

function visit(next = {}) {
  const query = { quarter: props.quarter, section: props.sectionId ?? undefined, ...next }
  if (query.section === null || query.section === undefined) delete query.section
  router.get(route('homeroom-attendance.admission-slips.index'), query, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    onStart: () => { loading.value = true },
    onFinish: () => { loading.value = false },
  })
}

const selectQuarter = (q) => visit({ quarter: q })
const selectSection = (id) => visit({ section: id })

// A different quarter or section is a different list: drop the selection.
watch([() => props.quarter, () => props.sectionId], () => { selected.value = [] })

// ── Derived header info ──────────────────────────────────────────────────────
const activeQuarter = computed(() => props.quarters.find((q) => q.quarter === props.quarter))
const quarterLabel = computed(() => (props.quarter === 0 ? 'unassigned dates' : `Quarter ${props.quarter}`))
const activeSection = computed(() => props.sections.find((s) => s.id === props.sectionId))
const scopeLabel = computed(() => (activeSection.value ? `Grade ${activeSection.value.levelid} - ${activeSection.value.sectionname}` : 'all sections'))
const showSection = computed(() => props.sectionId === null)
const toSign = computed(() => props.issued.filter((s) => s.can_sign).length)

const endedWithPending = computed(() => quarterEnded(activeQuarter.value) && props.pending.length > 0)

const tabs = computed(() => [
  { key: 'pending', label: 'Pending', count: props.pending.length, countTone: props.pending.length ? 'amber' : 'slate' },
  { key: 'issued', label: 'Issued', count: props.issued.length },
  { key: 'closed', label: 'Closed, no slip', count: props.closed.length },
  { key: 'requests', label: 'Student requests', count: props.requests.length, countTone: props.requests.length ? 'amber' : 'slate' },
])

// ── Feedback ─────────────────────────────────────────────────────────────────
const notice = ref(null)
let noticeTimer = null
function notify(success) {
  notice.value = success
  clearTimeout(noticeTimer)
  noticeTimer = setTimeout(() => { notice.value = null }, 6000)
}
onBeforeUnmount(() => clearTimeout(noticeTimer))

// ── Issue ────────────────────────────────────────────────────────────────────
const issueItem = ref(null)
const siblings = computed(() => (issueItem.value ? props.pending.filter((p) => p.student_id === issueItem.value.student_id) : []))

function onIssued({ signed }) {
  issueItem.value = null
  notify(signed ? 'Class Admission Slip issued and signed.' : 'Class Admission Slip issued.')
  router.reload()
}

// ── Correct / void an issued slip ────────────────────────────────────────────
const editSlip = ref(null)
const voidTarget = ref(null)

function onCorrected({ message }) {
  editSlip.value = null
  notify(message)
  router.reload()
}
function openVoidFromEdit(slip) {
  editSlip.value = null
  voidTarget.value = slip
}
function onVoided({ message }) {
  voidTarget.value = null
  notify(message)
  router.reload()
}

// ── Close without a slip ─────────────────────────────────────────────────────
const closeDialog = ref({ show: false, mode: 'items', items: [] })
function openClose(items) {
  closeDialog.value = { show: true, mode: 'items', items }
}
function openCloseAll() {
  closeDialog.value = { show: true, mode: 'quarter', items: [] }
}
function onClosed() {
  closeDialog.value = { ...closeDialog.value, show: false }
  selected.value = []
}

// ── Reopen ───────────────────────────────────────────────────────────────────
const reopenTarget = ref(null)
const reopening = ref(false)
function confirmReopen() {
  reopening.value = true
  router.post(route('homeroom-attendance.admission-slip-closures.reopen', reopenTarget.value.id), {}, {
    preserveScroll: true,
    onSuccess: () => { reopenTarget.value = null },
    onFinish: () => { reopening.value = false },
  })
}

// ── Issued list actions ──────────────────────────────────────────────────────
const printSlip = (slip) => window.open(slip.print_url, '_blank')
const viewDocument = (slip) => window.open(slip.document_url, '_blank')
const viewRequestDocument = (req) => window.open(req.document_url, '_blank')

// Sign an already-issued slip as the Registrar (same endpoint as the For Signatures page).
async function signSlip(slip) {
  let pin = null
  if (props.registrarSigner.hasPin) {
    const { value, isConfirmed } = await Swal.fire({
      title: 'Sign this slip',
      input: 'password',
      inputLabel: 'Signature PIN',
      inputAttributes: { maxlength: 12, autocomplete: 'off' },
      showCancelButton: true,
      confirmButtonText: 'Sign',
      inputValidator: (v) => (!v ? 'Enter your PIN' : null),
    })
    if (!isConfirmed) return
    pin = value
  }
  try {
    await axios.post(route('homeroom-attendance.signatures.sign'), { slip_ids: [slip.id], pin })
    notify('Slip signed.')
    router.reload()
  } catch (err) {
    showError(err, { fallback: 'Failed to sign the slip.' })
  }
}

// ── Student requests ─────────────────────────────────────────────────────────
const reviewing = ref(null)
function onReviewed() {
  reviewing.value = null
}
</script>

<template>
  <Head title="Class Admission Slips" />
  <AdminLayout title="Class Admission Slips">
    <AppPageHeader
      title="Class Admission Slips"
      subtitle="Decide Excused or Unexcused for students returning from an absence, tardy, or cut class"
    >
      <template #actions>
        <AppButton as="link" :href="route('homeroom-attendance.signatures.index')" variant="secondary">
          <PencilSquareIcon class="h-4 w-4" /> For signatures
        </AppButton>
      </template>
    </AppPageHeader>

    <FlashMessage :error="$page.props.flash?.error" :success="notice ?? $page.props.flash?.success" />

    <!-- Control panel: quarter, section, and the tallies in one place -->
    <div class="relative z-10 rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <div class="absolute inset-x-0 top-0 h-0.5 rounded-t-2xl bg-gradient-to-r from-indigo-600 via-indigo-400 to-indigo-100" aria-hidden="true"></div>
      <div v-if="loading" class="absolute inset-x-0 top-0 h-0.5 rounded-t-2xl animate-pulse bg-indigo-500" aria-hidden="true"></div>

      <div class="flex flex-col gap-5 p-4 sm:p-5 lg:flex-row lg:items-end lg:justify-between">
        <QuarterTabs class="min-w-0" :quarters="quarters" :active="quarter" @select="selectQuarter" />
        <SectionSelect class="w-full lg:w-80 lg:shrink-0" :sections="sections" :active-id="sectionId" @select="selectSection" />
      </div>

      <div class="overflow-hidden rounded-b-2xl border-t border-slate-200/70">
        <SlipKpis
          :pending="pending.length"
          :issued="issued.length"
          :closed="closed.length"
          :to-sign="toSign"
          :requests="requests.length"
          :active="tab"
          @select="tab = $event"
        />
      </div>
    </div>

    <!-- A finished quarter that still has pending items: the Q1 paper-slip case -->
    <div
      v-if="endedWithPending"
      class="mt-4 flex flex-col gap-3 rounded-xl border border-amber-200 bg-gradient-to-r from-amber-50 to-white p-4 sm:flex-row sm:items-center"
    >
      <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-600"><ExclamationTriangleIcon class="h-5 w-5" /></span>
      <p class="flex-1 text-sm text-amber-900">
        <strong>{{ activeQuarter?.label }}</strong> ended on {{ formatDate(activeQuarter.end_date) }} and still has
        <strong>{{ pending.length }}</strong> pending item{{ pending.length === 1 ? '' : 's' }} for {{ scopeLabel }}.
        If those slips were already issued on paper, close them here without issuing new ones.
      </p>
      <AppButton variant="warning" @click="openCloseAll">Close all remaining…</AppButton>
    </div>

    <section :class="['mt-6 min-w-0 transition-opacity', loading ? 'pointer-events-none opacity-60' : '']">
      <AppTabs v-model="tab" :tabs="tabs" variant="pills">
        <template #tab-pending>
          <PendingPanel
            v-model:selected="selected"
            :items="pending"
            :show-section="showSection"
            :quarter-label="quarterLabel"
            @issue="issueItem = $event"
            @close="openClose"
            @close-all="openCloseAll"
          />
        </template>
        <template #tab-issued>
          <IssuedPanel
            :slips="issued"
            :show-section="showSection"
            @sign="signSlip"
            @print="printSlip"
            @document="viewDocument"
            @edit="editSlip = $event"
            @void="voidTarget = $event"
          />
        </template>
        <template #tab-closed>
          <ClosedPanel :closures="closed" :show-section="showSection" @reopen="reopenTarget = $event" />
        </template>
        <template #tab-requests>
          <RequestsPanel :requests="requests" :show-section="showSection" @review="reviewing = $event" @document="viewRequestDocument" />
        </template>
      </AppTabs>
    </section>

    <IssueSlideOver
      :item="issueItem"
      :siblings="siblings"
      :registrar-signer="registrarSigner"
      @close="issueItem = null"
      @issued="onIssued"
    />

    <EditSlipSlideOver
      :slip="editSlip"
      :registrar-signer="registrarSigner"
      @close="editSlip = null"
      @saved="onCorrected"
      @void="openVoidFromEdit"
    />

    <VoidSlipDialog :slip="voidTarget" @close="voidTarget = null" @done="onVoided" />

    <CloseDialog
      :show="closeDialog.show"
      :mode="closeDialog.mode"
      :items="closeDialog.items"
      :quarter="quarter"
      :quarter-label="activeQuarter?.label ?? ''"
      :section-id="sectionId"
      :scope-label="scopeLabel"
      :pending-count="pending.length"
      :reasons="closeReasons"
      @close="closeDialog = { ...closeDialog, show: false }"
      @done="onClosed"
    />

    <ReviewRequestModal :request="reviewing" :registrar-signer="registrarSigner" @close="reviewing = null" @done="onReviewed" />

    <AppModal :show="!!reopenTarget" title="Reopen this item?" size="sm" @close="reopenTarget = null">
      <p v-if="reopenTarget" class="text-sm text-slate-600">
        <strong class="text-slate-900">{{ reopenTarget.student_name }}</strong>, {{ reopenTarget.infraction_type_label }} on {{ formatDate(reopenTarget.infraction_date) }}
        goes back to the Pending list and is marked as not yet determined.
      </p>
      <template #footer>
        <AppButton variant="secondary" @click="reopenTarget = null">Cancel</AppButton>
        <AppButton :loading="reopening" @click="confirmReopen">Reopen</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
