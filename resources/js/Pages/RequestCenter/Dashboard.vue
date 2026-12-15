<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { input } from './Components/format'

const props = defineProps({ month: String, report: Object })

const month = ref(props.month)
const show = () => router.get(route('request-center.dashboard.index'), { month: month.value }, { preserveState: true })
const value = (v, suffix = '') => (v === null || v === undefined ? '—' : `${v}${suffix}`)
const tallest = computed(() => Math.max(1, ...props.report.trend.map((m) => m.on_time + m.late)))
const cards = computed(() => [
  ['Released on time', value(props.report.on_time_rate, '%'), props.report.released ? `${props.report.on_time} of ${props.report.released} released requests` : 'No releases yet'],
  ['Average processing time', value(props.report.average_days, ' days'), props.report.committed_days === null ? 'No releases yet' : `Committed: ${props.report.committed_days} days`],
  ['Overdue now', String(props.report.overdue), `${props.report.due_today} due today`],
  ['Client satisfaction', value(props.report.satisfaction, ' / 5'), `${props.report.answered} survey answers on documents`],
  ['Queue visit rating', value(props.report.visits.satisfaction, ' / 5'), `${props.report.visits.answered} survey answers on visits`],
])
</script>

<template>
  <Head title="ARTA Dashboard" />
  <AdminLayout title="ARTA Dashboard">
    <AppPageHeader title="ARTA service dashboard" subtitle="Record requests released in the chosen month">
      <template #actions>
        <span data-help="rc-dash-month" class="flex flex-wrap gap-2">
        <input v-model="month" type="month" :class="[input, '!w-auto']" aria-label="Month" @change="show" />
        <AppButton as="a" variant="secondary" :href="route('request-center.dashboard.export', { month })">Export to Excel</AppButton>
        </span>
      </template>
    </AppPageHeader>

    <div data-help="rc-dash-cards" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
      <div v-for="[title, figure, note] in cards" :key="title" class="rounded-2xl border border-slate-200 bg-white p-4">
        <p class="text-sm text-slate-500">{{ title }}</p>
        <p :class="['my-1 text-3xl font-bold tabular-nums', title === 'Overdue now' && report.overdue ? 'text-danger-600' : 'text-slate-900']">{{ figure }}</p>
        <p class="text-xs text-slate-500">{{ note }}</p>
      </div>
    </div>

    <div class="mt-4 grid gap-4 xl:grid-cols-2">
      <section data-help="rc-dash-releases" class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 text-sm font-semibold text-slate-900">Released each month</h2>
        <div class="flex h-48 items-end justify-around gap-3">
          <div v-for="m in report.trend" :key="m.label" class="flex h-full flex-1 flex-col items-center justify-end gap-0.5">
            <span class="text-xs tabular-nums text-slate-500">{{ m.on_time + m.late || '' }}</span>
            <span class="w-8 rounded-t bg-danger-600" :style="{ height: `${(m.late / tallest) * 75}%` }" />
            <span class="w-8 bg-indigo-600" :style="{ height: `${(m.on_time / tallest) * 75}%` }" />
            <span class="text-xs text-slate-500">{{ m.label }}</span>
          </div>
        </div>
        <p class="mt-2 text-xs text-slate-500"><span class="mr-1 inline-block h-2 w-2 bg-indigo-600" />On time <span class="ml-3 mr-1 inline-block h-2 w-2 bg-danger-600" />Late</p>
      </section>

      <section class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 text-sm font-semibold text-slate-900">Time used by document, in working days</h2>
        <p v-if="!report.by_document.length" class="text-sm text-slate-500">No releases yet.</p>
        <div v-for="d in report.by_document" :key="d.name" class="mb-2 grid grid-cols-[minmax(0,1fr)_3rem_4.5rem] items-center gap-3 text-sm sm:grid-cols-[minmax(0,1fr)_8rem_4.5rem]">
          <span>{{ d.name }}</span>
          <span class="h-1.5 overflow-hidden rounded-full bg-slate-100"><span :class="['block h-full', d.used > d.committed ? 'bg-danger-600' : 'bg-indigo-600']" :style="{ width: `${Math.min(100, (d.used / d.committed) * 100)}%` }" /></span>
          <span class="text-right font-semibold tabular-nums">{{ d.used }} of {{ d.committed }}</span>
        </div>
      </section>

      <section data-help="rc-dash-quality" class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 text-sm font-semibold text-slate-900">Service quality dimensions</h2>
        <div v-for="(score, name) in report.dimensions" :key="name" class="mb-2 grid grid-cols-[minmax(0,1fr)_8rem_3rem] items-center gap-3 text-sm">
          <span>{{ name }}</span>
          <span class="h-1.5 overflow-hidden rounded-full bg-slate-100"><span class="block h-full bg-indigo-600" :style="{ width: `${((score ?? 0) / 5) * 100}%` }" /></span>
          <span class="text-right font-semibold tabular-nums">{{ value(score) }}</span>
        </div>
        <h2 class="mb-2 mt-4 text-sm font-semibold text-slate-900">Citizen's Charter awareness</h2>
        <div v-for="(share, name) in report.charter" :key="name" class="mb-2 grid grid-cols-[minmax(0,1fr)_8rem_3.5rem] items-center gap-3 text-sm">
          <span>{{ name }}</span>
          <span class="h-1.5 overflow-hidden rounded-full bg-slate-100"><span class="block h-full bg-indigo-600" :style="{ width: `${share ?? 0}%` }" /></span>
          <span class="text-right font-semibold tabular-nums">{{ value(share, '%') }}</span>
        </div>
      </section>

      <section data-help="rc-dash-attention" class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="mb-3 text-sm font-semibold text-slate-900">Needs attention</h2>
        <p v-if="!report.attention.length" class="text-sm text-slate-500">Nothing is overdue or due today.</p>
        <Link v-for="a in report.attention" :key="a.id" :href="route('request-center.queue.show', a.id)" class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 py-2 text-sm last:border-0">
          <span class="font-semibold tabular-nums">{{ a.number }}</span>
          <span class="text-slate-600">{{ a.waiting_at }}</span>
          <AppBadge :color="a.arta.tone">{{ a.arta.label }}</AppBadge>
        </Link>
      </section>
    </div>
  </AdminLayout>
</template>
