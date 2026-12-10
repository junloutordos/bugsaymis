<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import { PlusIcon, ShieldCheckIcon, InboxArrowDownIcon, ArrowUpOnSquareIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DelegationCard from '@/Components/Delegation/DelegationCard.vue'
import RequestWizard from '@/Components/Delegation/RequestWizard.vue'
import { promptReason, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'
import { fmtDate } from '@/Utils/delegation'

const props = defineProps({
  outgoing: { type: Array, default: () => [] },
  incoming: { type: Array, default: () => [] },
  eligibleDelegators: { type: Array, default: () => [] },
  canFileForOthers: { type: Boolean, default: false },
  modulesHonoured: { type: Array, default: () => [] },
  isAdministrator: { type: Boolean, default: false },
})

const tab = ref(props.incoming.some((r) => r.status === 'pending_acceptance') ? 'incoming' : 'outgoing')
const wizard = ref(false)

const tabs = computed(() => [
  { key: 'outgoing', label: 'Requested', icon: ArrowUpOnSquareIcon, count: props.outgoing.length },
  { key: 'incoming', label: 'Acting for others', icon: InboxArrowDownIcon, count: props.incoming.length, countTone: props.incoming.some((r) => r.status === 'pending_acceptance') ? 'amber' : undefined },
])
const rows = computed(() => (tab.value === 'outgoing' ? props.outgoing : props.incoming))
const acting = computed(() => props.incoming.filter((r) => r.in_force))
const canFile = computed(() => props.eligibleDelegators.length > 0)

async function respond({ request, accept }) {
  let note = null
  if (!accept) {
    note = await promptReason({ title: 'Decline this request?', text: `${request.delegator.name} asked you to act for them.`, label: 'Reason', confirmText: 'Decline', destructive: true })
    if (note === null) return
  }
  try {
    await axios.post(route('delegation.requests.respond', request.id), { accept, note })
    notifySuccess(accept ? 'Accepted' : 'Declined')
    router.reload()
  } catch (e) { notifyError(errorMessage(e)) }
}

const filed = () => { wizard.value = false; tab.value = 'outgoing'; router.reload() }
</script>

<template>
  <Head title="Delegation of Authority" />
  <AdminLayout title="Delegation of Authority">
    <div class="space-y-6">
      <AppPageHeader title="Delegation of Authority" subtitle="Let someone approve in your place while you are away. Every delegation is backed by a Special Order and approved by an Administrator." />

      <!-- Acting-for banners -->
      <div v-for="r in acting" :key="r.id" class="flex items-start gap-3 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3">
        <ShieldCheckIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
        <p class="text-sm text-indigo-950"><strong>Acting for {{ r.delegator.name }}</strong> until {{ fmtDate(r.ends_on) }} · Special Order {{ r.so.number }}. You approve as yourself; each decision is recorded as made for them.</p>
      </div>

      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <AppTabs v-model="tab" :tabs="tabs" variant="pills" />
        <AppButton v-if="canFile" class="justify-center" @click="wizard = true"><PlusIcon class="h-4 w-4" />New request</AppButton>
      </div>

      <div v-if="rows.length" class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <DelegationCard v-for="r in rows" :key="r.id" :request="r" :perspective="tab" @respond="respond" />
      </div>
      <EmptyState v-else :title="tab === 'outgoing' ? 'No delegation requests yet' : 'You are not acting for anyone'"
                  :subtitle="tab === 'outgoing' ? (canFile ? 'Going on leave or travel? File a request with the Special Order so work keeps moving.' : 'Only approvers can request a delegation.') : 'When someone delegates their approvals to you, it appears here for you to accept.'" />

      <p class="rounded-lg bg-slate-50 px-4 py-3 text-xs text-slate-500">
        <template v-if="modulesHonoured.length">Delegated approvals are honoured in: {{ modulesHonoured.join(', ') }}.</template>
        <template v-else>Delegated approvals take effect module by module as each is enabled. Until then, an approved delegation is recorded here but does not yet change what the delegate can approve.</template>
      </p>
    </div>

    <RequestWizard :show="wizard" :eligible-delegators="eligibleDelegators" :can-file-for-others="canFileForOthers" @close="wizard = false" @filed="filed" />
  </AdminLayout>
</template>
