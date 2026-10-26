<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ClipboardDocumentCheckIcon, CheckCircleIcon, ArrowRightIcon, WifiIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ card: Object })

const done = computed(() => (props.card ? props.card.total - props.card.pending : 0))
const pct = computed(() => (props.card?.total ? Math.round((done.value / props.card.total) * 100) : 0))
</script>

<template>
  <!-- Open but not on the campus network -->
  <Link
    v-if="card && card.pending > 0 && card.campus_blocked"
    :href="route('student-portal.teacher-evaluations.index')"
    class="block rounded-2xl border border-amber-200 bg-amber-50 p-5 sm:p-6"
  >
    <div class="flex items-start gap-4">
      <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-100">
        <WifiIcon class="h-6 w-6 text-amber-600" />
      </span>
      <div class="min-w-0 flex-1">
        <p class="text-xs font-semibold uppercase tracking-widest text-amber-700">Teacher Evaluation is open</p>
        <p class="mt-1 text-lg font-semibold leading-snug text-slate-900">{{ card.period }}</p>
        <p class="mt-1 text-sm text-amber-900">Connect to the campus Wi-Fi or use a computer lab PC to start your evaluation.</p>
      </div>
    </div>
  </Link>

  <!-- Open: the dashboard's lead item -->
  <Link
    v-else-if="card && card.pending > 0"
    :href="route('student-portal.teacher-evaluations.index')"
    class="group block rounded-2xl bg-indigo-600 p-5 text-white shadow-sm transition-shadow hover:shadow-lg sm:flex sm:items-center sm:gap-6 sm:p-6"
  >
    <div class="flex flex-1 items-start gap-4">
      <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white/15">
        <ClipboardDocumentCheckIcon class="h-6 w-6 text-white" />
      </span>
      <div class="min-w-0 flex-1">
        <p class="text-xs font-semibold uppercase tracking-widest text-sky-100">Teacher Evaluation is open</p>
        <p class="mt-1 text-lg font-semibold leading-snug">{{ card.period }}</p>
        <p class="mt-1 text-sm text-sky-100">
          {{ done }} of {{ card.total }} teachers evaluated · {{ card.pending }} to go
        </p>
        <div class="mt-4 h-2 rounded-full bg-white/25">
          <div class="h-2 rounded-full bg-white transition-all duration-500" :style="{ width: pct + '%' }"></div>
        </div>
      </div>
    </div>
    <span class="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-white px-4 py-3 text-sm font-semibold text-indigo-700 transition-colors group-hover:bg-sky-50 sm:mt-0 sm:w-auto sm:shrink-0">
      {{ done > 0 ? 'Continue evaluating' : 'Start evaluating' }}
      <ArrowRightIcon class="h-4 w-4" />
    </span>
  </Link>

  <!-- Finished: slim thank-you row -->
  <Link
    v-else-if="card"
    :href="route('student-portal.teacher-evaluations.index')"
    class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 transition-colors hover:border-emerald-300"
  >
    <CheckCircleIcon class="h-5 w-5 shrink-0 text-emerald-500" />
    <span class="font-medium">You have evaluated all {{ card.total }} of your teachers. Thank you!</span>
  </Link>
</template>
