<script setup>
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import {
  KeyIcon, DocumentCheckIcon, ClockIcon, QrCodeIcon,
  LockClosedIcon, FingerPrintIcon, EnvelopeIcon, EyeIcon, ShieldCheckIcon, NoSymbolIcon,
} from '@heroicons/vue/24/outline'

defineProps({ show: Boolean, canLock: { type: Boolean, default: false } })
defineEmits(['close', 'lock'])

const steps = [
  { icon: KeyIcon, title: 'You confirm it is you', text: 'You enter your signing PIN or approve with your passkey. Without one of them, nothing is signed.' },
  { icon: DocumentCheckIcon, title: 'The document is sealed', text: 'Atlas takes a fingerprint of the document (SHA-256) and signs it with a secret key that stays on the server, never in your browser. Your signature image, name and the date are stamped on the document with a QR code.' },
  { icon: ClockIcon, title: 'The use is recorded', text: 'The time, device, IP address and method are saved to your Signature Activity. You and Administrators can see them, and an Administrator looking at your page is written to the audit log.' },
  { icon: QrCodeIcon, title: 'Anyone can check it', text: 'Scanning the QR code opens a verification page. If even one character of the document changes after signing, the fingerprint no longer matches and the check fails.' },
]

const protections = [
  { icon: NoSymbolIcon, title: 'Your PIN is never stored as typed', text: 'It is saved as a one-way hash, so nobody, including the MIS Office, can read it back.' },
  { icon: LockClosedIcon, title: 'Guessing is limited', text: 'After 5 wrong PINs in 15 minutes, signing pauses until that window has passed.' },
  { icon: FingerPrintIcon, title: 'A passkey instead of a PIN', text: 'Approve with your fingerprint, face or device lock where your device supports it.' },
  { icon: EnvelopeIcon, title: 'You are told about changes', text: 'Changing your PIN, signature image or passkey sends you an email with a link to lock signing if it was not you.' },
  { icon: ShieldCheckIcon, title: 'A lock that holds everywhere', text: 'Once locked, nothing can be signed in your name until you unlock it after proving it is you.' },
  { icon: EyeIcon, title: 'Looking is logged', text: 'Each time an Administrator opens someone’s signature activity, the audit log records it.' },
]
</script>

<template>
  <AppModal :show="show" title="How your digital signature works" subtitle="What happens when you sign, and what keeps it yours" size="3xl" @close="$emit('close')">
    <div class="space-y-7">
      <p class="max-w-2xl text-sm leading-relaxed text-slate-600">
        Your digital signature is your signing PIN or passkey together with the signature image on your profile.
        Atlas uses it to approve and seal documents in your name, and records every use on this page.
      </p>

      <section aria-labelledby="hiw-steps">
        <h3 id="hiw-steps" class="font-heading text-sm font-semibold text-indigo-900">What happens when you sign</h3>
        <ol class="mt-3">
          <li v-for="(s, i) in steps" :key="s.title" class="relative flex gap-4 pb-5 last:pb-0">
            <span v-if="i < steps.length - 1" class="absolute left-[19px] top-10 bottom-1 w-px bg-slate-200" aria-hidden="true" />
            <span class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-indigo-200 bg-white text-indigo-700">
              <component :is="s.icon" class="h-5 w-5" aria-hidden="true" />
            </span>
            <div class="min-w-0 pt-0.5">
              <p class="text-sm font-semibold text-slate-900"><span class="text-slate-400">{{ i + 1 }}.</span> {{ s.title }}</p>
              <p class="mt-0.5 max-w-2xl text-sm leading-relaxed text-slate-600">{{ s.text }}</p>
            </div>
          </li>
        </ol>
      </section>

      <section aria-labelledby="hiw-safe">
        <h3 id="hiw-safe" class="font-heading text-sm font-semibold text-indigo-900">How it is protected</h3>
        <ul class="mt-3 grid gap-x-8 sm:grid-cols-2">
          <li v-for="p in protections" :key="p.title" class="flex gap-3 border-t border-slate-100 py-3">
            <component :is="p.icon" class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" aria-hidden="true" />
            <div class="min-w-0">
              <p class="text-sm font-medium text-slate-900">{{ p.title }}</p>
              <p class="mt-0.5 text-sm leading-snug text-slate-600">{{ p.text }}</p>
            </div>
          </li>
        </ul>
      </section>

      <section aria-labelledby="hiw-wrong" class="rounded-lg bg-slate-50 px-4 py-4 ring-1 ring-slate-200/70">
        <h3 id="hiw-wrong" class="text-sm font-semibold text-slate-900">If something looks wrong</h3>
        <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm leading-relaxed text-slate-600">
          <li>Select <strong class="font-semibold text-slate-900">This wasn’t me</strong> to lock your signing right away.</li>
          <li>Change your signature PIN in Profile → Digital Signature. Signing opens again once you prove it is you.</li>
          <li>Tell the MIS Office so they can review the use.</li>
        </ol>
        <p class="mt-3 text-sm text-slate-600">Keep your PIN to yourself and do not share it with anyone, including colleagues who offer to help.</p>
      </section>
    </div>

    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <AppButton v-if="canLock" variant="danger" @click="$emit('lock')">This wasn’t me</AppButton>
        <AppButton variant="secondary" @click="$emit('close')">Close</AppButton>
      </div>
    </template>
  </AppModal>
</template>
