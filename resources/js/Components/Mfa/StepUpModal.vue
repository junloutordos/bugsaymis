<script setup>
/* "Confirm it's you" — asked before a sensitive action when the last code was more than a few minutes ago. */
import { ref, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import CodeInput from '@/Components/Mfa/CodeInput.vue'
import { stepUpOpen, finishStepUp } from '@/Composables/useStepUp'

const code = ref('')
const error = ref('')
const busy = ref(false)

watch(stepUpOpen, (open) => { if (open) { code.value = ''; error.value = '' } })

async function submit() {
  if (code.value.length !== 6 || busy.value) return
  busy.value = true
  error.value = ''
  try {
    await axios.post(route('mfa.step-up.verify'), { code: code.value })
    finishStepUp(true)
  } catch (e) {
    if (e.response?.status === 401) { window.location.href = '/login'; return }
    error.value = e.response?.data?.message || 'That code did not work.'
    code.value = ''
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AppModal :show="stepUpOpen" title="Confirm it's you" size="sm" :close-on-backdrop="false" @close="finishStepUp(false)">
    <p class="text-sm text-slate-600">Enter the 6-digit code from your authenticator app to continue.</p>
    <div class="mt-5"><CodeInput v-model="code" :error="error" :disabled="busy" @complete="submit" /></div>
    <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
      <AppButton variant="secondary" class="justify-center" @click="finishStepUp(false)">Cancel</AppButton>
      <AppButton class="justify-center" :loading="busy" :disabled="code.length !== 6" @click="submit">Continue</AppButton>
    </div>
  </AppModal>
</template>
