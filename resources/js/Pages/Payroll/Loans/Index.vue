<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import SearchInput from '@/Components/SearchInput.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { useSubmit } from '@/Composables/useSubmit'
import { TH, TH_END, TD, TD_END, TR } from '@/Composables/useTableClasses.js'
import { PlusIcon, ArrowUpTrayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ loans: Object, components: Array, lenders: Array, filters: Object })

const { isSubmitting, submit } = useSubmit()
const errors = computed(() => usePage().props.errors ?? {})
const flash = computed(() => usePage().props.flash ?? {})
const search = ref(props.filters.q ?? '')

const LENDER = { GSIS: 'GSIS', PAGIBIG: 'Pag-IBIG', LANDBANK: 'Landbank', COOP: 'Cooperative', OTHER: 'Other' }
const STATUS = { active: ['Active', 'green'], paused: ['Paused', 'amber'], completed: ['Completed', 'slate'], cancelled: ['Cancelled', 'slate'] }
const peso = (v) => (v === null || v === undefined ? '—' : '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const month = (d) => (d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'short' }) : '—')

function go(extra = {}) {
  router.get(route('payroll.loans.index'), { ...props.filters, q: search.value || undefined, ending: props.filters.ending ? 1 : undefined, ...extra }, { preserveState: true, replace: true })
}

// ── add loan ────────────────────────────────────────────────────────────────
const adding = ref(false)
const empQuery = ref('')
const empResults = ref([])
const empChosen = ref(null)
const blank = () => ({ component_id: '', lender: 'GSIS', monthly_amortization: '', term_months: '', start_period: new Date().toISOString().slice(0, 8) + '01', opening_balance: '', reference_no: '', notes: '' })
const form = ref(blank())

function open() { adding.value = true; empQuery.value = ''; empResults.value = []; empChosen.value = null; form.value = blank() }

let timer
function lookup() {
  clearTimeout(timer)
  timer = setTimeout(async () => {
    if (empQuery.value.trim().length < 2) { empResults.value = []; return }
    empResults.value = (await axios.get(route('payroll.loans.lookup'), { params: { q: empQuery.value } })).data
  }, 250)
}

function onType() {
  const c = props.components.find((x) => x.id === Number(form.value.component_id))
  if (!c) return
  form.value.lender = c.group === 'GSIS loans' ? 'GSIS' : c.group === 'Pag-IBIG' ? 'PAGIBIG' : c.code === 'COOP' ? 'COOP' : c.code === 'LANDBANK' ? 'LANDBANK' : 'OTHER'
}

function save() {
  submit((opts) => router.post(route('payroll.loans.store'), { ...form.value, user_id: empChosen.value?.id }, { ...opts, preserveScroll: true, onSuccess: () => { adding.value = false } }))
}
</script>

<template>
  <Head title="Loans & Deductions" />
  <AdminLayout title="Loans & Deductions">
    <div class="space-y-5">
      <AppPageHeader data-help="loans-header" title="Loans & Deductions" subtitle="Every employee loan and recurring deduction. Payroll takes the monthly amount from here.">
        <template #actions>
          <AppButton as="link" :href="route('payroll.loans.import.form')" variant="secondary"><ArrowUpTrayIcon class="h-4 w-4" /> Import from payroll</AppButton>
          <AppButton data-help="loans-add" @click="open"><PlusIcon class="h-4 w-4" /> Add loan</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="flash.success" class="rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ flash.success }}</div>
      <div v-if="flash.error" class="rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600">{{ flash.error }}</div>

      <div class="flex flex-wrap items-center gap-2">
        <button v-for="l in ['', ...lenders]" :key="l" type="button"
          :class="['rounded-full px-3 py-1 text-sm', (filters.lender || '') === l ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:ring-indigo-300']"
          @click="go({ lender: l || undefined })">{{ l ? LENDER[l] : 'All lenders' }}</button>
      </div>
      <div data-help="loans-filters" class="flex flex-col gap-3 sm:flex-row sm:items-center">
        <SearchInput v-model="search" class="sm:!max-w-sm" placeholder="Search employee…" @search="go()" />
        <select :value="filters.status" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" aria-label="Status" @change="go({ status: $event.target.value })">
          <option value="active">Active</option><option value="paused">Paused</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option><option value="all">All statuses</option>
        </select>
        <label class="inline-flex items-center gap-2 text-sm text-slate-600"><input type="checkbox" :checked="filters.ending" class="rounded border-slate-300 text-indigo-600" @change="go({ ending: $event.target.checked ? 1 : undefined })" /> Ending soon</label>
      </div>

      <AppTable data-help="loans-table" :is-empty="!loans.data.length" :skeleton-cols="7">
        <template #head>
          <tr><th :class="TH">Employee</th><th :class="TH">Loan</th><th :class="TH">Ref. no.</th><th :class="TH_END">Monthly</th><th :class="TH_END">Balance</th><th :class="TH">Ends</th><th :class="TH">Status</th></tr>
        </template>
        <tr v-for="l in loans.data" :key="l.id" :class="TR">
          <td :class="TD"><Link :href="route('payroll.loans.employee', l.user.id)" class="font-medium text-slate-900 hover:text-indigo-700">{{ l.user.name }}</Link><div class="text-xs text-slate-500">{{ l.user.position || '—' }}</div></td>
          <td :class="TD">{{ l.type }}<div class="text-xs text-slate-400">{{ LENDER[l.lender] }}</div></td>
          <td :class="TD">{{ l.reference_no || '—' }}</td>
          <td :class="[TD, 'text-right tabular-nums font-medium']">{{ peso(l.monthly_amortization) }}</td>
          <td :class="[TD, 'text-right tabular-nums']">{{ l.balance === null ? 'Not recorded' : peso(l.balance) }}</td>
          <td :class="TD">{{ month(l.end_period) }}</td>
          <td :class="TD"><AppBadge :color="STATUS[l.status][1]">{{ STATUS[l.status][0] }}</AppBadge></td>
        </tr>
        <template #mobileCard>
          <Link v-for="l in loans.data" :key="l.id" :href="route('payroll.loans.employee', l.user.id)" class="block space-y-1 p-4">
            <div class="flex items-start justify-between gap-2"><p class="font-medium text-slate-900">{{ l.user.name }}</p><AppBadge :color="STATUS[l.status][1]">{{ STATUS[l.status][0] }}</AppBadge></div>
            <p class="text-sm text-slate-600">{{ l.type }} · {{ LENDER[l.lender] }}</p>
            <p class="text-sm tabular-nums"><span class="font-semibold">{{ peso(l.monthly_amortization) }}</span> / month · balance {{ l.balance === null ? 'not recorded' : peso(l.balance) }}</p>
          </Link>
        </template>
        <template #empty><EmptyState title="No loans found" subtitle="Add a loan, or import them from the last payroll upload." /></template>
        <template #footer>
          <PaginationControl :links="loans.links" :current-page="loans.current_page" :total-pages="loans.last_page" :total="loans.total" :per-page="loans.per_page" :from="loans.from" :to="loans.to" :page-sizes="[10, 20, 50, 100]" />
        </template>
      </AppTable>
    </div>

    <AppModal :show="adding" title="Add loan" size="lg" @close="adding = false">
      <form class="space-y-4" @submit.prevent="save">
        <div>
          <p class="mb-1 text-sm font-medium text-slate-700">Employee</p>
          <div v-if="empChosen" class="flex items-center justify-between rounded-lg border border-slate-200 px-3 py-2 text-sm"><span>{{ empChosen.name }}</span><button type="button" class="text-xs text-indigo-600" @click="empChosen = null">Change</button></div>
          <template v-else>
            <input v-model="empQuery" type="text" placeholder="Type at least 2 letters…" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" @input="lookup" />
            <ul v-if="empResults.length" class="mt-1 max-h-40 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
              <li v-for="u in empResults" :key="u.id"><button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-indigo-50" @click="empChosen = u">{{ u.name }} <span class="text-xs text-slate-400">{{ u.position }}</span></button></li>
            </ul>
          </template>
          <p v-if="errors.user_id" class="mt-1 text-xs text-danger-600">Choose an employee.</p>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="text-sm"><span class="mb-1 block font-medium text-slate-700">Loan type</span>
            <select v-model="form.component_id" required class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" @change="onType">
              <option value="" disabled>Choose…</option><option v-for="c in components" :key="c.id" :value="c.id">{{ c.label }}</option>
            </select></label>
          <label class="text-sm"><span class="mb-1 block font-medium text-slate-700">Lender</span>
            <select v-model="form.lender" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"><option v-for="l in lenders" :key="l" :value="l">{{ LENDER[l] }}</option></select></label>
          <AppInput v-model="form.monthly_amortization" label="Monthly amount (₱)" type="number" required :error="errors.monthly_amortization" />
          <AppInput v-model="form.start_period" label="First deduction month" type="date" required :error="errors.start_period" />
          <AppInput v-model="form.term_months" label="Term (months)" type="number" :error="errors.term_months" />
          <AppInput v-model="form.opening_balance" label="Balance now (₱, optional)" type="number" :error="errors.opening_balance" />
          <AppInput v-model="form.reference_no" label="Reference no." :error="errors.reference_no" />
        </div>
        <AppTextarea v-model="form.notes" label="Notes" />
        <div class="flex justify-end gap-2"><AppButton type="button" variant="secondary" @click="adding = false">Cancel</AppButton><AppButton type="submit" :loading="isSubmitting" :disabled="!empChosen">Save loan</AppButton></div>
      </form>
    </AppModal>
  </AdminLayout>
</template>
