<script setup>
/* File a delegation-of-authority request: who and when → Special Order → review. */
import { ref, reactive, computed, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import DelegatePicker from '@/Components/Delegation/DelegatePicker.vue'
import SoEvidencePicker from '@/Components/Delegation/SoEvidencePicker.vue'
import { notifySuccess, errorMessage } from '@/Composables/useConfirm'
import { fmtDate } from '@/Utils/delegation'

const props = defineProps({
  show: { type: Boolean, default: false },
  eligibleDelegators: { type: Array, default: () => [] },
  canFileForOthers: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'filed'])

const today = new Date().toISOString().slice(0, 10)
const step = ref(1)
const busy = ref(false)
const errors = ref({})
const message = ref('')

const blankSo = () => ({ source: 'issuance', issuance: null, number: '', date: '', file: '', filename: '', size: 0, mime: '' })
const form = reactive({ delegator: null, delegate: null, starts_on: today, ends_on: '', reason: '', pause: false, so: blankSo() })

watch(() => props.show, (open) => {
  if (!open) return
  step.value = 1; errors.value = {}; message.value = ''
  Object.assign(form, { delegator: props.eligibleDelegators.length === 1 ? props.eligibleDelegators[0] : null, delegate: null, starts_on: today, ends_on: '', reason: '', pause: false, so: blankSo() })
})

const pickDelegator = computed(() => props.canFileForOthers || props.eligibleDelegators.length > 1)
const stepOneReady = computed(() => form.delegator && form.delegate && form.starts_on && form.ends_on && form.ends_on >= form.starts_on)
const stepTwoReady = computed(() => (form.so.source === 'issuance' ? !!form.so.issuance : !!(form.so.number.trim() && form.so.date && form.so.file)))

function payload() {
  const so = form.so.source === 'issuance'
    ? { source: 'issuance', issuance_id: form.so.issuance?.id }
    : { source: 'upload', number: form.so.number, date: form.so.date, file: form.so.file, filename: form.so.filename }
  return { delegator_id: form.delegator.id, delegate_id: form.delegate.id, starts_on: form.starts_on, ends_on: form.ends_on, reason: form.reason || null, pause_delegator: form.pause, so }
}

const flat = (errs) => Object.fromEntries(Object.entries(errs || {}).map(([k, v]) => [k.replace(/^so\./, 'so_'), Array.isArray(v) ? v[0] : v]))

async function submit() {
  busy.value = true; errors.value = {}; message.value = ''
  try {
    await axios.post(route('delegation.requests.store'), payload())
    notifySuccess('Request filed')
    emit('filed')
  } catch (e) {
    if (e.response?.status === 422) {
      errors.value = flat(e.response.data.errors)
      step.value = ['delegator_id', 'delegate_id', 'starts_on', 'ends_on'].some((k) => errors.value[k]) ? 1 : 2
    } else {
      message.value = errorMessage(e)
    }
  } finally { busy.value = false }
}

const titles = ['Who and when', 'Special Order', 'Review and submit']
const inputCls = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
</script>

<template>
  <AppModal :show="show" title="Delegate approval authority" :subtitle="`Step ${step} of 3 · ${titles[step - 1]}`" size="2xl" :close-on-backdrop="false" @close="emit('close')">
    <div class="mb-5 flex gap-1.5" aria-hidden="true">
      <span v-for="n in 3" :key="n" class="h-1 flex-1 rounded-full" :class="n <= step ? 'bg-indigo-600' : 'bg-slate-200'" />
    </div>

    <!-- 1 · who and when -->
    <div v-show="step === 1" class="space-y-4">
      <DelegatePicker v-if="pickDelegator" v-model="form.delegator" label="Approver whose authority is delegated" :options="eligibleDelegators" placeholder="Search approvers" :error="errors.delegator_id" />
      <div v-else-if="form.delegator" class="rounded-lg bg-slate-50 px-3 py-2.5 text-sm text-slate-700">Delegating the approvals of <strong class="text-slate-900">{{ form.delegator.name }}</strong></div>
      <p v-else class="rounded-lg bg-amber-50 px-3 py-2.5 text-sm text-amber-800">Only approvers (division chiefs, unit heads, academic unit heads and similar roles) can delegate their authority.</p>

      <DelegatePicker v-model="form.delegate" label="Will act in their place" :error="errors.delegate_id" />

      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div>
          <label for="doa-start" class="mb-1.5 block text-xs font-medium text-slate-600">From <span class="text-red-500">*</span></label>
          <input id="doa-start" v-model="form.starts_on" type="date" :min="today" :class="inputCls" />
          <p v-if="errors.starts_on" class="mt-1 text-xs text-red-600" role="alert">{{ errors.starts_on }}</p>
        </div>
        <div>
          <label for="doa-end" class="mb-1.5 block text-xs font-medium text-slate-600">Until <span class="text-red-500">*</span></label>
          <input id="doa-end" v-model="form.ends_on" type="date" :min="form.starts_on || today" :class="inputCls" />
          <p v-if="errors.ends_on" class="mt-1 text-xs text-red-600" role="alert">{{ errors.ends_on }}</p>
          <p v-else class="mt-1 text-xs text-slate-500">Required. It should match the period in the Special Order.</p>
        </div>
      </div>

      <AppTextarea v-model="form.reason" label="Reason (optional)" :rows="2" placeholder="e.g. Official travel, annual leave" />

      <div class="rounded-lg border border-slate-200 p-3">
        <div class="flex items-start gap-3">
          <AppSwitch v-model="form.pause" label="Pause the approver's own approvals during this period" />
          <span class="text-sm font-medium text-slate-800">Pause the approver's own approvals during this period</span>
        </div>
        <p class="mt-1.5 text-xs text-slate-500">When on, only the delegate can decide the approver's items while this is in force. Off by default so the approver can still act if needed; either way every decision is recorded.</p>
      </div>
    </div>

    <!-- 2 · Special Order -->
    <div v-show="step === 2">
      <SoEvidencePicker v-model="form.so" :errors="errors" />
    </div>

    <!-- 3 · review -->
    <div v-if="step === 3" class="space-y-4">
      <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200 text-sm">
        <div class="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:justify-between"><dt class="text-slate-500">Approver</dt><dd class="font-medium text-slate-900">{{ form.delegator?.name }}</dd></div>
        <div class="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:justify-between"><dt class="text-slate-500">Acts in their place</dt><dd class="font-medium text-slate-900">{{ form.delegate?.name }}</dd></div>
        <div class="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:justify-between"><dt class="text-slate-500">Period</dt><dd class="font-medium text-slate-900">{{ fmtDate(form.starts_on) }} – {{ fmtDate(form.ends_on) }}</dd></div>
        <div class="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:justify-between"><dt class="text-slate-500">Special Order</dt><dd class="font-medium text-slate-900">{{ form.so.source === 'issuance' ? `${form.so.issuance?.number} · from Issuances` : `${form.so.number} · scan attached` }}</dd></div>
        <div class="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:justify-between"><dt class="text-slate-500">Approver's own approvals</dt><dd class="font-medium text-slate-900">{{ form.pause ? 'Paused during the period' : 'Stay active' }}</dd></div>
      </dl>
      <p class="rounded-lg bg-indigo-50 px-3 py-2.5 text-sm text-indigo-900">{{ form.delegate?.name }} will be asked to accept. Then an Administrator reviews the Special Order and approves. Nothing takes effect until then.</p>
      <p v-if="message" class="text-sm text-red-600" role="alert">{{ message }}</p>
    </div>

    <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-between">
      <AppButton variant="secondary" class="justify-center" @click="step === 1 ? emit('close') : step--">{{ step === 1 ? 'Cancel' : 'Back' }}</AppButton>
      <AppButton v-if="step === 1" class="justify-center" :disabled="!stepOneReady" @click="step = 2">Next: Special Order</AppButton>
      <AppButton v-else-if="step === 2" class="justify-center" :disabled="!stepTwoReady" @click="step = 3">Review</AppButton>
      <AppButton v-else class="justify-center" :loading="busy" @click="submit">Submit request</AppButton>
    </div>
  </AppModal>
</template>
