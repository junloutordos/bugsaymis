<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { formatDate } from './slipUi'

const props = defineProps({
  slip: { type: Object, default: null },
})
const emit = defineEmits(['close', 'done'])

const { showError } = useErrorHandler()

const MIN_REASON = 10
const reason = ref('')
const submitting = ref(false)

watch(() => props.slip, () => { reason.value = '' })

const valid = computed(() => reason.value.trim().length >= MIN_REASON)

async function submit() {
  submitting.value = true
  try {
    const { data } = await axios.post(route('homeroom-attendance.admission-slips.void', props.slip.id), { reason: reason.value.trim() })
    emit('done', { message: data?.message ?? 'Slip voided.' })
  } catch (err) {
    showError(err, { fallback: 'Failed to void the slip.' })
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <AppModal :show="!!slip" title="Void this slip?" size="md" @close="emit('close')">
    <div v-if="slip" class="space-y-4">
      <p class="text-sm text-slate-600">
        <strong class="text-slate-900">{{ slip.student_name }}</strong>, {{ slip.infraction_type_label }} on {{ formatDate(slip.infraction_date) }}
        <span class="text-slate-400">(slip #{{ slip.id }})</span>
      </p>

      <div class="flex gap-3 rounded-xl border border-red-200 bg-red-50/70 p-3.5">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-red-600" />
        <ul class="list-disc space-y-1 pl-4 text-xs text-red-900">
          <li>The slip disappears from every list, the signing queues and printing.</li>
          <li>The items go back to Pending, marked as not yet determined, so you can issue a correct slip.</li>
          <li>Signers are notified. The reason below is kept in the slip's history.</li>
        </ul>
      </div>

      <div>
        <label class="app-label" for="void-reason">Reason <span class="text-red-500">*</span></label>
        <textarea
          id="void-reason"
          v-model="reason"
          rows="3"
          maxlength="500"
          class="app-input"
          placeholder="e.g. Issued for the wrong date."
        ></textarea>
        <p class="mt-1 text-xs" :class="reason.trim().length && !valid ? 'text-red-600' : 'text-slate-400'">At least {{ MIN_REASON }} characters.</p>
      </div>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Keep the slip</AppButton>
      <AppButton variant="danger" :loading="submitting" :disabled="!valid" @click="submit">Void slip</AppButton>
    </template>
  </AppModal>
</template>
