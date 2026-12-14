<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import { input, label, day } from './Components/format'

const props = defineProps({ rows: Array, total: Number, from: String, to: String })

const from = ref(props.from)
const to = ref(props.to)
const show = () => router.get(route('request-center.collections.index'), { from: from.value, to: to.value }, { preserveState: true })
const money = (v) => Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
</script>

<template>
  <Head title="Collections" />
  <AdminLayout title="Collections">
    <AppPageHeader title="Collections" subtitle="Orders of payment and the official receipts recorded for them">
      <template #actions><span data-help="rc-collections-export"><AppButton as="a" variant="secondary" :href="route('request-center.collections.export', { from, to })">Export to Excel</AppButton></span></template>
    </AppPageHeader>

    <div data-help="rc-collections-range" class="mb-3 flex flex-wrap items-end gap-3">
      <label><span :class="label">From</span><input v-model="from" type="date" :class="input" /></label>
      <label><span :class="label">To</span><input v-model="to" type="date" :class="input" /></label>
      <AppButton @click="show">Show</AppButton>
      <p data-help="rc-collections-total" class="ml-auto text-sm text-slate-600">Receipted: <strong class="text-slate-900">₱{{ money(total) }}</strong></p>
    </div>

    <div data-help="rc-collections-list" class="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
      <table class="w-full min-w-[44rem] text-sm">
        <thead class="text-left text-xs font-semibold text-slate-500">
          <tr><th class="p-3">Order</th><th class="p-3">Request</th><th class="p-3">Payer</th><th class="p-3 text-right">Due</th><th class="p-3 text-right">Paid</th><th class="p-3">Official receipt</th><th class="p-3">Cashier</th></tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.number" class="border-t border-slate-100">
            <td class="p-3 font-semibold tabular-nums">{{ r.number }}</td>
            <td class="p-3 tabular-nums">{{ r.request }}</td>
            <td class="p-3">{{ r.payer }}</td>
            <td class="p-3 text-right tabular-nums">{{ money(r.amount) }}</td>
            <td class="p-3 text-right tabular-nums">{{ r.paid === null ? '—' : money(r.paid) }}</td>
            <td class="p-3">{{ r.or_number ? `${r.or_number}, ${day(r.or_date)}` : 'Not yet paid' }}</td>
            <td class="p-3">{{ r.cashier ?? '—' }}</td>
          </tr>
          <tr v-if="!rows.length"><td colspan="7" class="p-8 text-center text-slate-500">No orders of payment in these dates.</td></tr>
        </tbody>
      </table>
    </div>
  </AdminLayout>
</template>
