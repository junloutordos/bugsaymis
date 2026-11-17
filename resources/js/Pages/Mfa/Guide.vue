<script setup>
/* "How to set up two-step sign-in" — standalone page so it also works for people who are still pending MFA. */
import { computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { ArrowLeftIcon, PrinterIcon, PlayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  enforceAt: { type: String, default: null },
  state: { type: String, default: 'voluntary' },
  trustDays: { type: Number, default: 30 },
  videoUrl: { type: String, default: null },
  passkeysEnabled: { type: Boolean, default: false },
})

const date = computed(() => props.enforceAt
  ? new Date(props.enforceAt).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  : null)

const steps = [
  { t: 'Install an authenticator app', d: 'On your phone, install Google Authenticator, Microsoft Authenticator or Authy from the App Store or Google Play. They are free.' },
  { t: 'Sign in to Atlas as usual', d: 'Use your PSHS-CRC Google account. When Atlas asks, choose “Set up two-step sign-in”.' },
  { t: 'Scan the QR code', d: 'In the app, tap the plus (+) button, choose “Scan a QR code”, and point the camera at the code on your screen. If you can’t scan, type in the key shown under it.' },
  { t: 'Type the 6-digit code', d: 'Enter the number the app shows for Atlas. It changes every 30 seconds, so use the current one.' },
  { t: 'Save your recovery codes', d: 'Download or print the 10 codes and keep them somewhere only you can reach. Each one works once, if you ever lose your phone.' },
]

const faqs = [
  { q: 'My code is rejected', a: 'Make sure the code you type is the one currently on screen, and that your phone’s date and time are set to “automatic”. A wrong clock is the most common cause. If it still fails, wait for the next code.' },
  { q: 'I lost or changed my phone', a: 'Sign in with one of your recovery codes, then ask the MIS administrator to reset your two-step sign-in so you can set it up on the new phone. If you have no recovery codes left, the administrator will verify your identity first.' },
  { q: 'I don’t have a smartphone', a: 'Tell the MIS administrator. A temporary exemption can be arranged for staff who have a good reason. It always has an end date.' },
  { q: 'What if I lose the device my passkey is on?', a: 'Sign in with your authenticator app or a recovery code, then remove that passkey from My Profile. Passkeys synced to your Google or Apple account may also be on your other devices.', passkey: true },
  { q: 'My device says it can’t use a passkey.', a: 'Some older computers and browsers don’t support them. Use your authenticator app instead, or try Atlas in an up-to-date browser or on your phone.', passkey: true },
  { q: 'What does “Trust this device” do?', a: `Atlas stops asking for a code on that browser for ${props.trustDays} days. Use it only on your own computer or phone, never on shared or laboratory computers. You can remove trusted browsers any time from My Profile.` },
]

function printPage() { window.print() }

function back() {
  if (window.history.length > 1) window.history.back()
  else router.visit('/')
}
</script>

<template>
  <Head title="How to set up two-step sign-in" />
  <div class="guide min-h-screen min-h-[100dvh] bg-slate-50 pb-16 font-sans text-slate-600">
    <header class="no-print border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-3xl items-center justify-between gap-3 px-5 py-3.5">
        <button type="button" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-600 hover:text-slate-900" @click="back">
          <ArrowLeftIcon class="h-4 w-4" />Back
        </button>
        <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="printPage">
          <PrinterIcon class="h-4 w-4" />Print
        </button>
      </div>
    </header>

    <main class="mx-auto max-w-3xl px-5 pt-8 sm:pt-12">
      <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="mb-5 h-10 w-10" />
      <h1 class="text-2xl font-semibold text-slate-900 sm:text-3xl">How to set up two-step sign-in</h1>
      <p class="mt-3 text-[15px] leading-relaxed">
        <template v-if="state === 'enforced'">Atlas now asks for a 6-digit code from your phone after you sign in with Google.</template>
        <template v-else-if="date">From <strong class="font-semibold text-slate-800">{{ date }}</strong>, Atlas will ask for a 6-digit code from your phone after you sign in with Google.</template>
        <template v-else>Atlas can ask for a 6-digit code from your phone after you sign in with Google.</template>
        Setting it up takes about a minute, and you only do it once.
      </p>

      <a v-if="videoUrl" :href="videoUrl" target="_blank" rel="noopener noreferrer"
        class="no-print mt-7 flex items-center gap-4 rounded-xl border border-slate-200 bg-white p-4 transition hover:border-indigo-300 hover:shadow-sm sm:p-5">
        <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-white" aria-hidden="true"><PlayIcon class="h-6 w-6" /></span>
        <span class="min-w-0">
          <span class="block text-[15px] font-semibold text-slate-900">Watch the 2-minute video guide</span>
          <span class="mt-0.5 block text-sm leading-relaxed">See every step on screen. Opens in a new tab.</span>
        </span>
      </a>

      <ol class="mt-9 space-y-3">
        <li v-for="(s, i) in steps" :key="s.t" class="flex gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
          <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-sm font-semibold text-white" aria-hidden="true">{{ i + 1 }}</span>
          <div class="min-w-0">
            <h2 class="text-[15px] font-semibold text-slate-900">{{ s.t }}</h2>
            <p class="mt-1 text-sm leading-relaxed">{{ s.d }}</p>
          </div>
        </li>
      </ol>

      <section class="mt-10">
        <h2 class="text-lg font-semibold text-slate-900">Every day after that</h2>
        <p class="mt-2 text-sm leading-relaxed">Sign in with Google, then type the code your app is showing. On your own computer or phone you can tick “Trust this device for {{ trustDays }} days” so you aren’t asked every time.</p>
      </section>

      <section v-if="passkeysEnabled" class="mt-10">
        <h2 class="text-lg font-semibold text-slate-900">Faster sign-in with a passkey</h2>
        <p class="mt-2 text-sm leading-relaxed">A passkey lets you sign in with your fingerprint, face or screen lock instead of typing a code. It only works on the real Atlas website, which makes it much harder for a fake page to trick you. Your authenticator app keeps working as a backup.</p>
        <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm leading-relaxed">
          <li>Sign in, then open My Profile and find Two-step sign-in.</li>
          <li>Choose Add a passkey and give it a name, such as “Work laptop”.</li>
          <li>Your device asks for your fingerprint, face or screen lock. That's it.</li>
        </ol>
        <p class="mt-3 text-sm leading-relaxed">Add one only on your own devices, never on a shared or laboratory computer.</p>
      </section>

      <section class="mt-10">
        <h2 class="text-lg font-semibold text-slate-900">Questions</h2>
        <div class="mt-3 divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
          <details v-for="f in faqs.filter((x) => !x.passkey || passkeysEnabled)" :key="f.q" class="group px-4 py-3.5 sm:px-5">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 text-[15px] font-medium text-slate-800">
              {{ f.q }}
              <span class="text-slate-400 transition-transform group-open:rotate-45" aria-hidden="true">+</span>
            </summary>
            <p class="mt-2 text-sm leading-relaxed">{{ f.a }}</p>
          </details>
        </div>
      </section>

      <p class="mt-10 text-sm">Still stuck? Contact the MIS administrator.</p>
    </main>
  </div>
</template>

<style>
@media print {
  .no-print { display: none !important; }
  .guide { background: #fff !important; padding-bottom: 0 !important; }
  details > * { display: block !important; }
  details summary span { display: none; }
}
</style>
