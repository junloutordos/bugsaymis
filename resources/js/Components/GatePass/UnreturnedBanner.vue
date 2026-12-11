<script setup>
// The employee's own warning about gate pass slips HR has not received.
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { fmtDate, plural } from './returnFormat'

defineProps({
  notice: { type: Object, default: null }, // { passes: [], holds_dtr: bool }
})
</script>

<template>
  <section v-if="notice" role="alert" class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-amber-200">
    <div class="flex gap-3 border-l-4 border-amber-500 p-4 sm:p-5">
      <ExclamationTriangleIcon class="h-6 w-6 shrink-0 text-amber-500" aria-hidden="true" />
      <div class="min-w-0 flex-1">
        <h2 class="font-heading text-sm font-semibold text-slate-900">
          You have {{ plural(notice.passes.length, 'gate pass', 'gate passes') }} not returned to HR
        </h2>
        <p class="mt-0.5 text-sm text-slate-600">
          Return the signed slip to HR so your actual time out can be recorded.
          <span v-if="notice.holds_dtr" class="font-medium text-slate-800">Your DTR for these dates cannot be printed until then.</span>
        </p>
        <ul class="mt-3 flex flex-wrap gap-2">
          <li v-for="p in notice.passes" :key="p.gatepass_id" class="rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-amber-100">
            <span class="font-semibold">{{ fmtDate(p.date) }}</span>
            <span class="ml-1 font-mono text-slate-500">{{ p.controlno }}</span>
          </li>
        </ul>
      </div>
    </div>
  </section>
</template>
