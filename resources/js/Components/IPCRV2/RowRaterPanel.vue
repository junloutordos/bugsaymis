<script setup>
import { computed, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  rows: { type: Array, required: true },
})

const STATES = {
  open: ['amber', 'Waiting'],
  rated: ['green', 'Rated'],
  na_pending: ['amber', 'N/A to confirm'],
  not_applicable: ['slate', 'Not applicable'],
}

const done = computed(() => props.rows.filter((r) => ['rated', 'not_applicable'].includes(r.state)).length)
const busy = ref(false)
// A refused "Submit to PMT" or signature lands here, next to the rows that caused it.
const refusal = computed(() => usePage().props.errors?.status ?? null)

const confirmNa = (row) => router.post(route('ipcr-v2.rating.na.confirm', [row.type, row.id]), {}, {
  preserveScroll: true,
  onStart: () => { busy.value = true },
  onFinish: () => { busy.value = false },
})
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <h2 class="text-sm font-semibold text-slate-900">Who rates this IPCR</h2>
      <span class="text-xs text-slate-500">{{ done }} of {{ rows.length }} rows done</span>
    </header>
    <p v-if="refusal" role="alert" class="border-b border-slate-200 bg-red-50 px-4 py-2 text-sm text-red-700">{{ refusal }}</p>
    <ul class="divide-y divide-slate-100">
      <li v-for="row in rows" :key="`${row.type}-${row.id}`" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0 sm:flex-1">
          <p class="break-words text-sm font-medium text-slate-900">{{ row.target ?? row.label }}</p>
          <p class="break-words text-xs text-slate-500">
            {{ row.label }} · <template v-if="row.rater">{{ row.rater }} ({{ row.reason }})</template>
            <span v-else class="font-medium text-red-600">No rater: check the rating chain</span>
          </p>
          <p v-if="row.na_reason" class="mt-1 break-words text-xs text-slate-600">Not applicable because: {{ row.na_reason }}</p>
        </div>
        <span class="flex items-center gap-2">
          <AppBadge :color="STATES[row.state][0]">{{ STATES[row.state][1] }}</AppBadge>
          <AppButton v-if="row.can_confirm" variant="secondary" :disabled="busy" @click="confirmNa(row)">Confirm N/A</AppButton>
        </span>
      </li>
    </ul>
  </section>
</template>
