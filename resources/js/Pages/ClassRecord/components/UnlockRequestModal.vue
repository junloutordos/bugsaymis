<script setup>
import { computed, ref, watch } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import ApprovalPinField from './ApprovalPinField.vue'

const props = defineProps({
  show: Boolean,
  quarter: { type: Number, required: true },
  // quarters that will reopen together with this one (later locked quarters)
  alsoReopens: { type: Array, default: () => [] },
  mode: { type: String, default: 'request' }, // request | emergency
  hasPin: Boolean,
  busy: Boolean,
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'confirm'])

const reason = ref('')
const pin = ref('')
watch(() => props.show, (v) => { if (!v) { reason.value = ''; pin.value = '' } })

const emergency = computed(() => props.mode === 'emergency')
const reasonOk = computed(() => reason.value.trim().length >= 10)
const pinOk = computed(() => !props.hasPin || /^\d{6}$/.test(pin.value))
const reopenText = computed(() => [props.quarter, ...props.alsoReopens].map(q => `Q${q}`).join(', '))
</script>

<template>
  <AppModal :show="show" :title="emergency ? `Unlock Quarter ${quarter} now` : `Request to unlock Quarter ${quarter}`" size="md" @close="emit('close')">
    <div class="space-y-4">
      <p class="text-sm text-slate-600">
        <template v-if="emergency">
          This reopens the quarter immediately, without the approval chain. The reason is logged and the teacher is told.
        </template>
        <template v-else>
          Your request goes through the same approvers as a submission. If it is approved you can edit the quarter, then
          you must submit it for approval again.
        </template>
      </p>

      <div v-if="alsoReopens.length" class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">
        Later quarters build on this one, so they reopen together: <strong>{{ reopenText }}</strong>.
        Any of them that is still in review is cancelled.
      </div>

      <div>
        <label class="mb-1 block text-xs font-semibold text-slate-500">Reason</label>
        <textarea v-model="reason" rows="3" maxlength="1000"
          placeholder="What needs to change, and why it cannot wait?"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <p class="mt-1 text-xs text-slate-400">At least 10 characters.</p>
      </div>

      <ApprovalPinField v-if="hasPin" v-model="pin" :error="error" />
      <p v-else-if="error" class="text-sm text-danger-600">{{ error }}</p>
    </div>

    <template #footer>
      <AppButton variant="secondary" :disabled="busy" @click="emit('close')">Cancel</AppButton>
      <AppButton :variant="emergency ? 'warning' : 'primary'" :disabled="busy || !reasonOk || !pinOk"
        @click="emit('confirm', { reason: reason.trim(), pin: hasPin ? pin : null })">
        {{ busy ? 'Working…' : (emergency ? 'Unlock now' : 'Send request') }}
      </AppButton>
    </template>
  </AppModal>
</template>
