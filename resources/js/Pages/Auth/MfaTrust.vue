<script setup>
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import { ComputerDesktopIcon } from '@heroicons/vue/24/outline'
import MfaAuthShell from '@/Components/Mfa/MfaAuthShell.vue'

defineProps({
  email: { type: String, default: '' },
  trustDays: { type: Number, default: 30 },
})

const busy = ref(false)
const error = ref('')

async function choose(routeName) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const { data } = await axios.post(route(routeName))
    window.location.href = data.redirect || '/'
  } catch (e) {
    const status = e.response?.status
    if (status === 401 || status === 403 || status === 419) { window.location.href = '/login'; return }
    error.value = 'Something went wrong. Please try again.'
    busy.value = false
  }
}
</script>

<template>
  <Head title="Trust this browser?" />
  <MfaAuthShell>
    <div class="flex h-12 w-12 items-center justify-center rounded-full bg-[#0068d6]/10 text-[#0068d6]">
      <ComputerDesktopIcon class="h-6 w-6" />
    </div>
    <h2 class="mt-5 text-2xl font-semibold text-slate-900">Trust this browser?</h2>
    <p class="mt-2 text-sm leading-relaxed text-slate-500">
      Skip the code on this browser for {{ trustDays }} days. Don't do this on shared or lab computers.
    </p>

    <p v-if="error" class="mt-4 text-sm text-red-600" role="alert">{{ error }}</p>

    <button
      type="button" :disabled="busy"
      class="mt-7 inline-flex h-11 w-full items-center justify-center rounded-lg bg-[#0068d6] text-sm font-semibold text-white shadow-sm transition-colors hover:bg-[#005bbd] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0068d6] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
      @click="choose('mfa.trust.store')"
    >Trust this browser</button>
    <button
      type="button" :disabled="busy"
      class="mt-3 inline-flex h-11 w-full items-center justify-center rounded-lg border border-slate-200 bg-white text-sm font-semibold text-slate-700 transition-colors hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0068d6] focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
      @click="choose('mfa.trust.skip')"
    >Not now</button>

    <div class="mt-8 border-t border-slate-100 pt-4 text-xs text-slate-500">
      Signed in as <span class="font-medium text-slate-700">{{ email }}</span>
    </div>
  </MfaAuthShell>
</template>
