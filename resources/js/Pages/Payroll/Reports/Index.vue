<script setup>
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { DocumentArrowDownIcon, PrinterIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periods: Array, agencies: Array })
const periodId = ref(props.periods[0]?.id ?? null)
const period = computed(() => props.periods.find((p) => p.id === Number(periodId.value)))
const STATUS = { draft: 'Draft', computed: 'Computed', in_certification: 'In certification', approved: 'Approved', paid: 'Paid', closed: 'Released' }
</script>

<template>
  <Head title="Payroll Reports" />
  <AdminLayout title="Payroll Reports">
    <div class="space-y-5">
      <AppPageHeader data-help="rep-header" title="Payroll reports" subtitle="The payroll form and the schedules Accounting remits to each agency." />
      <EmptyState v-if="!periods.length" title="No payroll yet" subtitle="Reports appear once a payroll period has been started." />
      <template v-else>
        <div class="flex flex-wrap items-center gap-3">
          <select v-model="periodId" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" aria-label="Payroll period">
            <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }} — {{ p.payroll_no }}</option>
          </select>
          <AppBadge v-if="period" color="slate">{{ STATUS[period.status] ?? period.status }}</AppBadge>
        </div>

        <section data-help="rep-form" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
          <h2 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Payroll form</h2>
          <div class="mt-3 flex flex-wrap gap-2">
            <AppButton as="a" :href="route('payroll.workbench.form.pdf', [period.id, { mode: 'signed' }])" target="_blank" variant="secondary" size="sm"><PrinterIcon class="h-4 w-4" /> PDF with e-signatures</AppButton>
            <AppButton as="a" :href="route('payroll.workbench.form.pdf', [period.id, { mode: 'blank' }])" target="_blank" variant="secondary" size="sm"><PrinterIcon class="h-4 w-4" /> PDF blank (wet ink)</AppButton>
            <AppButton as="a" :href="route('payroll.workbench.form.xlsx', period.id)" variant="secondary" size="sm"><DocumentArrowDownIcon class="h-4 w-4" /> Excel</AppButton>
          </div>
        </section>

        <section data-help="rep-remit" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
          <h2 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Remittance schedules</h2>
          <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            <AppButton v-for="a in agencies" :key="a.code" as="a" :href="route('payroll.reports.remittance', [period.id, a.code])" variant="secondary" size="sm" block><DocumentArrowDownIcon class="h-4 w-4" /> {{ a.label }}</AppButton>
          </div>
          <p class="mt-3 text-xs text-slate-500">Each schedule lists every employee with an amount for that agency, with their GSIS, Pag-IBIG, PhilHealth or TIN number where recorded.</p>
        </section>
      </template>
    </div>
  </AdminLayout>
</template>
