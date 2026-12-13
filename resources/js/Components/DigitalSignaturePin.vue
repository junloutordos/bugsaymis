<script setup>
import { computed, ref, watch } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { getPasskey, passkeysSupported } from '@/Composables/usePasskeys'
import { FingerPrintIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
    show:          { type: Boolean, default: false },
    hasPin:        { type: Boolean, default: false },
    signatureUri:  { type: String,  default: null },
    loading:       { type: Boolean, default: false },
    confirmLabel:  { type: String,  default: 'Confirm' },
    serverError:   { type: String,  default: '' },
    // Bulk flows that sign several items off one tap pass how many (the server caps it).
    uses:          { type: Number,  default: 1 },
})

const emit = defineEmits(['confirm', 'cancel'])

// An Administrator viewing as another user cannot type that user's PIN: signing runs as a Rehearsal.
const rehearsal = computed(() => !!usePage().props.impersonating?.rehearsal_enabled)

// Signing needs a PIN. Without one there is nothing to confirm, only a way to set it up.
// The shared prop covers pages that do not pass has-pin themselves.
const pinSet = computed(() => props.hasPin || !!usePage().props.hasSigningPin)
const needsPin = computed(() => !pinSet.value && !rehearsal.value)

// Filing and approving are stamped with the saved signature picture, so without one there is nothing to sign with.
// Some pages do not pass signature-uri, so the signed-in user's own image counts too.
const hasImage   = computed(() => !!props.signatureUri || !!usePage().props.auth?.user?.electronic_signature)
const needsImage = computed(() => !hasImage.value && !rehearsal.value)
const blocked    = computed(() => needsPin.value || needsImage.value)

const pin   = ref('')
const error = ref('')

// Passkey signing: opted in on the Digital Signature page. The PIN stays one click away.
const passkeyMode = computed(() => !!usePage().props.signingPasskey && pinSet.value && !blocked.value && !rehearsal.value && props.uses <= 20 && passkeysSupported())
const showPinPad  = ref(false)
const passkeyBusy = ref(false)
const passkeyNote = ref('')

watch(() => props.show, (val) => {
    if (!val) { pin.value = ''; error.value = ''; showPinPad.value = false; passkeyNote.value = '' }
})

async function signWithPasskey() {
    if (passkeyBusy.value || props.loading) return
    passkeyBusy.value = true
    passkeyNote.value = ''
    try {
        const { data: options } = await axios.post(route('profile.signature.passkey.options'))
        const result = await getPasskey(options)
        if (result.status === 'cancelled') { passkeyNote.value = 'No passkey was used. Try again, or use your PIN.'; return }
        if (result.status === 'error') { passkeyNote.value = result.message; return }
        await axios.post(route('profile.signature.passkey.verify'), { credential: result.credential, uses: props.uses })
        emit('confirm', 'passkey')
    } catch (e) {
        passkeyNote.value = e.response?.data?.message || 'The passkey could not be checked. Try again, or use your PIN.'
    } finally {
        passkeyBusy.value = false
    }
}

function confirm() {
    error.value = ''
    if (!rehearsal.value && !/^\d{6}$/.test(pin.value)) {
        error.value = 'Enter your 6-digit signature PIN.'
        return
    }
    emit('confirm', pin.value || (rehearsal.value ? '000000' : ''))
}

function cancel() {
    pin.value = ''; error.value = ''
    emit('cancel')
}
</script>

<template>
    <Teleport to="body">
        <div v-if="props.show"
             class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm px-4">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-sm p-6 space-y-4">

                <!-- Header -->
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-lg bg-indigo-50 flex items-center justify-center shrink-0">
                        <FingerPrintIcon class="w-5 h-5 text-indigo-600" />
                    </div>
                    <div>
                        <p class="font-semibold text-slate-800 text-sm">Digital Signature</p>
                        <p class="text-xs text-slate-500">
                            {{ needsImage ? 'A saved signature image is required to sign.' : pinSet ? (passkeyMode && !showPinPad ? 'Use your passkey to sign this document.' : 'Enter your PIN to sign this document.') : (needsPin ? 'A signature PIN is required to sign.' : 'Rehearsal: nothing will be signed.') }}
                        </p>
                    </div>
                </div>

                <!-- Signature preview -->
                <div v-if="props.signatureUri"
                     class="theme-light bg-slate-50 border border-slate-200 rounded-lg py-3 flex items-center justify-center min-h-[60px]">
                    <img :src="props.signatureUri" alt="Your signature"
                         class="max-h-14 max-w-[200px] object-contain" />
                </div>
                <div v-else-if="needsImage" class="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                    <ShieldCheckIcon class="w-4 h-4 shrink-0 mt-0.5" />
                    <span>You have not saved a signature image, so you cannot file or approve yet.
                        <Link :href="route('profile.signature')" class="font-semibold underline">Upload your signature</Link>, then come back.</span>
                </div>

                <!-- Passkey (opted in on the Digital Signature page) -->
                <div v-if="passkeyMode && !showPinPad" class="space-y-2">
                    <button @click="signWithPasskey" :disabled="passkeyBusy || props.loading"
                            class="w-full flex items-center justify-center gap-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white px-4 py-2.5 rounded-lg text-sm font-medium transition-colors">
                        <FingerPrintIcon class="w-4 h-4" />
                        {{ passkeyBusy ? 'Waiting for your passkey…' : (props.loading ? 'Processing…' : 'Sign with passkey') }}
                    </button>
                    <p v-if="passkeyNote || props.serverError" class="text-xs text-red-600">{{ passkeyNote || props.serverError }}</p>
                    <button type="button" @click="showPinPad = true" class="text-xs text-slate-500 hover:text-slate-700 underline">Use PIN instead</button>
                </div>

                <!-- PIN input (only if user has PIN) -->
                <div v-else-if="!blocked">
                    <label class="app-label">Signature PIN</label>
                    <input v-model="pin"
                           type="password"
                           maxlength="6"
                           inputmode="numeric"
                           pattern="\d*"
                           placeholder="••••••"
                           @keyup.enter="confirm"
                           class="app-input tracking-[0.4em]" />
                    <p v-if="rehearsal" class="mt-1 text-xs text-amber-700">Rehearsal: leave the PIN empty. Nothing will be signed or saved.</p>
                    <p v-if="error || props.serverError" class="mt-1 text-xs text-red-600">{{ error || props.serverError }}</p>
                    <button v-if="passkeyMode" type="button" @click="showPinPad = false" class="mt-2 text-xs text-slate-500 hover:text-slate-700 underline">Use passkey instead</button>
                </div>

                <!-- No PIN yet -->
                <div v-else-if="needsPin" class="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                    <ShieldCheckIcon class="w-4 h-4 shrink-0 mt-0.5" />
                    <span>You have not set a signature PIN, so you cannot sign yet.
                        <Link :href="route('profile.signature')" class="font-semibold underline">Set your PIN</Link>, then come back.</span>
                </div>

                <!-- Actions -->
                <div class="flex gap-2 justify-end pt-1">
                    <button @click="cancel" :disabled="props.loading"
                            class="px-4 py-2 text-sm text-slate-600 hover:text-slate-800 disabled:opacity-50">
                        Cancel
                    </button>
                    <button v-if="!blocked && (!passkeyMode || showPinPad)" @click="confirm" :disabled="props.loading"
                            class="bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white px-4 py-2 rounded-lg text-sm font-medium transition-colors">
                        {{ props.loading ? 'Processing…' : props.confirmLabel }}
                    </button>
                </div>

            </div>
        </div>
    </Teleport>
</template>
