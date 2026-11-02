<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { DocumentArrowDownIcon, EyeIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ payslips: Object, myLoans: { type: Array, default: () => [] } })

const monthName = (m) => ['','January','February','March','April','May','June','July','August','September','October','November','December'][m] ?? m
const fmt = (n) => Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2 })
</script>

<template>
  <Head title="My Payslips" />
  <AdminLayout title="My Payslips">
    <div class="space-y-6">

      <AppPageHeader title="My Payslips" subtitle="Your payslip history from PSHS-CRC" />

      <section v-if="myLoans.length" class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <h2 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">My loans and deductions</h2>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
          <li v-for="l in myLoans" :key="l.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
            <span class="text-slate-800">{{ l.type }} <span class="text-xs text-slate-400">· {{ l.lender }}</span></span>
            <span class="tabular-nums text-slate-600">₱ {{ fmt(l.monthly_amortization) }} / month · balance {{ l.balance === null ? 'not recorded' : '₱ ' + fmt(l.balance) }}</span>
          </li>
        </ul>
      </section>

      <EmptyState v-if="!payslips.data?.length" title="No payslips yet" />

      <div v-else data-help="payslip-list" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        <div v-for="p in payslips.data" :key="p.id"
             class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-5 flex flex-col gap-3">
          <div>
            <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
              {{ monthName(p.month) }} {{ p.year }}
            </div>
            <div class="text-sm text-slate-500 mt-0.5">
              {{ p.batch?.period_start }} – {{ p.batch?.period_end }}
            </div>
          </div>

          <div class="grid grid-cols-2 gap-2 text-sm">
            <div>
              <div class="text-xs text-slate-400">Basic Salary</div>
              <div class="font-medium text-slate-700">₱ {{ fmt(p.basic_salary) }}</div>
            </div>
            <div>
              <div class="text-xs text-slate-400">Net Pay</div>
              <div class="font-semibold text-success-700">₱ {{ fmt(p.net_pay) }}</div>
            </div>
          </div>

          <AppBadge v-if="p.bonus_uploaded_at" color="indigo">Bonus/SALA included</AppBadge>

          <div class="flex gap-2 pt-1 border-t border-slate-100">
            <AppButton as="link" :href="route('payroll.my-payslips.show', p.id)" variant="secondary" size="sm" block>
              <EyeIcon class="w-3.5 h-3.5" /> View
            </AppButton>
            <AppButton as="a" :href="route('payroll.my-payslips.pdf', p.id)" target="_blank" size="sm" block>
              <DocumentArrowDownIcon class="w-3.5 h-3.5" /> PDF
            </AppButton>
          </div>
        </div>
      </div>

      <PaginationControl
        v-if="payslips.data?.length"
        data-help="payslip-pages"
        :links="payslips.links"
        :current-page="payslips.current_page"
        :total-pages="payslips.last_page"
        :total="payslips.total" :per-page="payslips.per_page" :from="payslips.from" :to="payslips.to" :page-sizes="[10, 15, 25, 50, 100]"
      />

    </div>
  </AdminLayout>
</template>
