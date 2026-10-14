<script setup>
import { computed } from 'vue'
import { PencilSquareIcon, LockClosedIcon, LockOpenIcon, PaperAirplaneIcon, ArrowUturnLeftIcon, CheckCircleIcon, XMarkIcon, UserPlusIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import QuarterStatusChip from './QuarterStatusChip.vue'
import ApprovalTimeline from './ApprovalTimeline.vue'

const props = defineProps({
  quarter: { type: Object, required: true },      // panel.quarters[n]
  readOnly: { type: Boolean, default: false },    // past school year / monitor view without a stage to act on
  verifyUrl: { type: Function, default: null },
})
const emit = defineEmits(['submit', 'withdraw', 'request-unlock', 'emergency-unlock', 'approve', 'return', 'reassign', 'co-sign'])

const q = computed(() => props.quarter)
const inReview = computed(() => ['awaiting_auh', 'awaiting_acidaa', 'awaiting_cid'].includes(q.value.state))
const showTimeline = computed(() => q.value.timeline?.length && q.value.state !== 'draft')

function dateLabel(iso) {
  return iso ? new Date(iso + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : ''
}
</script>

<template>
  <section class="border-b border-slate-100 bg-slate-50/50 px-5 py-4" :aria-label="`Quarter ${q.quarter} approval`">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-center gap-2">
        <h3 class="text-sm font-semibold text-slate-800">Quarter {{ q.quarter }} approval</h3>
        <QuarterStatusChip :state="q.state" />
        <span v-if="q.cycle > 1" class="text-xs text-slate-400">Submission {{ q.cycle }}</span>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <!-- Approver actions -->
        <template v-if="q.acting_stage">
          <AppButton size="sm" variant="secondary" @click="emit('return')">
            <ArrowUturnLeftIcon class="h-3.5 w-3.5" /> Return with reason
          </AppButton>
          <AppButton size="sm" variant="success" @click="emit('approve')">
            <CheckCircleIcon class="h-3.5 w-3.5" /> Approve and sign
          </AppButton>
        </template>

        <!-- Teacher actions -->
        <AppButton v-if="q.can_submit && !readOnly" size="sm" @click="emit('submit')">
          <PaperAirplaneIcon class="h-3.5 w-3.5" /> Submit Q{{ q.quarter }} for approval
        </AppButton>
        <AppButton v-if="q.can_cosign && !readOnly" size="sm" @click="emit('co-sign')">
          <PencilSquareIcon class="h-3.5 w-3.5" /> Sign as teacher
        </AppButton>
        <AppButton v-if="q.can_cancel" size="sm" variant="secondary" @click="emit('withdraw')">
          <XMarkIcon class="h-3.5 w-3.5" /> Withdraw
        </AppButton>
        <AppButton v-if="q.can_reassign" size="sm" variant="secondary" @click="emit('reassign')">
          <UserPlusIcon class="h-3.5 w-3.5" /> Reassign approver
        </AppButton>
        <AppButton v-if="q.can_request_unlock" size="sm" variant="secondary" @click="emit('request-unlock')">
          <LockOpenIcon class="h-3.5 w-3.5" /> Request unlock
        </AppButton>
        <AppButton v-if="q.can_emergency_unlock" size="sm" variant="warning" @click="emit('emergency-unlock')">
          <LockOpenIcon class="h-3.5 w-3.5" /> Unlock now (admin)
        </AppButton>
      </div>
    </div>

    <!-- State messages -->
    <p v-if="q.state === 'draft' && !q.can_submit && q.submit_blocked_reason && !readOnly" class="mt-2 text-xs text-slate-500">
      {{ q.submit_blocked_reason }}
    </p>
    <p v-else-if="q.state === 'draft' && q.opens_on" class="mt-2 text-xs text-slate-500">
      Quarter ended {{ dateLabel(q.opens_on) }} — ready to submit when your scores are in.
    </p>

    <div v-if="q.state === 'returned'" class="mt-3 rounded-lg border border-danger-200 bg-danger-50 px-3 py-2 text-sm text-danger-600">
      <p class="font-medium">Returned for correction</p>
      <p class="mt-0.5 text-slate-700">{{ q.returned_reason }}</p>
    </div>

    <div v-if="q.state === 'unlock_pending' && q.unlock" class="mt-3 rounded-lg border border-warning-200 bg-warning-50 px-3 py-2 text-sm">
      <p class="font-medium text-warning-700">Unlock requested — waiting for approval</p>
      <p class="mt-0.5 text-slate-700">{{ q.unlock.reason }}</p>
      <p v-if="q.unlock.cascade?.length > 1" class="mt-1 text-xs text-slate-500">
        Reopens together: {{ q.unlock.cascade.map(n => 'Q' + n).join(', ') }}
      </p>
    </div>

    <p v-if="q.state === 'approved'" class="mt-2 flex items-center gap-1.5 text-xs text-slate-500">
      <LockClosedIcon class="h-3.5 w-3.5" /> Locked. Scores, assessments and the roster are read-only.
    </p>
    <p v-else-if="q.state === 'reopened'" class="mt-2 text-xs text-indigo-600">
      Unlocked for correction. Submit it again when you are done — it goes through approval from the start.
    </p>

    <ApprovalTimeline v-if="showTimeline" class="mt-4" :steps="q.timeline" :verify-url="verifyUrl" />
  </section>
</template>
