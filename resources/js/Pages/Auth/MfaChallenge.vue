<script setup>
import { ref, computed, onBeforeUnmount } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import { ArrowRightOnRectangleIcon, KeyIcon, DevicePhoneMobileIcon, FingerPrintIcon } from '@heroicons/vue/24/outline'
import MfaAuthShell from '@/Components/Mfa/MfaAuthShell.vue'
import CodeInput from '@/Components/Mfa/CodeInput.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import { getPasskey, passkeysSupported } from '@/Composables/usePasskeys'

const props = defineProps({
  email: { type: String, default: '' },
  trustDays: { type: Number, default: 30 },
  stepUp: { type: Boolean, default: false },
  passkeys: { type: Object, default: () => ({ enabled: false, has: false }) },
})

const code = ref('')
const recovery = ref('')
const useRecovery = ref(false)
const trust = ref(false)
const busy = ref(false)
const error = ref('')
const lockedUntil = ref(0)
const now = ref(Date.now())
let timer = null

const passkeyAvailable = computed(() => !!(props.passkeys?.enabled && props.passkeys?.has) && passkeysSupported())
const passkeyBusy = ref(false)
const passkeyNote = ref('')

const secondsLeft = computed(() => Math.max(0, Math.ceil((lockedUntil.value - now.value) / 1000)))
const locked = computed(() => secondsLeft.value > 0)
const countdown = computed(() => `${Math.floor(secondsLeft.value / 60)}:${String(secondsLeft.value % 60).padStart(2, '0')}`)
const canSubmit = computed(() => !busy.value && !locked.value && (useRecovery.value ? recovery.value.trim().length >= 8 : code.value.length === 6))

function startLock(seconds) {
  lockedUntil.value = Date.now() + seconds * 1000
  now.value = Date.now()
  clearInterval(timer)
  timer = setInterval(() => {
    now.value = Date.now()
    if (!locked.value) { clearInterval(timer); error.value = '' }
  }, 500)
}
onBeforeUnmount(() => clearInterval(timer))

async function submit() {
  if (!canSubmit.value) return
  busy.value = true
  error.value = ''
  try {
    const url = props.stepUp ? route('mfa.step-up.verify') : useRecovery.value ? route('mfa.challenge.recovery') : route('mfa.challenge.verify')
    const body = useRecovery.value ? { recovery_code: recovery.value } : { code: code.value }
    const { data } = await axios.post(url, { ...body, remember_device: trust.value })
    go(data)
  } catch (e) {
    fail(e)
    code.value = ''
    if (useRecovery.value) recovery.value = ''
  } finally {
    busy.value = false
  }
}

function go(data) {
  if (data.redirect) window.location.href = data.redirect
  else if (props.stepUp) window.history.back()
  else window.location.href = '/'
}

function fail(e) {
  const status = e.response?.status
  const data = e.response?.data || {}
  if (status === 401 || status === 419) { window.location.href = '/login'; return }
  error.value = data.message || 'Something went wrong. Please try again.'
  if (status === 429) startLock(data.retry_after || 60)
  if (status === 403) setTimeout(() => { window.location.href = '/login' }, 2500)
}

async function usePasskey() {
  if (passkeyBusy.value || busy.value || locked.value) return
  passkeyBusy.value = true
  passkeyNote.value = ''
  error.value = ''
  try {
    const optionsRoute = props.stepUp ? 'mfa.step-up.passkey.options' : 'mfa.challenge.passkey.options'
    const verifyRoute = props.stepUp ? 'mfa.step-up.passkey.verify' : 'mfa.challenge.passkey.verify'
    const { data: options } = await axios.post(route(optionsRoute))
    const result = await getPasskey(options)
    if (result.status === 'cancelled') { passkeyNote.value = 'No passkey was used. You can try again, or enter a code.'; return }
    if (result.status === 'error') { passkeyNote.value = result.message; return }
    const { data } = await axios.post(route(verifyRoute), { credential: result.credential, remember_device: trust.value })
    go(data)
  } catch (e) {
    fail(e)
  } finally {
    passkeyBusy.value = false
  }
}

function cancelStepUp() {
  window.history.back()
}

function signOut() {
  router.post(route('logout'))
}
</script>

<template>
  <Head title="Two-step sign-in" />
  <MfaAuthShell>
    <h2 class="text-2xl font-semibold text-slate-900">{{ stepUp ? "Confirm it's you" : 'Enter your code' }}</h2>
    <p v-if="stepUp" class="mt-2 text-sm leading-relaxed text-slate-500">This action needs a fresh code. Open your authenticator app and type the 6-digit code shown for Atlas.</p>
    <p v-else class="mt-2 text-sm leading-relaxed text-slate-500">
      <template v-if="!useRecovery">Open your authenticator app and type the 6-digit code shown for Atlas.</template>
      <template v-else>Type one of the recovery codes you saved when you set up two-step sign-in. Each works once.</template>
    </p>

    <form class="mt-7" @submit.prevent="submit">
      <div v-if="passkeyAvailable && !useRecovery" class="mb-6">
        <button
          type="button" :disabled="passkeyBusy || busy || locked"
          class="inline-flex h-12 w-full items-center justify-center gap-2 rounded-lg border border-[#0068d6] bg-[#0068d6]/5 text-sm font-semibold text-[#0068d6] transition-colors hover:bg-[#0068d6]/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0068d6] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
          @click="usePasskey"
        >
          <FingerPrintIcon class="h-5 w-5" />{{ passkeyBusy ? 'Waiting for your device…' : 'Use a passkey' }}
        </button>
        <p v-if="passkeyNote" class="mt-2 text-center text-xs text-slate-500" role="status">{{ passkeyNote }}</p>
        <div class="mt-5 flex items-center gap-3 text-xs text-slate-400" aria-hidden="true">
          <span class="h-px flex-1 bg-slate-200" />or enter a code<span class="h-px flex-1 bg-slate-200" />
        </div>
      </div>

      <CodeInput v-if="!useRecovery" v-model="code" :error="locked ? '' : error" :disabled="busy || locked" @complete="submit" />
      <div v-else>
        <input
          v-model="recovery" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXXX-XXXXX"
          :disabled="busy || locked" aria-label="Recovery code"
          class="h-14 w-full rounded-xl border border-slate-200 bg-white px-4 text-center font-mono text-lg tracking-widest text-slate-900 shadow-sm focus:border-[#0068d6] focus:outline-none focus:ring-2 focus:ring-[#0068d6]/30 disabled:bg-slate-50"
        />
        <p v-if="error && !locked" class="mt-3 text-sm text-red-600" role="alert">{{ error }}</p>
      </div>

      <p v-if="locked" class="mt-4 rounded-lg bg-amber-50 px-3.5 py-2.5 text-sm text-amber-800" role="alert">
        Too many attempts. You can try again in <span class="font-semibold tabular-nums">{{ countdown }}</span>.
      </p>

      <div v-if="!stepUp" class="mt-6 flex items-start justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3.5">
        <div>
          <p class="text-sm font-medium text-slate-800">Trust this device for {{ trustDays }} days</p>
          <p class="mt-0.5 text-xs leading-snug text-slate-500">Skip this step on this browser. Don't use it on shared or lab computers.</p>
        </div>
        <AppSwitch v-model="trust" label="Trust this device" class="mt-0.5" />
      </div>

      <button
        type="submit" :disabled="!canSubmit"
        class="mt-6 inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-[#0068d6] text-sm font-semibold text-white shadow-sm transition-colors hover:bg-[#005bbd] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0068d6] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
      >
        <svg v-if="busy" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
          <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a8 8 0 00-8 8h4z" />
        </svg>
        {{ busy ? 'Checking…' : stepUp ? 'Continue' : 'Verify' }}
      </button>
    </form>

    <div v-if="!stepUp" class="mt-5 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <button type="button" class="inline-flex items-center gap-1.5 text-sm font-medium text-[#0068d6] hover:underline" @click="useRecovery = !useRecovery; error = ''; code = ''; recovery = ''">
        <component :is="useRecovery ? DevicePhoneMobileIcon : KeyIcon" class="h-4 w-4" />
        {{ useRecovery ? 'Use my authenticator app' : 'Use a recovery code instead' }}
      </button>
      <a :href="route('mfa.guide')" target="_blank" rel="noopener" class="text-sm font-medium text-slate-500 hover:text-slate-800">Need help?</a>
    </div>

    <button v-if="stepUp" type="button" class="mt-5 text-sm font-medium text-slate-500 hover:text-slate-800" @click="cancelStepUp">Cancel</button>

    <div v-if="!stepUp" class="mt-8 flex items-center justify-between border-t border-slate-100 pt-4 text-xs text-slate-500">
      <span class="truncate">Signed in as <span class="font-medium text-slate-700">{{ email }}</span></span>
      <button type="button" class="ml-3 inline-flex shrink-0 items-center gap-1 font-medium text-slate-600 hover:text-slate-900" @click="signOut">
        <ArrowRightOnRectangleIcon class="h-3.5 w-3.5" />Sign out
      </button>
    </div>
  </MfaAuthShell>
</template>
