<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowRightIcon, CheckCircleIcon, ClipboardDocumentCheckIcon, WifiIcon } from '@heroicons/vue/24/outline'

defineProps({ card: Object })
</script>

<template>
  <Link v-if="card && card.pending && card.campus_blocked" :href="route('student-portal.alp-evaluation.index')"
    class="flex items-start gap-4 rounded-2xl border border-amber-200 bg-amber-50 p-5">
    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-100"><WifiIcon class="h-6 w-6 text-amber-600" /></span>
    <span class="min-w-0">
      <span class="block font-heading text-base font-semibold text-slate-900">Evaluate your ALP adviser</span>
      <span class="mt-1 block text-sm text-amber-900">Connect to the campus Wi-Fi or use a computer lab PC to answer.</span>
    </span>
  </Link>

  <Link v-else-if="card && card.pending" :href="route('student-portal.alp-evaluation.index')"
    class="group block rounded-2xl bg-indigo-600 p-5 text-white shadow-sm transition-shadow hover:shadow-lg sm:flex sm:items-center sm:gap-6 sm:p-6">
    <span class="flex flex-1 items-start gap-4">
      <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white/15"><ClipboardDocumentCheckIcon class="h-6 w-6" /></span>
      <span class="min-w-0">
        <span class="block font-heading text-lg font-semibold leading-snug">Evaluate your ALP adviser</span>
        <span class="mt-1 block text-sm text-sky-100">{{ card.adviser }} · {{ card.club }}</span>
        <span class="mt-0.5 block text-xs text-sky-100/90">{{ card.period }}. Needed for your club clearance.</span>
      </span>
    </span>
    <span class="mt-4 flex w-full items-center justify-center gap-2 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-indigo-700 transition-colors group-hover:bg-sky-50 sm:mt-0 sm:w-auto sm:shrink-0">
      {{ card.started ? 'Continue' : 'Start' }} <ArrowRightIcon class="h-4 w-4" />
    </span>
  </Link>

  <Link v-else-if="card" :href="route('student-portal.alp-evaluation.index')"
    class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 transition-colors hover:border-emerald-300">
    <CheckCircleIcon class="h-5 w-5 shrink-0 text-emerald-500" />
    <span class="font-medium">You have evaluated your ALP adviser. Thank you!</span>
  </Link>
</template>
