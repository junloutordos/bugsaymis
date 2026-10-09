<script setup>
// Premium e-signature sheet for the Weekly Assessment Tracker review chain: shows exactly what is being
// signed, previews the signer's signature, takes a segmented 6-digit PIN and an optional remark.
import { ref, watch, computed, nextTick } from 'vue'
import { FingerPrintIcon, ShieldCheckIcon, LockClosedIcon, XMarkIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show:          { type: Boolean, default: false },
  title:         { type: String, default: 'Sign & confirm' },
  subtitle:      { type: String, default: '' },
  summary:       { type: Array, default: () => [] },      // [{ label, value }]
  consequence:   { type: String, default: '' },           // what this action will do
  hasPin:        { type: Boolean, default: false },
  signatureUri:  { type: String, default: null },
  loading:       { type: Boolean, default: false },
  serverError:   { type: String, default: '' },
  confirmLabel:  { type: String, default: 'Sign' },
  withRemarks:   { type: Boolean, default: false },
  remarksLabel:  { type: String, default: 'Remarks (optional)' },
  tone:          { type: String, default: 'indigo' },     // indigo | emerald | rose
})
const emit = defineEmits(['confirm', 'cancel'])

const pin = ref('')
const remarks = ref('')
const localError = ref('')
const pinInput = ref(null)

watch(() => props.show, async (val) => {
  if (val) {
    await nextTick()
    pinInput.value?.focus()
  } else {
    pin.value = ''
    remarks.value = ''
    localError.value = ''
  }
})
watch(() => props.serverError, () => { if (props.serverError) pin.value = '' })

const tones = {
  indigo:  { head: 'from-indigo-600 via-indigo-600 to-violet-600', btn: 'bg-indigo-600 hover:bg-indigo-700 shadow-indigo-600/30', ring: 'focus:ring-indigo-500/40' },
  emerald: { head: 'from-emerald-600 via-emerald-600 to-teal-600', btn: 'bg-emerald-600 hover:bg-emerald-700 shadow-emerald-600/30', ring: 'focus:ring-emerald-500/40' },
  rose:    { head: 'from-rose-600 via-rose-600 to-orange-500',     btn: 'bg-rose-600 hover:bg-rose-700 shadow-rose-600/30',       ring: 'focus:ring-rose-500/40' },
}
const t = computed(() => tones[props.tone] ?? tones.indigo)
const error = computed(() => localError.value || props.serverError)

function onPinInput(e) {
  pin.value = e.target.value.replace(/\D/g, '').slice(0, 6)
  localError.value = ''
}

function confirm() {
  localError.value = ''
  if (props.hasPin && !/^\d{6}$/.test(pin.value)) {
    localError.value = 'Enter your 6-digit signature PIN.'
    return
  }
  emit('confirm', { pin: props.hasPin ? pin.value : null, remarks: remarks.value.trim() })
}
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out" enter-from-class="opacity-0" enter-to-class="opacity-100"
      leave-active-class="transition duration-150 ease-in" leave-from-class="opacity-100" leave-to-class="opacity-0">
      <div v-if="show" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 p-4 backdrop-blur-sm sm:items-center"
        @keydown.esc="emit('cancel')">
        <div class="w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-900/10" role="dialog" aria-modal="true" :aria-label="title">

          <!-- Header -->
          <div :class="['relative overflow-hidden bg-gradient-to-br px-6 pb-5 pt-5 text-white', t.head]">
            <span class="pointer-events-none absolute -right-8 -top-10 h-32 w-32 rounded-full bg-white/10 blur-2xl" />
            <span class="pointer-events-none absolute -bottom-12 left-10 h-24 w-24 rounded-full bg-white/10 blur-xl" />
            <button type="button" class="absolute right-3 top-3 rounded-lg p-1.5 text-white/70 transition hover:bg-white/15 hover:text-white" aria-label="Close" @click="emit('cancel')">
              <XMarkIcon class="h-4 w-4" />
            </button>
            <div class="relative flex items-center gap-3">
              <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-white/15 ring-1 ring-white/25 backdrop-blur">
                <FingerPrintIcon class="h-6 w-6" />
              </span>
              <div>
                <h3 class="text-base font-semibold leading-tight">{{ title }}</h3>
                <p v-if="subtitle" class="mt-0.5 text-xs text-white/80">{{ subtitle }}</p>
              </div>
            </div>
          </div>

          <div class="space-y-4 px-6 py-5">
            <!-- What is being signed -->
            <dl v-if="summary.length" class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-slate-50/60 text-sm">
              <div v-for="row in summary" :key="row.label" class="flex items-start justify-between gap-4 px-3.5 py-2">
                <dt class="shrink-0 text-xs font-medium uppercase tracking-wide text-slate-400">{{ row.label }}</dt>
                <dd class="text-right font-medium text-slate-800">{{ row.value }}</dd>
              </div>
            </dl>

            <p v-if="consequence" class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs leading-relaxed text-amber-800">
              <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0" />
              <span>{{ consequence }}</span>
            </p>

            <!-- Signature preview -->
            <div v-if="signatureUri" class="relative flex min-h-[72px] items-center justify-center rounded-xl border border-dashed border-slate-300 bg-white px-4 py-3">
              <img :src="signatureUri" alt="Your signature" class="max-h-14 max-w-[220px] object-contain" />
              <span class="absolute bottom-1.5 right-2.5 text-[10px] font-medium uppercase tracking-wider text-slate-300">Your signature</span>
            </div>
            <div v-else class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-800">
              <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
              <span>No signature image on file. Add one under <strong>Profile → Digital Signature</strong>; the signature is still recorded cryptographically.</span>
            </div>

            <!-- Remarks -->
            <div v-if="withRemarks">
              <label class="mb-1 block text-xs font-medium text-slate-600">{{ remarksLabel }}</label>
              <textarea v-model="remarks" rows="2" maxlength="2000"
                :class="['w-full resize-none rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-300 shadow-sm focus:border-transparent focus:outline-none focus:ring-2', t.ring]"
                placeholder="Anything the next reviewer should know…" />
            </div>

            <!-- PIN -->
            <div v-if="hasPin">
              <label class="mb-1.5 block text-xs font-medium text-slate-600">Signature PIN</label>
              <div class="relative" @click="pinInput?.focus()">
                <input ref="pinInput" :value="pin" type="password" inputmode="numeric" autocomplete="one-time-code" maxlength="6"
                  class="absolute inset-0 z-10 h-full w-full cursor-text opacity-0" aria-label="6-digit signature PIN"
                  @input="onPinInput" @keyup.enter="confirm" />
                <div class="flex gap-2">
                  <span v-for="i in 6" :key="i"
                    :class="['flex h-11 flex-1 items-center justify-center rounded-xl border bg-white text-lg shadow-sm transition-all',
                      pin.length === i - 1 ? 'border-indigo-400 ring-2 ring-indigo-500/20' : (error ? 'border-rose-300' : 'border-slate-200')]">
                    <span v-if="pin.length >= i" class="h-2.5 w-2.5 rounded-full bg-slate-800" />
                  </span>
                </div>
              </div>
              <p v-if="error" class="mt-1.5 flex items-center gap-1 text-xs font-medium text-rose-600" role="alert">
                <ExclamationTriangleIcon class="h-3.5 w-3.5" /> {{ error }}
              </p>
            </div>
            <p v-else class="flex items-start gap-2 rounded-xl bg-slate-50 px-3.5 py-2.5 text-xs text-slate-500">
              <ShieldCheckIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
              <span>You have no signature PIN yet. Set one under <strong>Profile → Digital Signature</strong> to PIN-protect your signature.</span>
            </p>
          </div>

          <!-- Actions -->
          <div class="flex items-center justify-end gap-2 border-t border-slate-100 bg-slate-50/60 px-6 py-3.5">
            <button type="button" :disabled="loading" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 transition hover:bg-slate-100 disabled:opacity-50" @click="emit('cancel')">Cancel</button>
            <button type="button" :disabled="loading"
              :class="['inline-flex items-center gap-2 rounded-lg px-5 py-2 text-sm font-semibold text-white shadow-lg transition active:scale-[0.98] disabled:opacity-60', t.btn]"
              @click="confirm">
              <svg v-if="loading" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a8 8 0 00-8 8h4z" /></svg>
              <FingerPrintIcon v-else class="h-4 w-4" />
              {{ loading ? 'Signing…' : confirmLabel }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
