<script setup>
import { ref, computed, onMounted } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTabs from '@/Components/AppTabs.vue'
import SignatureProofModal from './Partials/SignatureProofModal.vue'
import SignatureActivity from './Partials/SignatureActivity.vue'
import { confirmThen, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'
import {
    PencilSquareIcon,
    ArrowUpTrayIcon,
    KeyIcon,
    CheckCircleIcon,
    ExclamationTriangleIcon,
    LockClosedIcon,
    ShieldCheckIcon,
    ClockIcon,
    TrashIcon,
    FingerPrintIcon,
} from '@heroicons/vue/24/outline'
import axios from 'axios'
import { getPasskey, passkeysSupported } from '@/Composables/usePasskeys'

const props = defineProps({
    hasSignature: Boolean,
    hasPin: Boolean,
    signatureUri: { type: String, default: null },
    proofKind: { type: String, default: 'email' },
    locked: Boolean,
    lockedAt: { type: String, default: null },
    changedAt: { type: String, default: null },
    activity: { type: Array, default: () => [] },
    passkey: { type: Object, default: () => ({ available: false, enabled: false, hasPasskey: false }) },
})

const fmt = (iso) => new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
const reload = () => router.reload({ only: ['hasSignature', 'hasPin', 'signatureUri', 'locked', 'lockedAt', 'changedAt', 'activity', 'passkey'] })

// ── Proof of identity ────────────────────────────────────────────────────────
// Authenticator users: the global step-up modal handles 428 and replays the request.
// Everyone else: a 409 opens the emailed-code modal, then the request is repeated once.
const proofOpen = ref(false)
let proofWaiter = null

function askEmailProof() {
    return new Promise((resolve, reject) => {
        proofWaiter = { resolve, reject }
        proofOpen.value = true
    })
}
function proofVerified() { proofOpen.value = false; proofWaiter?.resolve(); proofWaiter = null }
function proofClosed()   { proofOpen.value = false; proofWaiter?.reject({ cancelled: true }); proofWaiter = null }

async function withProof(fn) {
    try {
        return await fn()
    } catch (e) {
        if (e.response?.status === 409 && e.response.data?.proof_required === 'email') {
            await askEmailProof()
            return await fn()
        }
        throw e
    }
}

/** Maps a failed call onto the right inline error; returns the field errors for the caller. */
function fieldErrors(e) {
    if (e?.cancelled) return {}
    if (e.response?.status === 423) { reload(); return { _: 'Your signing is locked. Unlock it first.' } }
    const errs = e.response?.data?.errors ?? {}
    const out = {}
    for (const k in errs) out[k] = errs[k][0]
    if (!Object.keys(out).length) out._ = e.response?.data?.message ?? 'Something went wrong. Please try again.'
    return out
}

// ── Unlock ───────────────────────────────────────────────────────────────────
const unlocking = ref(false)
async function unlock() {
    unlocking.value = true
    try {
        await withProof(() => axios.post(route('profile.signature.unlock')))
        notifySuccess('Signing unlocked')
        reload()
    } catch (e) {
        if (!e?.cancelled) notifyError(errorMessage(e))
    } finally {
        unlocking.value = false
    }
}

// ── Tab ──────────────────────────────────────────────────────────────────────
const activeTab = ref('draw')
const tabs = [
    { key: 'draw',   label: 'Draw',   icon: PencilSquareIcon },
    { key: 'upload', label: 'Upload', icon: ArrowUpTrayIcon },
]

function selectTab(key) {
    activeTab.value = key
    if (key === 'draw') clearCanvas()
}

// ── Canvas drawing ────────────────────────────────────────────────────────────
const canvasRef   = ref(null)
const isDrawing   = ref(false)
const hasDraw     = ref(false)
let   ctx         = null
let   lastX       = 0
let   lastY       = 0

function initCanvas() {
    if (!canvasRef.value) return
    ctx = canvasRef.value.getContext('2d')
    ctx.strokeStyle = '#1e293b'
    ctx.lineWidth   = 2
    ctx.lineCap     = 'round'
    ctx.lineJoin    = 'round'
    clearCanvas()
}

function clearCanvas() {
    if (!ctx || !canvasRef.value) return
    ctx.clearRect(0, 0, canvasRef.value.width, canvasRef.value.height)
    hasDraw.value = false
}

function getPos(e) {
    const rect = canvasRef.value.getBoundingClientRect()
    const src  = e.touches ? e.touches[0] : e
    return {
        x: (src.clientX - rect.left) * (canvasRef.value.width / rect.width),
        y: (src.clientY - rect.top)  * (canvasRef.value.height / rect.height),
    }
}

function startDraw(e) {
    e.preventDefault()
    isDrawing.value = true
    const { x, y } = getPos(e)
    lastX = x; lastY = y
    ctx.beginPath()
    ctx.moveTo(x, y)
}

function draw(e) {
    if (!isDrawing.value) return
    e.preventDefault()
    const { x, y } = getPos(e)
    ctx.lineTo(x, y)
    ctx.stroke()
    lastX = x; lastY = y
    hasDraw.value = true
}

function stopDraw() {
    isDrawing.value = false
}

onMounted(() => {
    initCanvas()
})

// ── File upload tab ───────────────────────────────────────────────────────────
const uploadPreview = ref(null)
const fileInputRef  = ref(null)

function onFileChange(e) {
    const file = e.target.files[0]
    if (!file) return
    sigErrors.value = {}
    if (file.type !== 'image/png' || file.size > 500 * 1024) {
        uploadPreview.value = null
        e.target.value = ''
        sigErrors.value = { _: 'Use a PNG image under 500 KB.' }
        return
    }
    const reader = new FileReader()
    reader.onload = ev => { uploadPreview.value = ev.target.result }
    reader.readAsDataURL(file)
}

// ── Replace signature ─────────────────────────────────────────────────────────
const saving      = ref(false)
const sigErrors   = ref({})
const sigPin      = ref('')

async function saveSignature() {
    sigErrors.value = {}
    let base64 = null
    if (activeTab.value === 'draw') {
        if (!hasDraw.value) { sigErrors.value = { _: 'Please draw your signature first.' }; return }
        base64 = canvasRef.value.toDataURL('image/png')
    } else {
        if (!uploadPreview.value) { sigErrors.value = { _: 'Please select a PNG image.' }; return }
        base64 = uploadPreview.value
    }
    if (props.hasPin && !/^\d{6}$/.test(sigPin.value)) { sigErrors.value = { current_pin: 'Enter your current 6-digit PIN.' }; return }

    saving.value = true
    try {
        await withProof(() => axios.post(route('profile.signature.save'), { signature_base64: base64, current_pin: sigPin.value || null }))
        notifySuccess(props.hasSignature ? 'Signature replaced' : 'Signature saved')
        sigPin.value = ''
        uploadPreview.value = null
        clearCanvas()
        reload()
    } catch (e) {
        sigErrors.value = fieldErrors(e)
    } finally {
        saving.value = false
    }
}

async function removeSignature() {
    if (props.hasPin && !/^\d{6}$/.test(sigPin.value)) { sigErrors.value = { current_pin: 'Enter your current 6-digit PIN to remove it.' }; return }
    await confirmThen({ title: 'Remove signature image?', text: 'Documents you sign will have no image until you add a new one.', confirmText: 'Remove', destructive: true }, async () => {
        try {
            await withProof(() => axios.delete(route('profile.signature.remove'), { data: { current_pin: sigPin.value || null } }))
            sigPin.value = ''
            notifySuccess('Signature removed')
            reload()
        } catch (e) {
            sigErrors.value = fieldErrors(e)
        }
    })
}

// ── PIN ───────────────────────────────────────────────────────────────────────
const currentPin      = ref('')
const pin             = ref('')
const pinConfirmation = ref('')
const forgot          = ref(false)
const pinErrors       = ref({})
const savingPin       = ref(false)
const showPin         = ref(false)

async function savePin() {
    pinErrors.value = {}
    if (props.hasPin && !forgot.value && !/^\d{6}$/.test(currentPin.value)) { pinErrors.value = { current_pin: 'Enter your current 6-digit PIN.' }; return }
    if (!/^\d{6}$/.test(pin.value))         { pinErrors.value = { pin: 'PIN must be exactly 6 digits.' }; return }
    if (pin.value !== pinConfirmation.value) { pinErrors.value = { pin: 'PINs do not match.' }; return }

    savingPin.value = true
    try {
        await withProof(() => axios.post(route('profile.signature.pin'), {
            pin: pin.value,
            pin_confirmation: pinConfirmation.value,
            current_pin: forgot.value ? null : (currentPin.value || null),
            forgot: forgot.value,
        }))
        notifySuccess(props.hasPin ? 'PIN changed' : 'PIN set')
        currentPin.value = pin.value = pinConfirmation.value = ''
        forgot.value = false
        reload()
    } catch (e) {
        pinErrors.value = fieldErrors(e)
    } finally {
        savingPin.value = false
    }
}

// ── Passkey signing ───────────────────────────────────────────────────────────
const passkeyBusy  = ref(false)
const passkeyError = ref('')
const passkeyPin   = ref('')

async function enablePasskeySigning() {
    passkeyError.value = ''
    if (!/^\d{6}$/.test(passkeyPin.value)) { passkeyError.value = 'Enter your current 6-digit PIN first.'; return }
    passkeyBusy.value = true
    try {
        // Ask for the proof BEFORE the tap: a step-up done with a passkey would otherwise overwrite the pending challenge.
        await withProof(() => axios.post(route('profile.signature.passkey.enable'), { preflight: true }))
        const { data: options } = await axios.post(route('profile.signature.passkey.options'))
        const result = await getPasskey(options)
        if (result.status === 'cancelled') { passkeyError.value = 'No passkey was used. Nothing changed.'; return }
        if (result.status === 'error') { passkeyError.value = result.message; return }
        await withProof(() => axios.post(route('profile.signature.passkey.enable'), { credential: result.credential, current_pin: passkeyPin.value }))
        notifySuccess('Passkey signing turned on')
        passkeyPin.value = ''
        reload()
    } catch (e) {
        if (!e?.cancelled) { const f = fieldErrors(e); passkeyError.value = f.current_pin ?? f._ ?? 'Something went wrong. Please try again.' }
    } finally {
        passkeyBusy.value = false
    }
}

async function disablePasskeySigning() {
    await confirmThen({ title: 'Turn off passkey signing?', text: 'You will type your signature PIN to sign again.', confirmText: 'Turn off' }, async () => {
        try {
            await withProof(() => axios.post(route('profile.signature.passkey.disable')))
            notifySuccess('Passkey signing turned off')
            reload()
        } catch (e) {
            if (!e?.cancelled) passkeyError.value = fieldErrors(e)._ ?? 'Something went wrong. Please try again.'
        }
    })
}
</script>

<template>
    <Head title="Digital Signature" />
    <AdminLayout title="Digital Signature">
        <div class="max-w-2xl mx-auto space-y-6">

            <!-- Locked banner -->
            <div v-if="locked" class="rounded-xl border border-danger-100 bg-danger-50 px-4 py-3 flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-start gap-3">
                    <LockClosedIcon class="w-5 h-5 text-danger-600 shrink-0 mt-0.5" />
                    <div>
                        <p class="text-sm font-semibold text-danger-700">Your digital signing is locked</p>
                        <p class="text-xs text-danger-600">Nothing can be signed with your name{{ lockedAt ? ` (locked ${fmt(lockedAt)})` : '' }}. Verify it's you to unlock it.</p>
                    </div>
                </div>
                <AppButton variant="danger" size="sm" :loading="unlocking" @click="unlock">Verify and unlock</AppButton>
            </div>

            <!-- Status tiles -->
            <div class="grid grid-cols-2 gap-3">
                <div class="rounded-xl border px-4 py-3 flex items-center gap-3"
                     :class="hasSignature ? 'border-success-100 bg-success-50' : 'border-warning-100 bg-warning-50'">
                    <CheckCircleIcon v-if="hasSignature" class="w-5 h-5 text-success-600 shrink-0" />
                    <ExclamationTriangleIcon v-else class="w-5 h-5 text-warning-600 shrink-0" />
                    <span class="text-sm font-medium" :class="hasSignature ? 'text-success-700' : 'text-warning-700'">{{ hasSignature ? 'Signature image saved' : 'No signature image yet' }}</span>
                </div>
                <div class="rounded-xl border px-4 py-3 flex items-center gap-3"
                     :class="hasPin ? 'border-success-100 bg-success-50' : 'border-warning-100 bg-warning-50'">
                    <CheckCircleIcon v-if="hasPin" class="w-5 h-5 text-success-600 shrink-0" />
                    <ExclamationTriangleIcon v-else class="w-5 h-5 text-warning-600 shrink-0" />
                    <span class="text-sm font-medium" :class="hasPin ? 'text-success-700' : 'text-warning-700'">{{ hasPin ? 'Signature PIN set' : 'No PIN set yet' }}</span>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3 flex items-center gap-3">
                    <ClockIcon class="w-5 h-5 text-slate-400 shrink-0" />
                    <span class="text-sm text-slate-700">{{ changedAt ? `Last changed ${fmt(changedAt)}` : 'Never changed' }}</span>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3 flex items-center gap-3">
                    <ShieldCheckIcon class="w-5 h-5 text-indigo-600 shrink-0" />
                    <span class="text-sm text-slate-700">Changes verified by {{ proofKind === 'mfa' ? 'authenticator app' : 'emailed code' }}</span>
                </div>
            </div>

            <!-- Current Signature Preview -->
            <AppCard v-if="signatureUri">
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-3">Current Signature</p>
                <div class="theme-light bg-slate-50 rounded-lg border border-slate-200 p-4 flex items-center justify-center min-h-[80px]">
                    <img :src="signatureUri" alt="Your signature" class="max-h-20 max-w-xs object-contain" />
                </div>
                <div v-if="!hasPin" class="mt-3 rounded-lg bg-indigo-50 border border-indigo-200 px-4 py-3 text-sm text-indigo-800">
                    Your existing signature is loaded. <strong>Just set your 6-digit PIN below</strong> to activate digital signing.
                </div>
            </AppCard>

            <!-- Change PIN -->
            <AppCard>
                <div class="flex items-center gap-2 mb-4">
                    <KeyIcon class="w-4 h-4 text-slate-500" />
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">{{ hasPin ? 'Change Signature PIN' : 'Set Signature PIN' }}</p>
                </div>
                <p class="text-sm text-slate-600 mb-4">
                    Your 6-digit PIN is asked every time you sign. It is separate from your login password.
                    <template v-if="hasPin"> We will verify it's you before changing it.</template>
                </p>
                <div class="space-y-4">
                    <AppInput v-if="hasPin && !forgot" v-model="currentPin" :type="showPin ? 'text' : 'password'" maxlength="6" inputmode="numeric"
                              label="Current PIN" placeholder="6 digits" :error="pinErrors.current_pin" class="tracking-widest" />
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <AppInput v-model="pin" :type="showPin ? 'text' : 'password'" maxlength="6" inputmode="numeric"
                                  label="New PIN" placeholder="6 digits" :error="pinErrors.pin" class="tracking-widest" />
                        <AppInput v-model="pinConfirmation" :type="showPin ? 'text' : 'password'" maxlength="6" inputmode="numeric"
                                  label="Confirm PIN" placeholder="6 digits" class="tracking-widest" />
                    </div>
                </div>
                <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                    <label class="flex items-center gap-2 cursor-pointer select-none">
                        <input type="checkbox" v-model="showPin" class="rounded" />
                        <span class="text-xs text-slate-500">Show PIN</span>
                    </label>
                    <button v-if="hasPin" type="button" class="text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="forgot = !forgot; pinErrors = {}">
                        {{ forgot ? 'I remember my PIN' : 'I forgot my PIN' }}
                    </button>
                </div>
                <p v-if="forgot" class="mt-2 text-xs text-slate-500">We'll verify it's you by {{ proofKind === 'mfa' ? 'your authenticator app' : 'an emailed code' }} instead of the current PIN.</p>
                <p v-if="pinErrors._" class="mt-2 text-sm text-danger-600">{{ pinErrors._ }}</p>
                <div class="mt-4 flex justify-end">
                    <AppButton @click="savePin" :loading="savingPin" :disabled="savingPin || locked">{{ savingPin ? 'Saving…' : (hasPin ? 'Change PIN' : 'Set PIN') }}</AppButton>
                </div>
            </AppCard>

            <!-- Passkey signing -->
            <AppCard v-if="passkey.available && hasPin">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex items-start gap-3 min-w-0">
                        <FingerPrintIcon class="w-5 h-5 text-slate-500 shrink-0 mt-0.5" />
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Sign with a passkey</p>
                            <p class="text-sm text-slate-600 mt-1">
                                Tap your passkey (fingerprint, face or device lock) to sign instead of typing your PIN. Your PIN stays as your fallback.
                            </p>
                        </div>
                    </div>
                    <template v-if="passkey.hasPasskey">
                        <AppButton v-if="!passkey.enabled" @click="enablePasskeySigning" :loading="passkeyBusy"
                                   :disabled="passkeyBusy || locked || !passkeysSupported()">{{ passkeyBusy ? 'Waiting for passkey…' : 'Turn on' }}</AppButton>
                        <AppButton v-else variant="secondary" @click="disablePasskeySigning" :disabled="locked">Turn off</AppButton>
                    </template>
                </div>
                <div v-if="passkey.hasPasskey && !passkey.enabled" class="mt-4 max-w-[12rem]">
                    <AppInput v-model="passkeyPin" type="password" maxlength="6" inputmode="numeric" label="Current PIN" placeholder="6 digits"
                              class="tracking-widest" @keyup.enter="enablePasskeySigning" />
                </div>
                <p v-if="passkey.enabled" class="mt-3 text-xs font-medium text-success-700">On: signing asks for your passkey.</p>
                <p v-if="!passkey.hasPasskey" class="mt-3 text-sm text-slate-600">
                    You have no passkey yet. Add one in the Security section of <a :href="route('profile.edit')" class="font-medium text-indigo-600 hover:text-indigo-700">your Profile</a>, then come back.
                </p>
                <p v-else-if="!passkeysSupported()" class="mt-3 text-xs text-slate-500">This browser can't use passkeys.</p>
                <p v-if="passkeyError" class="mt-3 text-sm text-danger-600">{{ passkeyError }}</p>
            </AppCard>

            <!-- Replace signature -->
            <AppCard>
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-4">{{ hasSignature ? 'Replace Signature' : 'Set Up Signature' }}</p>
                <AppTabs :tabs="tabs" :model-value="activeTab" @update:modelValue="selectTab" />

                <div class="pt-4">
                    <div v-if="activeTab === 'draw'">
                        <p class="text-xs text-slate-500 mb-2">Draw your signature in the box below using your mouse or finger.</p>
                        <div class="theme-light border-2 border-dashed border-slate-300 rounded-lg bg-slate-50 relative">
                            <canvas ref="canvasRef" width="560" height="160" class="w-full touch-none cursor-crosshair rounded-lg"
                                    @mousedown="startDraw" @mousemove="draw" @mouseup="stopDraw" @mouseleave="stopDraw"
                                    @touchstart="startDraw" @touchmove="draw" @touchend="stopDraw" />
                            <button v-if="hasDraw" @click="clearCanvas" class="absolute top-2 right-2 text-slate-400 hover:text-danger-500 transition-colors" title="Clear">
                                <TrashIcon class="w-4 h-4" />
                            </button>
                        </div>
                        <p v-if="!hasDraw" class="text-xs text-slate-400 mt-1 text-center">Sign above</p>
                    </div>

                    <div v-if="activeTab === 'upload'">
                        <p class="text-xs text-slate-500 mb-2">Upload a PNG image of your signature, under 500 KB (transparent background recommended).</p>
                        <input ref="fileInputRef" type="file" accept="image/png"
                               class="block w-full text-sm text-slate-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-sm file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100"
                               @change="onFileChange" />
                        <div v-if="uploadPreview" class="mt-3 border border-slate-200 rounded-lg bg-slate-50 p-4 flex items-center justify-center min-h-[80px]">
                            <img :src="uploadPreview" alt="Preview" class="max-h-20 max-w-xs object-contain" />
                        </div>
                    </div>
                </div>

                <div v-if="hasPin" class="mt-4 max-w-[12rem]">
                    <AppInput v-model="sigPin" type="password" maxlength="6" inputmode="numeric" label="Current PIN" placeholder="6 digits"
                              :error="sigErrors.current_pin" class="tracking-widest" />
                </div>
                <p v-if="sigErrors._ || sigErrors.signature_base64" class="mt-3 text-sm text-danger-600">{{ sigErrors._ || sigErrors.signature_base64 }}</p>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
                    <button v-if="hasSignature" type="button" class="text-sm font-medium text-danger-600 hover:text-danger-700" @click="removeSignature">Remove image</button>
                    <span v-else />
                    <AppButton @click="saveSignature" :loading="saving" :disabled="saving || locked">{{ saving ? 'Saving…' : (hasSignature ? 'Replace Signature' : 'Save Signature') }}</AppButton>
                </div>
            </AppCard>

            <SignatureActivity :activity="activity" />
        </div>

        <SignatureProofModal :show="proofOpen" @close="proofClosed" @verified="proofVerified" />
    </AdminLayout>
</template>
