<!-- One request as its requester sees it: stub, progress, and what they may still do. -->
<script setup>
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import ClaimStub from './ClaimStub.vue'
import Timeline from './Timeline.vue'
import Requirements from './Requirements.vue'
import { peso, day, CLASSES } from './format'

const props = defineProps({
  request: { type: Object, required: true },
  claimLocation: { type: String, default: '' },
  resubmitUrl: { type: String, required: true },
  cancelUrl: { type: String, required: true },
  slipUrl: { type: String, default: null },
  orderUrl: { type: String, default: null },
  surveyUrl: { type: String, default: null },
})

const form = useForm({ attachments: [] })
const confirming = ref(false)
</script>

<template>
  <div class="space-y-4">
    <div data-help="rc-track-stub"><ClaimStub :request="request" /></div>
    <div v-if="request.reason" class="rounded-xl border border-warning-100 bg-warning-50 p-4 text-sm text-warning-700">
      <p class="font-semibold">{{ request.status === 'returned' ? 'The office needs more from you' : 'Note from the office' }}</p>
      <p class="whitespace-pre-line">{{ request.reason }}</p>
    </div>
    <div v-if="request.status === 'returned'" class="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
      <p class="text-sm font-semibold text-slate-800">Attach only what needs replacing</p>
      <Requirements v-model="form.attachments" :items="request.requirements" />
      <p v-if="form.errors.attachments" class="text-sm text-danger-600">{{ form.errors.attachments }}</p>
      <AppButton :loading="form.processing" @click="form.post(resubmitUrl, { preserveScroll: true, onSuccess: () => form.reset() })">Send back to the office</AppButton>
    </div>
    <div data-help="rc-track-timeline" class="rounded-2xl border border-slate-200 bg-white p-5">
      <h2 class="mb-3 text-sm font-semibold text-slate-900">Where your request is</h2>
      <Timeline :steps="request.timeline" />
    </div>
    <div data-help="rc-track-documents" class="rounded-2xl border border-slate-200 bg-white p-5">
      <h2 class="mb-2 text-sm font-semibold text-slate-900">Documents</h2>
      <div v-for="item in request.items" :key="item.name" class="flex justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0">
        <span class="min-w-0">
          <span :class="['block font-medium', item.disapproved ? 'text-slate-400 line-through' : 'text-slate-800']">{{ item.name }}</span>
          <span class="block text-xs text-slate-500">{{ item.processing_days }} working days, {{ CLASSES[item.arta_class] }}<template v-if="item.due_date">, due {{ day(item.due_date) }}</template></span>
        </span>
        <span class="font-semibold text-slate-800">{{ peso(item.total) }}</span>
      </div>
      <p class="mt-3 text-xs text-slate-500">Claim in person with a valid ID. {{ claimLocation }}</p>
      <div data-help="rc-track-actions" class="mt-3 flex flex-wrap gap-2">
        <AppButton v-if="surveyUrl && request.can_survey" as="link" :href="surveyUrl">Rate our service</AppButton>
        <AppButton v-if="orderUrl && request.order_number" as="a" variant="secondary" :href="orderUrl" target="_blank">Print order of payment</AppButton>
        <AppButton v-if="slipUrl" as="a" variant="secondary" :href="slipUrl" target="_blank">Print request slip</AppButton>
        <AppButton v-if="request.can_cancel && !confirming" variant="ghost" @click="confirming = true">Cancel request</AppButton>
        <AppButton v-if="confirming" variant="danger" @click="form.post(cancelUrl, { preserveScroll: true })">Yes, cancel it</AppButton>
        <AppButton v-if="confirming" variant="secondary" @click="confirming = false">Keep it</AppButton>
      </div>
    </div>
  </div>
</template>
