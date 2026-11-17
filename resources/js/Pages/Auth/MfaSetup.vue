<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import { ArrowLeftIcon, ClipboardDocumentIcon, CheckIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import MfaAuthShell from '@/Components/Mfa/MfaAuthShell.vue'
import CodeInput from '@/Components/Mfa/CodeInput.vue'
import RecoveryCodesPanel from '@/Components/Mfa/RecoveryCodesPanel.vue'
import PasskeyList from '@/Components/Mfa/PasskeyList.vue'
import StepUpModal from '@/Components/Mfa/StepUpModal.vue'
import { passkeysSupported } from '@/Composables/usePasskeys'

const props = defineProps({
  forced: { type: Boolean, default: false },
  enforceAt: { type: String, default: null },
  passkeysEnabled: { type: Boolean, default: false },
  mode: { type: String, default: 'totp' }, // totp | passkey (role requires a passkey; TOTP already set up)
})

const passkeyAdded = ref(false)
const canPasskey = passkeysSupported()

function signOut() {
  router.post(route('logout'))
}

const steps = ['Get the app', 'Scan', 'Confirm', 'Back-up codes']
const step = ref(0)
const setup = ref(null)
const code = ref('')
const recoveryCodes = ref([])
const saved = ref(false)
const busy = ref(false)
const error = ref('')
const keyCopied = ref(false)

const enforceDate = computed(() => props.enforceAt
  ? new Date(props.enforceAt).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  : null)
const groupedKey = computed(() => (setup.value?.secret || '').match(/.{1,4}/g)?.join(' ') ?? '')

async function begin() {
  busy.value = true
  error.value = ''
  try {
    const { data } = await axios.post(route('mfa.setup.begin'))
    setup.value = data
    step.value = 1
  } catch (e) {
    if (e.response?.status === 409) { window.location.href = '/'; return }
    error.value = e.response?.data?.message || 'Could not start setup. Please try again.'
  } finally {
    busy.value = false
  }
}

async function confirm() {
  if (code.value.length !== 6 || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const { data } = await axios.post(route('mfa.setup.confirm'), { code: code.value })
    recoveryCodes.value = data.recovery_codes
    step.value = 3
  } catch (e) {
    const status = e.response?.status
    if (status === 409) { window.location.href = '/'; return }
    error.value = e.response?.data?.message || 'That code did not work. Please try again.'
    if (status === 422 && /Start the setup again/.test(error.value)) { step.value = 0; setup.value = null }
    code.value = ''
  } finally {
    busy.value = false
  }
}

async function copyKey() {
  try {
    await navigator.clipboard.writeText(setup.value.secret)
    keyCopied.value = true
    setTimeout(() => { keyCopied.value = false }, 2000)
  } catch { /* the key stays visible */ }
}

function finish() {
  window.location.href = '/'
}

const primary = 'inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-[#0068d6] text-sm font-semibold text-white shadow-sm transition-colors hover:bg-[#005bbd] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0068d6] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50'
</script>

<template>
  <Head title="Set up two-step sign-in" />
  <MfaAuthShell>
    <!-- Role requires a passkey (TOTP is already set up) -->
    <section v-if="mode === 'passkey'">
      <h2 class="text-2xl font-semibold text-slate-900">Add a passkey</h2>
      <p class="mt-2 text-sm leading-relaxed text-slate-500">Your role needs a passkey: a faster, safer way to sign in with your fingerprint, face or screen lock. Your authenticator app still works as a backup.</p>
      <div class="mt-6"><PasskeyList v-if="canPasskey" mode="offer" :optional="false" @added="passkeyAdded = true" /></div>
      <div v-if="!canPasskey" class="mt-6 rounded-xl bg-amber-50 px-4 py-3.5 text-sm leading-relaxed text-amber-800">
        This browser can't create a passkey. Open Atlas in an up-to-date browser, or on your phone, and try again. If you can't, ask the MIS administrator.
      </div>
      <button type="button" :class="[primary, 'mt-7']" :disabled="!passkeyAdded" @click="finish">Continue to Atlas</button>
      <button type="button" class="mt-4 text-sm font-medium text-slate-500 hover:text-slate-800" @click="signOut">Sign out</button>
    </section>

    <template v-else>
    <!-- Progress -->
    <ol class="mb-8 flex items-center gap-2" aria-label="Setup progress">
      <li v-for="(label, i) in steps" :key="label" class="flex flex-1 flex-col gap-1.5" :aria-current="i === step ? 'step' : null">
        <span :class="['h-1 rounded-full transition-colors', i <= step ? 'bg-[#0068d6]' : 'bg-slate-200']" />
        <span :class="['text-[11px] leading-none', i === step ? 'font-semibold text-slate-800' : 'text-slate-400']">{{ label }}</span>
      </li>
    </ol>

    <!-- 1. Get the app -->
    <section v-if="step === 0">
      <h2 class="text-2xl font-semibold text-slate-900">Set up two-step sign-in</h2>
      <p v-if="forced" class="mt-2 text-sm leading-relaxed text-slate-500">Atlas now asks for a code from your phone each time you sign in. Setup takes about a minute.</p>
      <p v-else-if="enforceDate" class="mt-2 text-sm leading-relaxed text-slate-500">This becomes required on <span class="font-medium text-slate-700">{{ enforceDate }}</span>. Setting it up now avoids any interruption.</p>
      <p v-else class="mt-2 text-sm leading-relaxed text-slate-500">Add a code from your phone to the way you sign in to Atlas.</p>

      <p class="mt-6 text-sm font-medium text-slate-800">First, install an authenticator app on your phone.</p>
      <ul class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200">
        <li v-for="app in ['Google Authenticator', 'Microsoft Authenticator', 'Authy']" :key="app" class="px-4 py-3 text-sm text-slate-700">{{ app }}</li>
      </ul>
      <p class="mt-2 text-xs text-slate-500">Free in the App Store and Google Play. Any app that supports time-based codes also works.</p>

      <p v-if="error" class="mt-4 text-sm text-red-600" role="alert">{{ error }}</p>
      <button type="button" :class="[primary, 'mt-7']" :disabled="busy" @click="begin">{{ busy ? 'Starting…' : 'I have an app' }}</button>
      <a :href="route('mfa.guide')" target="_blank" rel="noopener" class="mt-4 block text-center text-sm font-medium text-[#0068d6] hover:underline">How does this work?</a>
      <Link v-if="!forced" :href="route('dashboard')" class="mt-4 block text-center text-sm font-medium text-slate-500 hover:text-slate-800">Do this later</Link>
    </section>

    <!-- 2. Scan -->
    <section v-else-if="step === 1">
      <h2 class="text-2xl font-semibold text-slate-900">Scan this QR code</h2>
      <p class="mt-2 text-sm leading-relaxed text-slate-500">In your authenticator app, add a new account and point the camera at the code.</p>

      <div class="mt-6 flex justify-center rounded-xl border border-slate-200 bg-white p-4">
        <div class="h-[220px] w-[220px] [&>svg]:h-full [&>svg]:w-full" role="img" aria-label="QR code for your authenticator app" v-html="setup.qr_svg" />
      </div>

      <div class="mt-5 rounded-xl bg-slate-50 px-4 py-3.5">
        <p class="text-xs font-medium text-slate-600">Can't scan? Enter this key instead</p>
        <div class="mt-1.5 flex items-center justify-between gap-3">
          <code class="break-all font-mono text-sm tracking-wide text-slate-800">{{ groupedKey }}</code>
          <button type="button" class="inline-flex shrink-0 items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-1 text-xs font-medium text-slate-600 hover:bg-slate-50" @click="copyKey">
            <component :is="keyCopied ? CheckIcon : ClipboardDocumentIcon" class="h-3.5 w-3.5" />{{ keyCopied ? 'Copied' : 'Copy' }}
          </button>
        </div>
      </div>

      <button type="button" :class="[primary, 'mt-7']" @click="step = 2; error = ''">Continue</button>
      <button type="button" class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-slate-500 hover:text-slate-800" @click="step = 0"><ArrowLeftIcon class="h-4 w-4" />Back</button>
    </section>

    <!-- 3. Confirm -->
    <section v-else-if="step === 2">
      <h2 class="text-2xl font-semibold text-slate-900">Enter the 6-digit code</h2>
      <p class="mt-2 text-sm leading-relaxed text-slate-500">Type the code your app now shows for Atlas to finish linking it.</p>
      <form class="mt-7" @submit.prevent="confirm">
        <CodeInput v-model="code" :error="error" :disabled="busy" @complete="confirm" />
        <button type="submit" :class="[primary, 'mt-7']" :disabled="code.length !== 6 || busy">{{ busy ? 'Checking…' : 'Confirm' }}</button>
      </form>
      <button type="button" class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-slate-500 hover:text-slate-800" @click="step = 1; error = ''; code = ''"><ArrowLeftIcon class="h-4 w-4" />Back</button>
    </section>

    <!-- 4. Recovery codes -->
    <section v-else>
      <h2 class="text-2xl font-semibold text-slate-900">Save your recovery codes</h2>
      <p class="mt-2 text-sm leading-relaxed text-slate-500">If you lose your phone, each of these codes signs you in once. They are shown only now.</p>
      <div class="mt-3 flex items-start gap-2 rounded-lg bg-amber-50 px-3.5 py-2.5 text-xs leading-snug text-amber-800">
        <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span>Keep them where only you can reach them, not in a shared folder.</span>
      </div>
      <div class="mt-5"><RecoveryCodesPanel :codes="recoveryCodes" @acknowledged="saved = $event" /></div>
      <div v-if="passkeysEnabled && passkeysSupported()" class="mt-6"><PasskeyList mode="offer" /></div>
      <button type="button" :class="[primary, 'mt-7']" :disabled="!saved" @click="finish">Finish and continue to Atlas</button>
    </section>
    </template>

    <!-- Adding a passkey needs a fresh code. This page has no app layout, so it hosts the prompt itself. -->
    <StepUpModal />
  </MfaAuthShell>
</template>
