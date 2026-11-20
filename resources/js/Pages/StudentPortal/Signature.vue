<script setup>
import { ref, onMounted } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import StudentPageHeader from '@/Components/StudentPortal/StudentPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTabs from '@/Components/AppTabs.vue'
import SignatureProofModal from '@/Pages/Profile/Partials/SignatureProofModal.vue'
import SignatureActivity from '@/Pages/Profile/Partials/SignatureActivity.vue'
import { confirmThen, notifySuccess, notifyError, errorMessage } from '@/Composables/useConfirm'
import {
    PencilSquareIcon, ArrowUpTrayIcon, KeyIcon, CheckCircleIcon, ExclamationTriangleIcon,
    LockClosedIcon, ShieldCheckIcon, TrashIcon, EnvelopeIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
    hasSignature:   Boolean,
    hasPin:         Boolean,
    signatureUri:   { type: String, default: null },
    locked:         Boolean,
    lockedAt:       { type: String, default: null },
    changedAt:      { type: String, default: null },
    activity:       { type: Array, default: () => [] },
    hasSchoolEmail: { type: Boolean, default: true },
})

const fmt = (iso) => new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
const reload = () => router.reload({ only: ['hasSignature', 'hasPin', 'signatureUri', 'locked', 'lockedAt', 'changedAt', 'activity'] })

// ── Proof of identity (emailed code to the school address) ───────────────────
// A 409 opens the code modal, then the request is repeated once.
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

function fieldErrors(e) {
    if (e?.cancelled) return {}
    if (e.response?.status === 423) { reload(); return { _: 'Your signing is locked. Unlock it first.' } }
    if (e.response?.status === 429) return { _: 'Too many tries. Please wait a minute and try again.' }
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
        await withProof(() => axios.post(route('student-portal.signature.unlock')))
        notifySuccess('Signing unlocked')
        reload()
    } catch (e) {
        if (!e?.cancelled) notifyError(errorMessage(e))
    } finally {
        unlocking.value = false
    }
}

// ── Signature: draw or upload ────────────────────────────────────────────────
const activeTab = ref('draw')
const tabs = [
    { key: 'draw',   label: 'Draw',       icon: PencilSquareIcon },
    { key: 'upload', label: 'Upload PNG', icon: ArrowUpTrayIcon },
]
function selectTab(key) {
    activeTab.value = key
    sigErrors.value = {}
    if (key === 'draw') clearCanvas()
}

const canvasRef = ref(null)
const isDrawing = ref(false)
const hasDraw   = ref(false)
let ctx = null

function initCanvas() {
    if (!canvasRef.value) return
    ctx = canvasRef.value.getContext('2d')
    ctx.strokeStyle = '#1e293b'
    ctx.lineWidth   = 2.5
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
    ctx.beginPath()
    ctx.moveTo(x, y)
}
function draw(e) {
    if (!isDrawing.value) return
    e.preventDefault()
    const { x, y } = getPos(e)
    ctx.lineTo(x, y)
    ctx.stroke()
    hasDraw.value = true
}
function stopDraw() { isDrawing.value = false }
onMounted(initCanvas)

const uploadPreview = ref(null)
const fileInputRef  = ref(null)
const MAX_BYTES = 1024 * 1024

function onFileChange(e) {
    const file = e.target.files[0]
    if (!file) return
    sigErrors.value = {}
    if (file.type !== 'image/png' || file.size > MAX_BYTES) {
        uploadPreview.value = null
        e.target.value = ''
        sigErrors.value = { _: 'Use a PNG image under 1 MB.' }
        return
    }
    const reader = new FileReader()
    reader.onload = (ev) => { uploadPreview.value = ev.target.result }
    reader.readAsDataURL(file)
}

const saving    = ref(false)
const sigErrors = ref({})
const sigPin    = ref('')

async function saveSignature() {
    sigErrors.value = {}
    let base64
    if (activeTab.value === 'draw') {
        if (!hasDraw.value) { sigErrors.value = { _: 'Please draw your signature first.' }; return }
        base64 = canvasRef.value.toDataURL('image/png')
    } else {
        if (!uploadPreview.value) { sigErrors.value = { _: 'Please choose a PNG image.' }; return }
        base64 = uploadPreview.value
    }
    if (props.hasPin && !/^\d{6}$/.test(sigPin.value)) { sigErrors.value = { current_pin: 'Enter your current 6-digit PIN.' }; return }

    saving.value = true
    try {
        await withProof(() => axios.post(route('student-portal.signature.save'), {
            signature_base64: base64,
            source: activeTab.value === 'draw' ? 'drawn' : 'uploaded',
            current_pin: sigPin.value || null,
        }))
        notifySuccess(props.hasSignature ? 'Signature replaced' : 'Signature saved')
        sigPin.value = ''
        uploadPreview.value = null
        if (fileInputRef.value) fileInputRef.value.value = ''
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
    await confirmThen({ title: 'Remove signature image?', text: 'Forms you sign will have no image until you add a new one.', confirmText: 'Remove', destructive: true }, async () => {
        try {
            await withProof(() => axios.delete(route('student-portal.signature.remove'), { data: { current_pin: sigPin.value || null } }))
            sigPin.value = ''
            notifySuccess('Signature removed')
            reload()
        } catch (e) {
            sigErrors.value = fieldErrors(e)
        }
    })
}

// ── PIN ──────────────────────────────────────────────────────────────────────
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
    if (!/^\d{6}$/.test(pin.value))          { pinErrors.value = { pin: 'PIN must be exactly 6 digits.' }; return }
    if (pin.value !== pinConfirmation.value) { pinErrors.value = { pin: 'PINs do not match.' }; return }

    savingPin.value = true
    try {
        await withProof(() => axios.post(route('student-portal.signature.pin'), {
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
</script>

<template>
    <Head title="Digital Signature" />
    <StudentPortalLayout title="Digital Signature">
        <div class="mx-auto max-w-2xl space-y-6">
            <StudentPageHeader
                eyebrow="Digital Signature"
                title="My signature"
                subtitle="Set it up once, then sign school forms with your signature and PIN."
                back-href="/student-portal/dashboard" />

            <!-- No school email: nothing can be verified -->
            <div v-if="!hasSchoolEmail" class="flex items-start gap-3 rounded-xl border border-warning-100 bg-warning-50 px-4 py-3">
                <EnvelopeIcon class="mt-0.5 h-5 w-5 shrink-0 text-warning-600" />
                <div>
                    <p class="text-sm font-semibold text-warning-700">No school email on record</p>
                    <p class="text-xs text-warning-700">We email a code to your school address to confirm it's you. Please see the Registrar to add it, then come back.</p>
                </div>
            </div>

            <!-- Locked banner -->
            <div v-if="locked" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-danger-100 bg-danger-50 px-4 py-3">
                <div class="flex items-start gap-3">
                    <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0 text-danger-600" />
                    <div>
                        <p class="text-sm font-semibold text-danger-700">Your digital signing is locked</p>
                        <p class="text-xs text-danger-600">Nothing can be signed with your name{{ lockedAt ? ` (locked ${fmt(lockedAt)})` : '' }}. Verify it's you to unlock it.</p>
                    </div>
                </div>
                <AppButton variant="danger" size="sm" :loading="unlocking" :disabled="!hasSchoolEmail" @click="unlock">Verify and unlock</AppButton>
            </div>

            <!-- Status -->
            <div class="grid grid-cols-2 gap-3">
                <div class="flex items-center gap-2.5 rounded-xl border px-3.5 py-3" :class="hasSignature ? 'border-success-100 bg-success-50' : 'border-warning-100 bg-warning-50'">
                    <CheckCircleIcon v-if="hasSignature" class="h-5 w-5 shrink-0 text-success-600" />
                    <ExclamationTriangleIcon v-else class="h-5 w-5 shrink-0 text-warning-600" />
                    <span class="text-sm font-medium" :class="hasSignature ? 'text-success-700' : 'text-warning-700'">{{ hasSignature ? 'Signature saved' : 'No signature' }}</span>
                </div>
                <div class="flex items-center gap-2.5 rounded-xl border px-3.5 py-3" :class="hasPin ? 'border-success-100 bg-success-50' : 'border-warning-100 bg-warning-50'">
                    <CheckCircleIcon v-if="hasPin" class="h-5 w-5 shrink-0 text-success-600" />
                    <ExclamationTriangleIcon v-else class="h-5 w-5 shrink-0 text-warning-600" />
                    <span class="text-sm font-medium" :class="hasPin ? 'text-success-700' : 'text-warning-700'">{{ hasPin ? 'PIN set' : 'No PIN yet' }}</span>
                </div>
            </div>
            <p class="-mt-2 flex items-center gap-2 text-xs text-slate-500">
                <ShieldCheckIcon class="h-4 w-4 shrink-0 text-indigo-600" />
                <span>Changes are confirmed by an emailed code · {{ changedAt ? `last changed ${fmt(changedAt)}` : 'never changed' }}</span>
            </p>

            <!-- Current signature -->
            <AppCard v-if="signatureUri">
                <p class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-slate-500">Your signature</p>
                <div class="flex min-h-[80px] items-center justify-center rounded-lg border border-slate-200 bg-slate-50 p-4">
                    <img :src="signatureUri" alt="Your signature" class="max-h-20 max-w-xs object-contain" />
                </div>
            </AppCard>

            <!-- Step 1: signature -->
            <AppCard>
                <p class="mb-4 text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ hasSignature ? 'Replace signature' : 'Step 1 · Set up your signature' }}</p>
                <AppTabs :tabs="tabs" :model-value="activeTab" @update:modelValue="selectTab" />

                <div class="pt-4">
                    <div v-if="activeTab === 'draw'">
                        <p class="mb-2 text-xs text-slate-500">Draw your signature in the box using your finger or mouse.</p>
                        <div class="relative rounded-lg border-2 border-dashed border-slate-300 bg-slate-50">
                            <canvas ref="canvasRef" width="560" height="200" class="w-full cursor-crosshair touch-none rounded-lg"
                                    @mousedown="startDraw" @mousemove="draw" @mouseup="stopDraw" @mouseleave="stopDraw"
                                    @touchstart="startDraw" @touchmove="draw" @touchend="stopDraw" />
                            <button v-if="hasDraw" type="button" class="absolute right-2 top-2 text-slate-400 transition-colors hover:text-danger-500" title="Clear" @click="clearCanvas">
                                <TrashIcon class="h-4 w-4" />
                            </button>
                        </div>
                        <p v-if="!hasDraw" class="mt-1 text-center text-xs text-slate-400">Sign above</p>
                    </div>

                    <div v-else>
                        <p class="mb-2 text-xs text-slate-500">Upload a PNG image of your signature, under 1 MB. A transparent background looks best; a clear scan or screenshot of your signature on white paper also works.</p>
                        <input ref="fileInputRef" type="file" accept="image/png"
                               class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-1.5 file:text-sm file:text-indigo-700 hover:file:bg-indigo-100"
                               @change="onFileChange" />
                        <div v-if="uploadPreview" class="mt-3 flex min-h-[80px] items-center justify-center rounded-lg border border-slate-200 bg-slate-50 p-4">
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
                    <AppButton :loading="saving" :disabled="saving || locked || !hasSchoolEmail" @click="saveSignature">{{ saving ? 'Saving…' : (hasSignature ? 'Replace signature' : 'Save signature') }}</AppButton>
                </div>
            </AppCard>

            <!-- Step 2: PIN -->
            <AppCard>
                <div class="mb-4 flex items-center gap-2">
                    <KeyIcon class="h-4 w-4 text-slate-500" />
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ hasPin ? 'Change signing PIN' : 'Step 2 · Set your signing PIN' }}</p>
                </div>
                <p class="mb-4 text-sm text-slate-600">
                    Your 6-digit PIN is asked every time you sign a form. Keep it to yourself: no teacher or adviser will ever ask for it.
                    <template v-if="hasPin"> We confirm it's you before changing it.</template>
                </p>
                <div class="space-y-4">
                    <AppInput v-if="hasPin && !forgot" v-model="currentPin" :type="showPin ? 'text' : 'password'" maxlength="6" inputmode="numeric"
                              label="Current PIN" placeholder="6 digits" :error="pinErrors.current_pin" class="tracking-widest" />
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <AppInput v-model="pin" :type="showPin ? 'text' : 'password'" maxlength="6" inputmode="numeric"
                                  label="New PIN" placeholder="6 digits" :error="pinErrors.pin" class="tracking-widest" />
                        <AppInput v-model="pinConfirmation" :type="showPin ? 'text' : 'password'" maxlength="6" inputmode="numeric"
                                  label="Confirm PIN" placeholder="6 digits" class="tracking-widest" />
                    </div>
                </div>
                <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                    <label class="flex cursor-pointer select-none items-center gap-2">
                        <input v-model="showPin" type="checkbox" class="rounded" />
                        <span class="text-xs text-slate-500">Show PIN</span>
                    </label>
                    <button v-if="hasPin" type="button" class="text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="forgot = !forgot; pinErrors = {}">
                        {{ forgot ? 'I remember my PIN' : 'I forgot my PIN' }}
                    </button>
                </div>
                <p v-if="forgot" class="mt-2 text-xs text-slate-500">We'll confirm it's you with an emailed code instead of the current PIN.</p>
                <p v-if="pinErrors._" class="mt-2 text-sm text-danger-600">{{ pinErrors._ }}</p>
                <div class="mt-4 flex justify-end">
                    <AppButton :loading="savingPin" :disabled="savingPin || locked || !hasSchoolEmail" @click="savePin">{{ savingPin ? 'Saving…' : (hasPin ? 'Change PIN' : 'Set PIN') }}</AppButton>
                </div>
            </AppCard>

            <SignatureActivity :activity="activity" />
        </div>

        <SignatureProofModal :show="proofOpen" send-route="student-portal.signature.code" verify-route="student-portal.signature.code.verify"
                             @close="proofClosed" @verified="proofVerified" />
    </StudentPortalLayout>
</template>
