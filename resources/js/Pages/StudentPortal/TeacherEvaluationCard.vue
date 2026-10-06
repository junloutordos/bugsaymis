<script setup>
import { Link } from '@inertiajs/vue3'
import { ClipboardDocumentCheckIcon } from '@heroicons/vue/24/outline'

defineProps({ card: Object })
</script>

<template>
  <Link v-if="card" :href="route('student-portal.teacher-evaluations.index')"
    class="flex items-center gap-4 rounded-2xl border bg-white p-5 shadow-sm transition-colors"
    :class="card.pending > 0 ? 'border-indigo-200 hover:border-indigo-300' : 'border-slate-200'">
    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-indigo-600">
      <ClipboardDocumentCheckIcon class="h-6 w-6" />
    </div>
    <div class="min-w-0 flex-1">
      <p class="font-semibold text-slate-800">Teacher Evaluation is open</p>
      <p class="text-sm text-slate-500">
        {{ card.pending > 0 ? `${card.pending} of ${card.total} teachers still to evaluate` : 'You have evaluated all your teachers. Thank you!' }}
      </p>
    </div>
    <span v-if="card.pending > 0" class="shrink-0 rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white">Continue</span>
  </Link>
</template>
