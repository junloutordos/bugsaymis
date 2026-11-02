<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { useSubmit } from '@/Composables/useSubmit'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({ employee: Object, loans: Array, components: Array, lenders: Array })

const { isSubmitting, submit } = useSubmit()
const errors = computed(() => usePage().props.errors ?? {})
const flash = computed(() => usePage().props.flash ?? {})

const LENDER = { GSIS: 'GSIS', PAGIBIG: 'Pag-IBIG', LANDBANK: 'Landbank', COOP: 'Cooperative', OTHER: 'Other' }
const STATUS = { active: ['Active', 'green'], paused: ['Paused', 'amber'], completed: ['Completed', 'slate'], cancelled: ['Cancelled', 'slate'] }
const MONTHS = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
const peso = (v) => (v === null || v === undefined ? '—' : '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const month = (d) => (d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'long' }) : '—')

// One reason dialog serves pause / resume / cancel / adjust / edit.
const dialog = ref(null) // { loan, kind }
const reason = ref('')
const amount = ref('')
const edit = ref({ monthly_amortization: '', balance: '', end_period: '', reference_no: '' })

const TITLES = { pause: 'Pause this loan', resume: 'Resume this loan', cancel: 'Cancel this loan', adjust: 'Adjust the balance', edit: 'Edit this loan' }

function openDialog(loan, kind) {
  dialog.value = { loan, kind }
  reason.value = ''
  amount.value = ''
  edit.value = { monthly_amortization: loan.monthly_amortization, balance: loan.balance ?? '', end_period: loan.end_period ?? '', reference_no: loan.reference_no ?? '' }
}

async function send() {
  const { loan, kind } = dialog.value
  if (kind === 'cancel' && !(await confirmAction({ title: 'Cancel this loan?', text: 'Payroll stops deducting it. The history is kept.', confirmText: 'Cancel loan' }))) return
  const opts = { preserveScroll: true, onSuccess: () => { dialog.value = null } }
  submit((o) => {
    const merged = { ...o, ...opts }
    if (kind === 'edit') return router.patch(route('payroll.loans.update', loan.id), { ...edit.value, balance: edit.value.balance === '' ? null : edit.value.balance, end_period: edit.value.end_period || null, reason: reason.value }, merged)
    if (kind === 'adjust') return router.post(route('payroll.loans.adjust', loan.id), { amount: amount.value, reason: reason.value }, merged)
    return router.post(route(`payroll.loans.${kind}`, loan.id), { reason: reason.value }, merged)
  })
}
</script>

<template>
  <Head :title="`Loans — ${employee.name}`" />
  <AdminLayout title="Loans & Deductions">
    <div class="space-y-5">
      <AppPageHeader :title="employee.name" :subtitle="`${employee.position || ''} · loans and deductions`" :breadcrumb="[{ label: 'Loans & Deductions', href: route('payroll.loans.index') }, { label: employee.name }]" />
      <div v-if="flash.success" class="rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ flash.success }}</div>
      <div v-if="flash.error" class="rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600">{{ flash.error }}</div>

      <EmptyState v-if="!loans.length" title="No loans recorded" subtitle="Add one from the Loans & Deductions page." />

      <div v-for="l in loans" :key="l.id" class="rounded-xl bg-white p-5 ring-1 ring-slate-200/70">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <p class="text-base font-semibold text-slate-900">{{ l.type }}</p>
            <p class="text-xs text-slate-500">{{ LENDER[l.lender] }}<span v-if="l.reference_no"> · Ref. {{ l.reference_no }}</span></p>
          </div>
          <AppBadge :color="STATUS[l.status][1]">{{ STATUS[l.status][0] }}</AppBadge>
        </div>
        <dl class="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
          <div><dt class="text-xs text-slate-400">Monthly</dt><dd class="font-semibold tabular-nums">{{ peso(l.monthly_amortization) }}</dd></div>
          <div><dt class="text-xs text-slate-400">Balance</dt><dd class="tabular-nums">{{ l.balance === null ? 'Not recorded' : peso(l.balance) }}</dd></div>
          <div><dt class="text-xs text-slate-400">Starts</dt><dd>{{ month(l.start_period) }}</dd></div>
          <div><dt class="text-xs text-slate-400">Ends</dt><dd>{{ month(l.end_period) }}</dd></div>
        </dl>
        <p v-if="l.notes" class="mt-2 text-xs text-slate-500">{{ l.notes }}</p>

        <div class="mt-3 flex flex-wrap gap-2">
          <AppButton v-if="['active', 'paused'].includes(l.status)" size="sm" variant="secondary" @click="openDialog(l, 'edit')">Edit</AppButton>
          <AppButton v-if="l.status === 'active'" size="sm" variant="secondary" @click="openDialog(l, 'pause')">Pause</AppButton>
          <AppButton v-if="l.status === 'paused'" size="sm" variant="secondary" @click="openDialog(l, 'resume')">Resume</AppButton>
          <AppButton v-if="['active', 'paused'].includes(l.status)" size="sm" variant="secondary" @click="openDialog(l, 'adjust')">Adjust balance</AppButton>
          <AppButton v-if="['active', 'paused'].includes(l.status)" size="sm" variant="danger" @click="openDialog(l, 'cancel')">Cancel loan</AppButton>
        </div>

        <table v-if="l.entries.length" class="mt-4 w-full text-xs">
          <thead><tr class="text-left text-slate-400"><th class="py-1 font-medium">Month</th><th class="py-1 text-right font-medium">Amount</th><th class="py-1 text-right font-medium">Balance after</th><th class="py-1 pl-3 font-medium">Source</th></tr></thead>
          <tbody>
            <tr v-for="e in l.entries" :key="e.id" class="border-t border-slate-100">
              <td class="py-1">{{ MONTHS[e.month] }} {{ e.year }}</td><td class="py-1 text-right tabular-nums">{{ peso(e.amount) }}</td>
              <td class="py-1 text-right tabular-nums">{{ e.balance_after === null ? '—' : peso(e.balance_after) }}</td>
              <td class="py-1 pl-3 text-slate-500">{{ e.source === 'adjustment' ? `Adjustment — ${e.reason}` : 'Payroll' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <AppModal :show="!!dialog" :title="dialog ? TITLES[dialog.kind] : ''" size="md" @close="dialog = null">
      <form v-if="dialog" class="space-y-3" @submit.prevent="send">
        <template v-if="dialog.kind === 'edit'">
          <AppInput v-model="edit.monthly_amortization" label="Monthly amount (₱)" type="number" :error="errors.monthly_amortization" />
          <AppInput v-model="edit.balance" label="Balance (₱) — leave empty if unknown" type="number" />
          <AppInput v-model="edit.end_period" label="Last deduction month" type="date" />
          <AppInput v-model="edit.reference_no" label="Reference no." />
        </template>
        <AppInput v-if="dialog.kind === 'adjust'" v-model="amount" label="Amount paid (₱) — lowers the balance" type="number" required :error="errors.amount" />
        <AppTextarea v-model="reason" label="Reason" required :error="errors.reason" />
        <div class="flex justify-end gap-2"><AppButton type="button" variant="secondary" @click="dialog = null">Close</AppButton><AppButton type="submit" :loading="isSubmitting" :disabled="reason.trim().length < 3">Save</AppButton></div>
      </form>
    </AppModal>
  </AdminLayout>
</template>
