<script setup>
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import { DocumentTextIcon } from '@heroicons/vue/24/outline'
import { fmtDates } from '@/Composables/leaveTimeline.js'

// recall: one item of the leave page's `recalls` prop
const props = defineProps({ recall: { type: Object, required: true } })
const busy = ref(false)

const STATUS = { recommended: ['amber', 'Awaiting the Campus Director'], approved: ['green', 'Approved'], rejected: ['red', 'Declined'], withdrawn: ['slate', 'Withdrawn'] }

function acknowledge() {
  busy.value = true
  router.post(props.recall.acknowledge_url, {}, { preserveScroll: true, onFinish: () => { busy.value = false } })
}
</script>

<template>
  <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Recall for exigency of service · {{ recall.recall_no }}</p>
      <AppBadge :color="STATUS[recall.status]?.[0]">{{ STATUS[recall.status]?.[1] ?? recall.status }}</AppBadge>
    </div>
    <p class="mt-2 text-sm font-medium text-slate-900">{{ fmtDates(recall.dates) }}</p>
    <p class="mt-1 text-sm text-slate-600">{{ recall.exigency }}</p>
    <p v-if="recall.status === 'approved'" class="mt-2 text-xs text-slate-500">
      {{ recall.credits_restored }} day(s) restored to credits · approved by {{ recall.decided_by }}
    </p>
    <p v-else-if="recall.status === 'rejected' && recall.decision_remarks" class="mt-2 text-xs text-slate-500">Reason: {{ recall.decision_remarks }}</p>

    <div v-if="recall.memo_url || recall.can_acknowledge || recall.acknowledged_at" class="mt-3 flex flex-wrap items-center gap-2">
      <AppButton v-if="recall.memo_url" as="a" size="sm" variant="secondary" :href="recall.memo_url" target="_blank">
        <DocumentTextIcon class="mr-1.5 h-4 w-4" /> Recall memorandum
      </AppButton>
      <AppButton v-if="recall.can_acknowledge" size="sm" :loading="busy" @click="acknowledge">Acknowledge recall</AppButton>
      <AppBadge v-else-if="recall.acknowledged_at" color="green">Acknowledged</AppBadge>
    </div>
  </div>
</template>
