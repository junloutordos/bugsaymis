<script setup>
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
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

const props = defineProps({
  employees: Object,
  filters: { type: Object, default: () => ({ q: '' }) },
})

const { isSubmitting, submit } = useSubmit()
const errors = computed(() => usePage().props.errors ?? {})
const search = ref(props.filters?.q ?? '')

const SOURCE = {
  salary_basis: { label: 'Salary basis', color: 'indigo' },
  profile: { label: 'Employee profile', color: 'blue' },
  payroll_upload: { label: 'Last payroll upload', color: 'slate' },
  none: { label: 'No salary on file', color: 'red' },
}

const peso = (v) => (v === null || v === undefined ? '—' : '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

function doSearch() {
  router.get(route('payroll.salary-basis.index'), { q: search.value || undefined }, { preserveState: true, replace: true })
}

const editing = ref(null)
const form = ref({ monthly_rate: '', effective_from: '', salary_grade: '', salary_step: '', reason: '' })

function open(emp) {
  editing.value = emp
  form.value = { monthly_rate: emp.monthly_rate ?? '', effective_from: new Date().toISOString().slice(0, 10).slice(0, 8) + '01', salary_grade: '', salary_step: '', reason: '' }
}

function save() {
  submit((opts) => router.post(route('payroll.salary-basis.store'), {
    user_id: editing.value.id,
    monthly_rate: form.value.monthly_rate,
    effective_from: form.value.effective_from,
    salary_grade: form.value.salary_grade || null,
    salary_step: form.value.salary_step || null,
    reason: form.value.reason,
  }, { ...opts, preserveScroll: true, onSuccess: () => { editing.value = null } }))
}
</script>

<template>
  <Head title="Salary Basis" />
  <AdminLayout title="Salary Basis">
    <div class="space-y-5">
      <AppPageHeader data-help="sb-header" title="Salary Basis" subtitle="The monthly rate payroll and Lates & Undertime use for each Plantilla employee. A new rate applies from its effective date." />

      <div data-help="sb-search" class="flex flex-col gap-3 sm:flex-row sm:items-center">
        <SearchInput v-model="search" class="sm:!max-w-md" placeholder="Search employee name…" @search="doSearch" />
      </div>

      <AppTable data-help="sb-table" :is-empty="!employees.data.length" :skeleton-cols="5">
        <template #head>
          <tr>
            <th :class="TH">Employee</th>
            <th :class="TH">Category</th>
            <th :class="TH_END">Monthly rate</th>
            <th :class="TH">Source</th>
            <th :class="TH_END" />
          </tr>
        </template>

        <tr v-for="e in employees.data" :key="e.id" :class="TR">
          <td :class="TD">
            <div class="font-medium text-slate-900">{{ e.name }}</div>
            <div class="text-xs text-slate-500">{{ e.position || '—' }}</div>
          </td>
          <td :class="TD">{{ e.category }}</td>
          <td :class="[TD, 'text-right font-medium tabular-nums text-slate-900']">{{ peso(e.monthly_rate) }}</td>
          <td :class="TD">
            <AppBadge :color="SOURCE[e.source]?.color">{{ SOURCE[e.source]?.label }}</AppBadge>
            <span v-if="e.ref" class="ml-2 text-xs text-slate-400">{{ e.ref }}</span>
          </td>
          <td :class="TD_END"><AppButton size="sm" variant="secondary" @click="open(e)">Set rate</AppButton></td>
        </tr>

        <template #mobileCard>
          <div v-for="e in employees.data" :key="e.id" class="space-y-2 p-4">
            <div class="flex items-start justify-between gap-2">
              <div>
                <p class="font-medium text-slate-900">{{ e.name }}</p>
                <p class="text-xs text-slate-500">{{ e.position || e.category }}</p>
              </div>
              <AppBadge :color="SOURCE[e.source]?.color">{{ SOURCE[e.source]?.label }}</AppBadge>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-sm font-semibold tabular-nums text-slate-900">{{ peso(e.monthly_rate) }}</span>
              <AppButton size="sm" variant="secondary" @click="open(e)">Set rate</AppButton>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState title="No employees found" subtitle="Plantilla employees appear here. Seed rates from the last payroll upload with the payroll:seed-salary-basis command." />
        </template>

        <template #footer>
          <PaginationControl :links="employees.links" :current-page="employees.current_page" :total-pages="employees.last_page" :total="employees.total" :per-page="employees.per_page" :from="employees.from" :to="employees.to" :page-sizes="[10, 20, 50, 100]" />
        </template>
      </AppTable>
    </div>

    <AppModal :show="!!editing" :title="editing ? `Set rate — ${editing.name}` : ''" size="md" @close="editing = null">
      <form v-if="editing" class="space-y-4" @submit.prevent="save">
        <div class="grid grid-cols-2 gap-3">
          <AppInput v-model="form.monthly_rate" label="Monthly rate (₱)" type="number" required :error="errors.monthly_rate" />
          <AppInput v-model="form.effective_from" label="Effective from" type="date" required :error="errors.effective_from" />
          <AppInput v-model="form.salary_grade" label="Salary grade" type="number" :error="errors.salary_grade" />
          <AppInput v-model="form.salary_step" label="Step" type="number" :error="errors.salary_step" />
        </div>
        <AppTextarea v-model="form.reason" label="Reason" required :error="errors.reason" placeholder="e.g. Step increment per office order no. …" />
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" type="button" @click="editing = null">Cancel</AppButton>
          <AppButton type="submit" :loading="isSubmitting">Save rate</AppButton>
        </div>
      </form>
    </AppModal>
  </AdminLayout>
</template>
