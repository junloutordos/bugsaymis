<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import { computed } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmAction } from '@/Composables/useConfirm.js'
import { useSubmit } from '@/Composables/useSubmit'
import { ArrowRightIcon, PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  year: Number,
  years: { type: Array, default: () => [] },
  periods: { type: Array, default: () => [] },
  nextMonth: Object,
  goLive: String,
  fundCluster: String,
  canEdit: Boolean,
})

const { isSubmitting, submit } = useSubmit()

const MONTHS = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
const STATUS = {
  draft: { label: 'Draft', color: 'slate' },
  computed: { label: 'Computed', color: 'blue' },
  in_certification: { label: 'In certification', color: 'amber' },
  approved: { label: 'Approved', color: 'blue' },
  paid: { label: 'Paid', color: 'blue' },
  closed: { label: 'Released', color: 'green' },
}
const peso = (v) => '₱' + Number(v ?? 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

const latest = computed(() => props.periods[props.periods.length - 1] ?? null)
const nextLabel = computed(() => `${MONTHS[props.nextMonth.month]} ${props.nextMonth.year}`)
const goLiveLabel = computed(() => {
  const [y, m] = props.goLive.split('-').map(Number)
  return `${MONTHS[m]} ${y}`
})
const kpis = computed(() => {
  const t = latest.value?.totals
  if (!t) return []
  return [
    { label: 'Employees', value: t.headcount },
    { label: 'Gross pay', value: peso(t.gross) },
    { label: 'Deductions', value: peso(t.deductions) },
    { label: 'Net pay', value: peso(t.net), strong: true },
  ]
})

function changeYear(e) {
  router.get(route('payroll.workbench.index'), { year: e.target.value }, { preserveState: true })
}

async function start() {
  const ok = await confirmAction({
    title: `Start ${nextLabel.value} payroll?`,
    text: `Creates the payroll period (Fund Cluster ${props.fundCluster}). Nothing is computed until you press Compute.`,
    confirmText: 'Start payroll',
  })
  if (!ok) return
  submit((opts) => router.post(route('payroll.workbench.store'), { year: props.nextMonth.year, month: props.nextMonth.month }, opts))
}
</script>

<template>
  <Head title="Payroll Workbench" />
  <AdminLayout title="Payroll Workbench">
    <div class="space-y-6">
      <AppPageHeader data-help="wb-home-header" title="Payroll Workbench" subtitle="Prepare, check and certify the monthly Plantilla payroll.">
        <template #actions>
          <select v-if="years.length > 1" data-help="wb-year" :value="year" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" aria-label="Year" @change="changeYear">
            <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
          </select>
          <AppButton v-if="canEdit" data-help="wb-start" :loading="isSubmitting" @click="start">
            <PlusIcon class="h-4 w-4" />
            Start {{ nextLabel }} payroll
          </AppButton>
        </template>
      </AppPageHeader>

      <div v-if="kpis.length" data-help="wb-kpis" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div v-for="k in kpis" :key="k.label" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ k.label }}</p>
          <p :class="['mt-1 tabular-nums', k.strong ? 'text-xl font-semibold text-slate-900' : 'text-lg font-medium text-slate-800']">{{ k.value }}</p>
          <p class="mt-0.5 text-xs text-slate-400">{{ MONTHS[latest.month] }} {{ latest.year }}</p>
        </div>
      </div>

      <div v-if="periods.length" data-help="wb-periods" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <Link v-for="p in periods" :key="p.id" :href="route('payroll.workbench.show', p.id)"
          class="group rounded-xl bg-white p-4 ring-1 ring-slate-200/70 transition hover:ring-indigo-300">
          <div class="flex items-start justify-between gap-2">
            <div>
              <p class="text-base font-semibold text-slate-900">{{ MONTHS[p.month] }} {{ p.year }}</p>
              <p class="text-xs text-slate-500">Payroll No. {{ p.payroll_no }}</p>
            </div>
            <div class="flex items-center gap-1.5">
              <AppBadge v-if="p.source === 'import'" color="slate">Imported</AppBadge>
              <AppBadge :color="STATUS[p.status]?.color">{{ STATUS[p.status]?.label ?? p.status }}</AppBadge>
            </div>
          </div>
          <dl v-if="p.totals" class="mt-4 grid grid-cols-3 gap-2 text-sm">
            <div><dt class="text-xs text-slate-400">Employees</dt><dd class="font-medium tabular-nums text-slate-800">{{ p.totals.headcount }}</dd></div>
            <div><dt class="text-xs text-slate-400">Gross</dt><dd class="font-medium tabular-nums text-slate-800">{{ peso(p.totals.gross) }}</dd></div>
            <div><dt class="text-xs text-slate-400">Net</dt><dd class="font-semibold tabular-nums text-slate-900">{{ peso(p.totals.net) }}</dd></div>
          </dl>
          <p v-else class="mt-4 text-sm text-slate-400">Not computed yet.</p>
          <p class="mt-3 inline-flex items-center gap-1 text-xs font-medium text-indigo-600">Open workbench <ArrowRightIcon class="h-3.5 w-3.5 transition group-hover:translate-x-0.5" /></p>
        </Link>
      </div>

      <EmptyState v-else :title="`No payroll for ${year} yet`"
        :subtitle="`The MIS computes payroll from ${goLiveLabel}. Earlier months stay in Accounting's Excel.`" />
    </div>
  </AdminLayout>
</template>
