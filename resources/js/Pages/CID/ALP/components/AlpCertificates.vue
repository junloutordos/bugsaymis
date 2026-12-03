<script setup>
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import EmptyState from '@/Components/EmptyState.vue'

defineProps({ cycleId: { type: Number, required: true }, certificates: { type: Object, required: true } })
const emit = defineEmits(['sign'])

const STATUS = {
  pending_coordinator: ['For coordinator', 'warning'],
  pending_cid: ['For CID Chief', 'warning'],
  approved: ['Approved', 'success'],
  returned: ['Returned', 'danger'],
}
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 class="font-heading text-sm font-semibold text-slate-800">Completion certificates</h2>
          <p class="text-sm text-slate-500">Issued by the adviser after year-end closing, approved by the ALP Coordinator and the CID Chief, then ready to download.</p>
          <p v-if="!certificates.closed" class="mt-1 text-sm text-warning-700">Close the ALP year first.</p>
          <p v-else-if="certificates.stage && !certificates.canSign" class="mt-1 text-sm text-slate-600">Waiting for {{ certificates.waitingFor || 'a signatory to be assigned' }}.</p>
        </div>
        <AppButton v-if="certificates.canSign" variant="success" @click="emit('sign')">
          {{ certificates.stage === 'adviser' ? `Sign and issue (${certificates.toIssue})` : 'Approve and sign all' }}
        </AppButton>
      </div>
    </AppCard>

    <AppCard v-if="certificates.rows.length">
      <ul class="divide-y divide-slate-100">
        <li v-for="row in certificates.rows" :key="row.id" class="flex flex-wrap items-center gap-2 py-3 first:pt-0 last:pb-0">
          <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-slate-800">{{ row.name }}</p>
            <p class="text-xs text-slate-500">{{ row.certificate_no }}<span v-if="row.grade_section"> · {{ row.grade_section }}</span></p>
          </div>
          <AppBadge :color="STATUS[row.status][1]">{{ STATUS[row.status][0] }}</AppBadge>
          <AppButton v-if="row.status === 'approved'" as="a" :href="route('alp.members.certificate', [cycleId, row.membership_id])" target="_blank" size="sm" variant="secondary">Download</AppButton>
        </li>
      </ul>
      <a :href="route('alp.certificates.preview', cycleId)" target="_blank" rel="noopener" class="mt-3 inline-block text-sm font-medium text-indigo-600 hover:text-indigo-700">Preview how the certificate prints</a>
    </AppCard>
    <EmptyState v-else title="No certificates yet" />
  </div>
</template>
