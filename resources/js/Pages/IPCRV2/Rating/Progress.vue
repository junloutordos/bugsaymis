<script setup>
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  summary: { type: Object, required: true },
  periods: { type: Array, required: true },
  periodId: { type: Number, default: null },
})

const percent = (d) => (d.rows ? Math.round((d.done / d.rows) * 100) : 0)
const total = computed(() => props.summary.divisions.reduce((sum, d) => ({ rows: sum.rows + d.rows, done: sum.done + d.done }), { rows: 0, done: 0 }))
const pick = (event) => router.get(route('ipcr-v2.rating.progress'), { period: event.target.value }, { preserveState: true })
</script>

<template>
  <Head title="Rating Progress" />
  <AdminLayout title="Rating Progress">
    <AppPageHeader title="Rating Progress" subtitle="IPCRs submitted for rating and still being rated." />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-slate-700">{{ total.done }} of {{ total.rows }} rows done</p>
      <label class="flex items-center gap-2 text-sm text-slate-600">
        Period
        <select :value="periodId" class="rounded-lg border border-slate-200 bg-white py-2 pl-3 pr-9 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" @change="pick">
          <option v-for="period in periods" :key="period.id" :value="period.id">{{ period.label }}</option>
        </select>
      </label>
    </div>

    <EmptyState v-if="!summary.divisions.length" title="Nothing is being rated" subtitle="IPCRs appear here once they are submitted for rating with row raters switched on." />

    <template v-else>
      <section v-if="summary.unassigned.length" class="mb-4 rounded-xl border border-red-200 bg-white">
        <h2 class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-900">Rows with no active rater ({{ summary.unassigned.length }})</h2>
        <ul class="divide-y divide-slate-100">
          <li v-for="(row, index) in summary.unassigned" :key="index" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
            <span class="min-w-0 break-words text-sm text-slate-700">
              <span class="font-medium text-slate-900">{{ row.employee }}</span> · {{ row.label }}
              <span v-if="row.rater" class="text-slate-500">· {{ row.rater }} is no longer active</span>
              <span v-if="!row.can_reassign" class="block text-xs text-slate-500">{{ row.handler ? `${row.handler} or an Administrator can reassign it` : 'An Administrator can reassign it' }}</span>
            </span>
            <Link :href="row.url" class="text-sm font-medium text-indigo-600 hover:underline">{{ row.can_reassign ? 'Open and reassign' : 'View IPCR' }}</Link>
          </li>
        </ul>
      </section>

      <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-xl border border-slate-200 bg-white">
          <h2 class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-900">By division</h2>
          <ul class="divide-y divide-slate-100">
            <li v-for="division in summary.divisions" :key="division.id" class="px-4 py-3">
              <div class="flex items-baseline justify-between gap-3">
                <p class="min-w-0 break-words text-sm font-medium text-slate-900">{{ division.name }}</p>
                <p class="shrink-0 text-xs tabular-nums text-slate-500">{{ division.done }} of {{ division.rows }}</p>
              </div>
              <div class="mt-2 h-2 rounded-full bg-slate-100" role="progressbar" :aria-label="`${division.name} rows done`" :aria-valuenow="division.done" aria-valuemin="0" :aria-valuemax="division.rows">
                <div class="h-2 rounded-full bg-indigo-600" :style="{ width: `${percent(division)}%` }" />
              </div>
              <p class="mt-1 text-xs text-slate-500">{{ division.records }} {{ division.records === 1 ? 'IPCR' : 'IPCRs' }}<template v-if="division.to_confirm"> · {{ division.to_confirm }} N/A to confirm</template></p>
            </li>
          </ul>
        </section>

        <section class="rounded-xl border border-slate-200 bg-white">
          <h2 class="border-b border-slate-200 px-4 py-3 text-sm font-semibold text-slate-900">Waiting on</h2>
          <p v-if="!summary.raters.length" class="px-4 py-3 text-sm text-slate-500">No rater has rows left to score.</p>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="rater in summary.raters" :key="rater.id" class="flex items-center justify-between gap-3 px-4 py-3">
              <span class="min-w-0 break-words text-sm text-slate-900">{{ rater.name }} <AppBadge v-if="!rater.active" color="red">Inactive</AppBadge></span>
              <span class="shrink-0 text-xs tabular-nums text-slate-500">{{ rater.waiting }} {{ rater.waiting === 1 ? 'row' : 'rows' }}</span>
            </li>
          </ul>
        </section>
      </div>
    </template>
  </AdminLayout>
</template>
