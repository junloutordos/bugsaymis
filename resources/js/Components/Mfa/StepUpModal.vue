<script setup>
/* "Confirm it's you" — asked before a sensitive action when the last code was more than a few minutes ago. */
import { ref, watch, computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { FingerPrintIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import CodeInput from '@/Components/Mfa/CodeInput.vue'
import { stepUpOpen, finishStepUp } from '@/Composables/useStepUp'
import { getPasskey, passkeysSupported } from '@/Composables/usePasskeys'

const code = ref('')
const error = ref('')
const busy = ref(false)
const page = usePage()
const passkeyAvailable = computed(() => !!page.props.mfaStatus?.passkey && passkeysSupported())
const passkeyBusy = ref(false)
const note = ref('')

watch(stepUpOpen, (open) => { if (open) { code.value = ''; error.value = ''; note.value = '' } })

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

async function usePasskey() {
  if (passkeyBusy.value || busy.value) return
  passkeyBusy.value = true
  note.value = ''
  error.value = ''
  try {
    const { data: options } = await axios.post(route('mfa.step-up.passkey.options'))
    const result = await getPasskey(options)
    if (result.status === 'cancelled') { note.value = 'No passkey was used. You can try again, or enter a code.'; return }
    if (result.status === 'error') { note.value = result.message; return }
    await axios.post(route('mfa.step-up.passkey.verify'), { credential: result.credential })
    finishStepUp(true)
  } catch (e) {
    if (e.response?.status === 401) { window.location.href = '/login'; return }
    error.value = e.response?.data?.message || 'That passkey did not work.'
  } finally {
    passkeyBusy.value = false
  }
}
</script>

<!-- Layered above SweetAlert loaders and every other overlay; only the session-expired overlay and the error panel may be
     higher. tests/js/stepUpZIndex.test.mjs enforces it. -->
<template>
  <AppModal :show="stepUpOpen" title="Confirm it's you" size="sm" z-class="z-[9500]" :close-on-backdrop="false" @close="finishStepUp(false)">
    <p class="text-sm text-slate-600">{{ passkeyAvailable ? 'Use your passkey, or enter the 6-digit code from your authenticator app.' : 'Enter the 6-digit code from your authenticator app to continue.' }}</p>
    <div v-if="passkeyAvailable" class="mt-4">
      <AppButton variant="secondary" class="w-full justify-center" :loading="passkeyBusy" @click="usePasskey"><FingerPrintIcon class="h-5 w-5" />Use a passkey</AppButton>
      <p v-if="note" class="mt-2 text-center text-xs text-slate-500" role="status">{{ note }}</p>
      <div class="mt-4 flex items-center gap-3 text-xs text-slate-400" aria-hidden="true"><span class="h-px flex-1 bg-slate-200" />or enter a code<span class="h-px flex-1 bg-slate-200" /></div>
    </div>
    <div class="mt-5"><CodeInput v-model="code" :error="error" :disabled="busy" @complete="submit" /></div>
    <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
      <AppButton variant="secondary" class="justify-center" @click="finishStepUp(false)">Cancel</AppButton>
      <AppButton class="justify-center" :loading="busy" :disabled="code.length !== 6" @click="submit">Continue</AppButton>
    </div>
  </AppModal>
</template>
