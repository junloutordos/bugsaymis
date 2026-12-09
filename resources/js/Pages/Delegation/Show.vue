<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import { ArrowDownTrayIcon, ArrowLeftIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import StatusStepper from '@/Components/Delegation/StatusStepper.vue'
import Timeline from '@/Components/Delegation/Timeline.vue'
import LedgerTable from '@/Components/Delegation/LedgerTable.vue'
import { promptReason, confirmThen, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'
import { fmtDate, statusColor } from '@/Utils/delegation'

const props = defineProps({
  request: { type: Object, required: true },
  events: { type: Array, default: () => [] },
  ledger: { type: Array, default: () => [] },
  can: { type: Object, default: () => ({}) },
})

const busy = ref(false)
const r = computed(() => props.request)
const isImage = computed(() => (r.value.so.file_mime || '').startsWith('image/'))

async function call(name, body, message) {
  busy.value = true
  try {
    await axios.post(route(name, r.value.id), body)
    notifySuccess(message)
    router.reload()
  } catch (e) { notifyError(errorMessage(e)) } finally { busy.value = false }
}

const respond = async (accept) => {
  let note = null
  if (!accept) { note = await promptReason({ title: 'Decline this request?', label: 'Reason', confirmText: 'Decline', destructive: true }); if (note === null) return }
  call('delegation.requests.respond', { accept, note }, accept ? 'Accepted' : 'Declined')
}
const approve = () => confirmThen({ title: 'Approve this delegation?', text: `${r.value.delegate.name} will be able to approve for ${r.value.delegator.name} from ${fmtDate(r.value.starts_on)} to ${fmtDate(r.value.ends_on)}.`, confirmText: 'Approve' }, () => call('delegation.requests.approve', {}, 'Delegation approved'))
const reasoned = (name, title, confirmText, message, destructive = true) => async () => {
  const reason = await promptReason({ title, label: 'Reason', confirmText, destructive })
  if (reason !== null) call(name, { reason }, message)
}
const sendBack = reasoned('delegation.requests.return', 'Return for revision', 'Return', 'Returned to the requester', false)
const reject = reasoned('delegation.requests.reject', 'Reject this request', 'Reject', 'Request rejected')
const revoke = reasoned('delegation.requests.revoke', 'Revoke this delegation', 'Revoke', 'Delegation revoked')
const cancel = () => confirmThen({ title: 'Cancel this request?', text: 'The request will be withdrawn.', confirmText: 'Cancel request', destructive: true }, () => call('delegation.requests.cancel', {}, 'Request cancelled'))

const hasActions = computed(() => Object.values(props.can).some(Boolean))
</script>

<template>
  <Head :title="`Delegation ${request.request_no}`" />
  <AdminLayout :title="`Delegation ${request.request_no}`">
    <div class="mx-auto max-w-5xl space-y-6">
      <Link :href="route('delegation.index')" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700"><ArrowLeftIcon class="h-4 w-4" />All delegations</Link>

      <!-- Summary -->
      <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
          <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ request.request_no }}</p>
            <h1 class="mt-1 text-xl font-semibold text-slate-900">{{ request.delegate.name }} acts for {{ request.delegator.name }}</h1>
            <p class="mt-0.5 text-sm text-slate-500">{{ fmtDate(request.starts_on) }} – {{ fmtDate(request.ends_on) }}</p>
          </div>
          <AppBadge :color="request.in_force ? 'indigo' : statusColor(request.status)">{{ request.in_force ? 'In force' : request.status_label }}</AppBadge>
        </div>
        <div class="mt-5"><StatusStepper :request="request" /></div>

        <dl class="mt-6 grid grid-cols-1 gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
          <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Approver</dt><dd class="mt-0.5 text-slate-900">{{ request.delegator.name }}<span v-if="request.delegator.position" class="block text-xs text-slate-500">{{ request.delegator.position }}</span></dd></div>
          <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Acts in their place</dt><dd class="mt-0.5 text-slate-900">{{ request.delegate.name }}<span v-if="request.delegate.position" class="block text-xs text-slate-500">{{ request.delegate.position }}</span></dd></div>
          <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Filed by</dt><dd class="mt-0.5 text-slate-900">{{ request.filed_by }}</dd></div>
          <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Approver’s own approvals</dt><dd class="mt-0.5 text-slate-900">{{ request.pause_delegator ? 'Paused during the period' : 'Stay active' }}</dd></div>
          <div v-if="request.reason" class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Reason</dt><dd class="mt-0.5 text-slate-900">{{ request.reason }}</dd></div>
          <div v-if="request.decision_note" class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Decision note{{ request.decided_by ? ` · ${request.decided_by}` : '' }}</dt><dd class="mt-0.5 text-slate-900">{{ request.decision_note }}</dd></div>
        </dl>

        <div v-if="hasActions" class="mt-6 flex flex-col gap-2 border-t border-slate-100 pt-4 sm:flex-row sm:flex-wrap sm:justify-end">
          <template v-if="can.respond">
            <AppButton variant="secondary" class="justify-center" :disabled="busy" @click="respond(false)">Decline</AppButton>
            <AppButton class="justify-center" :disabled="busy" @click="respond(true)">Accept</AppButton>
          </template>
          <template v-if="can.decide">
            <AppButton variant="secondary" class="justify-center" :disabled="busy" @click="sendBack">Return for revision</AppButton>
            <AppButton variant="danger" class="justify-center" :disabled="busy" @click="reject">Reject</AppButton>
            <AppButton class="justify-center" :disabled="busy" @click="approve">Approve delegation</AppButton>
          </template>
          <AppButton v-if="can.revoke" variant="danger" class="justify-center" :disabled="busy" @click="revoke">Revoke</AppButton>
          <AppButton v-if="can.cancel" variant="secondary" class="justify-center" :disabled="busy" @click="cancel">Cancel request</AppButton>
        </div>
      </div>

      <!-- Special Order evidence -->
      <AppCard title="Special Order" subtitle="The evidence this delegation rests on">
        <div class="flex items-start gap-3">
          <DocumentTextIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
          <div class="min-w-0">
            <p class="text-sm font-semibold text-slate-900">{{ request.so.number || '—' }}</p>
            <p v-if="request.so.title" class="text-sm text-slate-600">{{ request.so.title }}</p>
            <p class="text-xs text-slate-500">{{ request.so.source === 'issuance' ? 'Tagged from Official Issuances' : 'Uploaded scan' }}<template v-if="request.so.date"> · dated {{ fmtDate(request.so.date) }}</template></p>
          </div>
        </div>
        <template v-if="request.so.file_url">
          <iframe v-if="!isImage" :src="request.so.file_url" title="Special Order" class="mt-4 h-[28rem] w-full rounded-lg border border-slate-200 bg-white" />
          <img v-else :src="request.so.file_url" alt="Special Order scan" class="mt-4 max-h-[32rem] w-full rounded-lg border border-slate-200 bg-white object-contain" />
          <a :href="request.so.file_url" target="_blank" rel="noopener" class="mt-2 inline-block text-sm font-medium text-indigo-600 hover:text-indigo-700">Open in a new tab</a>
        </template>
      </AppCard>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <AppCard title="Audit trail"><Timeline :events="events" /></AppCard>
        <AppCard title="Actions taken under this delegation" :subtitle="ledger.length ? `${ledger.length} recorded` : null"><LedgerTable :rows="ledger" /></AppCard>
      </div>

      <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
        <AppButton as="a" variant="secondary" class="justify-center" :href="route('delegation.requests.export', [request.id, 'pdf'])"><ArrowDownTrayIcon class="h-4 w-4" />Download PDF record</AppButton>
        <AppButton as="a" variant="secondary" class="justify-center" :href="route('delegation.requests.export', [request.id, 'xlsx'])"><ArrowDownTrayIcon class="h-4 w-4" />Download Excel</AppButton>
      </div>
    </div>
  </AdminLayout>
</template>
