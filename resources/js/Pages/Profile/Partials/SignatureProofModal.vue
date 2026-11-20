<script setup>
import { ref, watch, computed, onBeforeUnmount, nextTick } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { EnvelopeIcon } from '@heroicons/vue/24/outline'

// Emailed-code proof for people without two-step sign-in. Opens, emails a 6-digit code, and emits
// `verified` once the server accepts it. People with an authenticator use the global step-up modal instead.
// `sendRoute` / `verifyRoute` default to the employee routes; the Student Portal passes its own.
const props = defineProps({
    show: Boolean,
    sendRoute: { type: String, default: 'profile.signature.code' },
    verifyRoute: { type: String, default: 'profile.signature.code.verify' },
})
const emit = defineEmits(['close', 'verified'])

const code = ref('')
const error = ref('')
const verifying = ref(false)
const sending = ref(false)
const cooldown = ref(0)
const inputRef = ref(null)
let timer = null

const boxes = computed(() => Array.from({ length: 6 }, (_, i) => code.value[i] ?? ''))

function startCooldown() {
    cooldown.value = 60
    clearInterval(timer)
    timer = setInterval(() => {
        cooldown.value -= 1
        if (cooldown.value <= 0) clearInterval(timer)
    }, 1000)
}

async function send() {
    sending.value = true
    error.value = ''
    try {
        await axios.post(route(props.sendRoute))
        startCooldown()
    } catch (e) {
        error.value = e.response?.status === 429
            ? 'Please wait a moment before asking for another code.'
            : (e.response?.data?.message ?? 'Could not send the code. Try again.')
    } finally {
        sending.value = false
    }
}

async function verify() {
    if (code.value.length !== 6 || verifying.value) return
    verifying.value = true
    error.value = ''
    try {
        await axios.post(route(props.verifyRoute), { code: code.value })
        emit('verified')
    } catch (e) {
        error.value = e.response?.data?.errors?.code?.[0] ?? e.response?.data?.message ?? 'That code did not work.'
        code.value = ''
    } finally {
        verifying.value = false
    }
}

function onInput(e) {
    code.value = e.target.value.replace(/\D/g, '').slice(0, 6)
    if (code.value.length === 6) verify()
}

watch(() => props.show, async (open) => {
    if (!open) return
    code.value = ''
    error.value = ''
    send()
    await nextTick()
    inputRef.value?.focus()
})

onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
    <AppModal :show="show" title="Verify it's you" size="sm" @close="emit('close')">
        <div class="flex items-start gap-3">
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
                <EnvelopeIcon class="h-5 w-5" />
            </div>
            <p class="text-sm text-slate-600">
                We emailed a 6-digit code to the address on your account. It works for 10 minutes and only once.
            </p>
        </div>

        <div class="relative my-5" @click="inputRef?.focus()">
            <input ref="inputRef" :value="code" @input="onInput" @keydown.enter.prevent="verify"
                   inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="6-digit code"
                   class="absolute inset-0 h-full w-full cursor-text opacity-0" />
            <div class="flex gap-2">
                <div v-for="(d, i) in boxes" :key="i"
                     class="flex h-12 flex-1 items-center justify-center rounded-lg border bg-white text-xl font-semibold text-slate-900 transition"
                     :class="error ? 'border-danger-500' : (i === code.length ? 'border-indigo-500 ring-2 ring-indigo-100' : 'border-slate-300')">
                    {{ d }}
                </div>
            </div>
        </div>

        <p v-if="error" class="-mt-2 mb-3 text-sm text-danger-600" role="alert">{{ error }}</p>

        <div class="flex items-center justify-between gap-3">
            <button type="button" class="text-sm font-medium text-indigo-600 hover:text-indigo-700 disabled:text-slate-400"
                    :disabled="cooldown > 0 || sending" @click="send">
                {{ cooldown > 0 ? `Resend in ${cooldown}s` : 'Resend code' }}
            </button>
            <div class="flex gap-2">
                <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
                <AppButton :loading="verifying" :disabled="code.length !== 6 || verifying" @click="verify">Verify</AppButton>
            </div>
        </div>
    </AppModal>
</template>
