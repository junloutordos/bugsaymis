<script setup>
/*
 * Countdown notice shown to employees who haven't set up two-step sign-in yet, while the
 * enforcement date is in the future. Reappears each browser session; turns amber in the last 3 days.
 */
import { computed, ref } from 'vue'
import { usePage, Link } from '@inertiajs/vue3'
import { ShieldCheckIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const page = usePage()
const status = computed(() => page.props.mfaStatus)
const KEY = 'mfa-banner-dismissed'

function read() { try { return sessionStorage.getItem(KEY) === '1' } catch { return false } }
const dismissed = ref(read())
function dismiss() { dismissed.value = true; try { sessionStorage.setItem(KEY, '1') } catch { /* private mode */ } }

const visible = computed(() => !dismissed.value && status.value?.state === 'announced' && !status.value.enrolled && !status.value.exempt)
const urgent = computed(() => (status.value?.daysLeft ?? 99) <= 3)
const dateLabel = computed(() => status.value?.enforceAt
  ? new Date(status.value.enforceAt).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  : '')
const daysLabel = computed(() => {
  const d = status.value?.daysLeft
  if (d === null || d === undefined) return ''
  return d <= 0 ? 'Today' : d === 1 ? '1 day left' : `${d} days left`
})
</script>

<template>
  <div
    v-if="visible"
    role="status"
    :class="['mb-5 flex flex-col gap-3 rounded-xl border px-4 py-3.5 sm:flex-row sm:items-center sm:gap-4', urgent ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-white']"
  >
    <div class="flex min-w-0 flex-1 items-start gap-3">
      <ShieldCheckIcon :class="['mt-0.5 h-5 w-5 shrink-0', urgent ? 'text-amber-600' : 'text-indigo-500']" />
      <div class="min-w-0">
        <p class="text-sm font-semibold text-slate-900">
          Two-step sign-in becomes required on {{ dateLabel }}
          <span :class="['ml-1 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium', urgent ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600']">{{ daysLabel }}</span>
        </p>
        <p class="mt-0.5 text-xs text-slate-500">Set it up now, in about a minute, so you aren't interrupted on the day.</p>
      </div>
    </div>
    <div class="flex items-center gap-2 sm:shrink-0">
      <Link :href="route('mfa.setup')" class="inline-flex h-10 flex-1 items-center justify-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700 sm:h-9 sm:flex-none">Set up now</Link>
      <Link :href="route('mfa.guide')" class="inline-flex h-10 flex-1 items-center justify-center rounded-lg border border-slate-200 bg-white px-4 text-sm font-medium text-slate-700 hover:bg-slate-50 sm:h-9 sm:flex-none">How it works</Link>
      <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600 sm:h-9 sm:w-9" aria-label="Remind me later" @click="dismiss">
        <XMarkIcon class="h-4 w-4" />
      </button>
    </div>
  </div>
</template>
