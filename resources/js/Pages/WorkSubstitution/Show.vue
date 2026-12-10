<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import DigitalSignatureImage from '@/Components/DigitalSignatureImage.vue'
import { PencilSquareIcon, PrinterIcon, PaperAirplaneIcon, CheckBadgeIcon, ArrowUturnLeftIcon, XMarkIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { planStatus, fmtDate, fmtTime } from './statusBadge'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
  plan:       { type: Object, required: true },
  warnings:   { type: Array, default: () => [] },
  signatures: { type: Object, default: () => ({}) },
  can:        { type: Object, required: true },
  hasPin:     Boolean,
  signatureUri: { type: String, default: null },
})

const status = computed(() => planStatus(props.plan.status))
const canSubmit = computed(() => props.can.edit)   // draft or returned, owned by the teacher

// ── Keep the action buttons current ─────────────────────────────────────────
// Which buttons show depends on the plan's status and the viewer, both computed by the server.
// A tab left open, restored from the browser's back/forward cache or revisited via Back would
// otherwise keep showing the props from when it was first loaded, so refetch them on return.

const REFRESH_AFTER_MS = 20_000
let hiddenAt = null

function refreshPlan () {
  if (pinAction.value || returning.value || pinBusy.value) return   // never swap data under an open dialog
  router.reload({ only: ['plan', 'can', 'warnings', 'signatures', 'hasPin'], preserveScroll: true, preserveState: true })
}

function onVisibility () {
  if (document.visibilityState === 'hidden') { hiddenAt = Date.now(); return }
  if (hiddenAt && Date.now() - hiddenAt > REFRESH_AFTER_MS) refreshPlan()
  hiddenAt = null
}

function onPageShow (e) { if (e.persisted) refreshPlan() }

onMounted(() => {
  document.addEventListener('visibilitychange', onVisibility)
  window.addEventListener('pageshow', onPageShow)
})
onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', onVisibility)
  window.removeEventListener('pageshow', onPageShow)
})

// ── PIN-signed actions (submit / approve) ───────────────────────────────────

const pinAction = ref(null)   // 'submit' | 'approve'
const pinBusy = ref(false)
const pinError = ref('')

function openPin (action) { pinError.value = ''; pinAction.value = action }

function confirmPin (pin) {
  pinBusy.value = true
  pinError.value = ''
  router.post(route(`work-substitution-plans.${pinAction.value}`, props.plan.id), { pin }, {
    preserveScroll: true,
    onSuccess: () => { pinAction.value = null },
    onError: (e) => { pinError.value = e.pin ?? e.plan ?? Object.values(e)[0] ?? 'Could not sign the plan.' },
    onFinish: () => { pinBusy.value = false },
  })
}

// ── Return / cancel ─────────────────────────────────────────────────────────

const returning = ref(false)
const returnReason = ref('')
const returnError = ref('')

function sendReturn () {
  returnError.value = ''
  router.post(route('work-substitution-plans.return', props.plan.id), { reason: returnReason.value }, {
    preserveScroll: true,
    onSuccess: () => { returning.value = false; returnReason.value = '' },
    onError: (e) => { returnError.value = e.reason ?? e.plan ?? 'Could not return the plan.' },
  })
}

async function cancelPlan () {
  if (!(await confirmDelete('Substitutes will be told they no longer need to cover.', { title: 'Cancel this plan?', confirmText: 'Cancel plan' }))) return
  router.post(route('work-substitution-plans.cancel', props.plan.id), {}, { preserveScroll: true })
}

// ── Substitute's after-class record ─────────────────────────────────────────

function saveAccomplished (p, patch) {
  router.patch(route('work-substitution-plans.accomplished', p.id), {
    accomplished: patch.accomplished ?? p.accomplished,
    remarks: patch.remarks ?? p.remarks ?? '',
  }, { preserveScroll: true })
}
</script>

<template>
  <Head :title="`Work Substitution Plan #${plan.id}`" />
  <AdminLayout title="Work Substitution Plan">
    <AppPageHeader
      :title="`Work Substitution Plan #${plan.id}`"
      :subtitle="`${plan.teacher.name} · ${plan.reason}`"
      :breadcrumb="[{ label: 'Work Substitution Plans', href: route('work-substitution-plans.index') }, { label: `#${plan.id}` }]"
    >
      <template #actions>
        <AppBadge :color="status.color">{{ status.label }}</AppBadge>
        <AppButton v-if="can.edit" as="link" variant="secondary" :href="route('work-substitution-plans.edit', plan.id)"><PencilSquareIcon class="h-4 w-4" /> Edit</AppButton>
        <AppButton v-if="canSubmit" @click="openPin('submit')"><PaperAirplaneIcon class="h-4 w-4" /> Sign &amp; submit</AppButton>
        <AppButton v-if="can.approve" variant="success" @click="openPin('approve')"><CheckBadgeIcon class="h-4 w-4" /> Approve &amp; sign</AppButton>
        <AppButton v-if="can.approve" variant="secondary" @click="returning = true"><ArrowUturnLeftIcon class="h-4 w-4" /> Return</AppButton>
        <AppButton as="a" variant="secondary" :href="route('work-substitution-plans.pdf', plan.id)" target="_blank"><PrinterIcon class="h-4 w-4" /> PDF</AppButton>
        <AppButton v-if="can.cancel" variant="danger" @click="cancelPlan"><XMarkIcon class="h-4 w-4" /> Cancel plan</AppButton>
      </template>
    </AppPageHeader>

    <div v-if="plan.status === 'returned' && plan.returned_reason" class="mb-4 flex items-start gap-2 rounded-lg border border-orange-200 bg-orange-50 p-3 text-sm text-orange-800">
      <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
      <p><b>Returned for revision:</b> {{ plan.returned_reason }}</p>
    </div>
    <div v-for="w in warnings" :key="w" class="mb-2 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
      <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
      <p>{{ w }}</p>
    </div>

    <AppCard :title="`Classes (${plan.periods.length})`" class="mb-5">
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="border-b border-slate-100 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
              <th class="px-3 py-2">Date</th>
              <th class="px-3 py-2">Schedule</th>
              <th class="px-3 py-2">Section</th>
              <th class="px-3 py-2">Room</th>
              <th class="px-3 py-2">Substitute</th>
              <th class="px-3 py-2">Activities &amp; Resources</th>
              <th class="px-3 py-2">Expected Output</th>
              <th class="px-3 py-2 text-center">Accomplished?</th>
              <th class="px-3 py-2">Remarks</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="p in plan.periods" :key="p.id" class="border-b border-slate-50 align-top">
              <td class="px-3 py-2 whitespace-nowrap">{{ fmtDate(p.date) }}</td>
              <td class="px-3 py-2 whitespace-nowrap">{{ fmtTime(p.start_time) }} – {{ fmtTime(p.end_time) }}</td>
              <td class="px-3 py-2">{{ p.section_label }}<span v-if="p.subject" class="block text-xs text-slate-400">{{ p.subject }}</span></td>
              <td class="px-3 py-2">{{ p.room_label ?? '—' }}</td>
              <td class="px-3 py-2">{{ p.substitute }}</td>
              <td class="px-3 py-2 whitespace-pre-line">{{ p.activities }}</td>
              <td class="px-3 py-2 whitespace-pre-line">{{ p.expected_output }}</td>
              <td class="px-3 py-2 text-center">
                <input v-if="p.can_mark" type="checkbox" :checked="p.accomplished" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                       @change="saveAccomplished(p, { accomplished: $event.target.checked })" />
                <span v-else>{{ p.accomplished ? '☑' : '☐' }}</span>
              </td>
              <td class="px-3 py-2">
                <textarea v-if="p.can_mark" :value="p.remarks ?? ''" rows="2" placeholder="Remarks from the substitute…"
                          class="w-full rounded-lg border border-slate-200 px-2 py-1 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500"
                          @blur="saveAccomplished(p, { remarks: $event.target.value })" />
                <span v-else class="whitespace-pre-line">{{ p.remarks ?? '' }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="plan.status === 'approved' && plan.periods.some(p => !p.tappable)" class="mt-3 text-xs text-slate-400">
        ALP sessions and classes added by hand are not linked to a class schedule, so they do not affect teacher attendance.
      </p>
    </AppCard>

    <AppCard title="Signatures">
      <div class="grid grid-cols-1 gap-8 sm:grid-cols-2">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Prepared by</p>
          <div class="mt-3 h-14">
            <DigitalSignatureImage v-if="signatures.prepared" :src="signatures.prepared.uri" :signed-at="signatures.prepared.signed_at" />
          </div>
          <p class="border-t border-slate-300 pt-1 text-sm font-semibold text-slate-800">{{ plan.teacher.name }}</p>
          <p class="text-xs text-slate-500">Teacher</p>
        </div>
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Approved by</p>
          <div class="mt-3 h-14">
            <DigitalSignatureImage v-if="signatures.approved" :src="signatures.approved.uri" :signed-at="signatures.approved.signed_at" />
          </div>
          <p class="border-t border-slate-300 pt-1 text-sm font-semibold text-slate-800">{{ signatures.approved?.name ?? plan.approver?.name ?? 'No supervisor assigned' }}</p>
          <p class="text-xs text-slate-500">{{ plan.approver?.position ?? 'Supervisor' }}</p>
        </div>
      </div>
    </AppCard>

    <DigitalSignaturePin
      :show="!!pinAction"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      :loading="pinBusy"
      :server-error="pinError"
      :confirm-label="pinAction === 'approve' ? 'Approve & sign' : 'Sign & submit'"
      @confirm="confirmPin"
      @cancel="pinAction = null"
    />

    <AppModal :show="returning" title="Return plan to the teacher" size="md" @close="returning = false">
      <AppTextarea v-model="returnReason" :rows="4" label="What should be changed?" required :error="returnError" />
      <div class="mt-4 flex justify-end gap-2">
        <AppButton variant="secondary" @click="returning = false">Cancel</AppButton>
        <AppButton :disabled="!returnReason.trim()" @click="sendReturn">Return plan</AppButton>
      </div>
    </AppModal>
  </AdminLayout>
</template>
