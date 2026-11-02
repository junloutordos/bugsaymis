<script setup>
import { Head, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({ defaultYear: Number, defaultMonth: Number })

const year = ref(props.defaultYear)
const month = ref(props.defaultMonth)
const result = ref(null)
const busy = ref(false)
const error = ref('')
const peso = (v) => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

async function run(dry) {
  busy.value = true
  error.value = ''
  try {
    result.value = (await axios.post(route('payroll.loans.import'), { year: year.value, month: month.value, dry_run: dry })).data
    if (!dry) router.visit(route('payroll.loans.index'))
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not read that month.'
  } finally {
    busy.value = false
  }
}

async function apply() {
  if (await confirmAction({ title: 'Create these loans?', text: `${result.value.would_create} loan(s) will be recorded with the balance unknown.`, confirmText: 'Create loans' })) run(false)
}
</script>

<template>
  <Head title="Import loans" />
  <AdminLayout title="Loans & Deductions">
    <div class="space-y-5">
      <AppPageHeader title="Import loans from a payroll upload" subtitle="Reads the loan columns of a month's uploaded payroll. Balances start as not recorded; Accounting fills them in afterwards."
        :breadcrumb="[{ label: 'Loans & Deductions', href: route('payroll.loans.index') }, { label: 'Import' }]" />
      <div class="grid max-w-md grid-cols-2 gap-3 rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
        <AppInput v-model="year" label="Year" type="number" />
        <AppInput v-model="month" label="Month (1–12)" type="number" />
        <div class="col-span-2"><AppButton :loading="busy" @click="run(true)">Preview</AppButton></div>
      </div>
      <p v-if="error" class="text-sm text-danger-600">{{ error }}</p>
      <div v-if="result" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
        <p class="text-sm text-slate-700"><strong>{{ result.would_create }}</strong> loan(s) would be created; <strong>{{ result.skipped }}</strong> already recorded.</p>
        <ul v-if="result.rows.length" class="mt-3 max-h-72 divide-y divide-slate-100 overflow-y-auto text-sm">
          <li v-for="(r, i) in result.rows" :key="i" class="flex items-center justify-between gap-2 py-1.5"><span class="truncate">{{ r.name }} · {{ r.component }}</span><span class="tabular-nums text-slate-600">{{ peso(r.amount) }}</span></li>
        </ul>
        <AppButton v-if="result.would_create" class="mt-3" :loading="busy" @click="apply">Create {{ result.would_create }} loan(s)</AppButton>
      </div>
    </div>
  </AdminLayout>
</template>
