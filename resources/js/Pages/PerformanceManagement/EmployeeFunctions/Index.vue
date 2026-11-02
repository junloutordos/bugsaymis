<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import SearchInput from '@/Components/SearchInput.vue'
import CatalogTab from './CatalogTab.vue'
import { PencilSquareIcon } from '@heroicons/vue/24/outline'
import { TH, TD, TR, TD_END } from '@/Composables/useTableClasses.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  employees: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  filterOptions: { type: Object, default: () => ({ offices: [], divisions: [], categories: [] }) },
  canManageCatalogue: Boolean,
  canUseCatalogue: Boolean,
  catalogue: { type: Array, default: () => [] },
  planOptions: { type: Array, default: () => [] },
  positionOptions: { type: Array, default: () => [] },
})

const tab = ref('employees')

const PER_PAGE = ref(15)
const currentPage = ref(1)
const search = ref('')
const office = ref(props.filters.office_id ?? '')
const division = ref(props.filters.division_id ?? '')
const category = ref(props.filters.emp_category ?? '')
const noFunctions = ref(!!props.filters.no_functions)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.employees
  return props.employees.filter(e =>
    `${e.name} ${e.position ?? ''} ${e.office ?? ''}`.toLowerCase().includes(q))
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE.value
  return filtered.value.slice(start, start + PER_PAGE.value)
})
watch(search, () => { currentPage.value = 1 })

function applyFilters() {
  const query = {}
  if (office.value) query.office_id = office.value
  if (division.value) query.division_id = division.value
  if (category.value) query.emp_category = category.value
  if (noFunctions.value) query.no_functions = 1
  router.get(route('pm-employee-functions.index'), query, { preserveState: true, preserveScroll: true, replace: true })
}

const weightState = (e) => {
  if (e.core_count === 0) return { label: 'No core', tone: 'slate' }
  return Math.abs(e.core_weight - 100) < 0.005
    ? { label: '100%', tone: 'green' }
    : { label: `${e.core_weight}%`, tone: 'amber' }
}

const inputClass = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
</script>

<template>
  <Head title="Employee Functions" />
  <AdminLayout title="Employee Functions">
    <AppPageHeader
      title="Employee Functions"
      subtitle="Core and Support Functions that feed each employee's IPCR." />

    <div v-if="canUseCatalogue" class="flex gap-1 mb-4 border-b border-slate-200">
      <button type="button" class="px-4 py-2 text-sm font-medium -mb-px border-b-2"
              :class="tab === 'employees' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500 hover:text-slate-700'"
              @click="tab = 'employees'">Employees</button>
      <button type="button" data-help="pmef-catalogue-tab" class="px-4 py-2 text-sm font-medium -mb-px border-b-2"
              :class="tab === 'catalogue' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500 hover:text-slate-700'"
              @click="tab = 'catalogue'">Non-Teaching catalogue</button>
    </div>

    <AppCard v-if="tab === 'catalogue' && canUseCatalogue">
      <CatalogTab :catalogue="catalogue" :can-manage="canManageCatalogue" :filter-options="filterOptions"
                  :plan-options="planOptions" :position-options="positionOptions" />
    </AppCard>

    <AppCard v-else>
      <div class="flex flex-wrap items-end gap-3 mb-4" data-help="pmef-scope-filter">
        <SearchInput v-model="search" placeholder="Search name, position or office…" class="sm:max-w-xs" />
        <div class="w-full sm:w-44">
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Office</label>
          <select v-model="office" :class="inputClass" @change="applyFilters">
            <option value="">All offices</option>
            <option v-for="o in filterOptions.offices" :key="o.id" :value="o.id">{{ o.name }}</option>
          </select>
        </div>
        <div class="w-full sm:w-44">
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Division</label>
          <select v-model="division" :class="inputClass" @change="applyFilters">
            <option value="">All divisions</option>
            <option v-for="d in filterOptions.divisions" :key="d.id" :value="d.id">{{ d.name }}</option>
          </select>
        </div>
        <div class="w-full sm:w-48">
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Category</label>
          <select v-model="category" :class="inputClass" @change="applyFilters">
            <option value="">All categories</option>
            <option v-for="c in filterOptions.categories" :key="c" :value="c">{{ c }}</option>
          </select>
        </div>
        <label class="flex items-center gap-2 text-sm text-slate-600 pb-2">
          <input v-model="noFunctions" type="checkbox" class="rounded border-slate-300" @change="applyFilters" />
          No functions yet
        </label>
      </div>

      <div class="overflow-x-auto">
        <table v-stack-table class="w-full">
          <thead>
            <tr>
              <th :class="TH">Employee</th>
              <th :class="TH">Office / Division</th>
              <th :class="TH">Core</th>
              <th :class="TH">Support</th>
              <th :class="TH"><span data-help="pmef-weight-badge">Core weight</span></th>
              <th :class="TH"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="e in displayed" :key="e.id" :class="TR">
              <td :class="TD">
                {{ e.name }}
                <div v-if="e.position" class="text-xs text-slate-400 mt-0.5">{{ e.position }}</div>
              </td>
              <td :class="TD">
                {{ e.office ?? '—' }}
                <div v-if="e.division" class="text-xs text-slate-400 mt-0.5">{{ e.division }}</div>
              </td>
              <td :class="TD">{{ e.core_count }}</td>
              <td :class="TD">{{ e.support_count }}</td>
              <td :class="TD"><AppBadge :color="weightState(e).tone">{{ weightState(e).label }}</AppBadge></td>
              <td :class="TD_END">
                <AppActionCell>
                  <AppIconButton intent="manage" :href="route('pm-employee-functions.show', e.id)" />
                </AppActionCell>
              </td>
            </tr>
            <tr v-if="!displayed.length">
              <td :class="TD" colspan="6">No employees match.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <PaginationControl
        class="mt-4"
        :current-page="currentPage"
        :total-pages="totalPages"
        :total="filtered.length"
        @prev="currentPage--"
        @next="currentPage++"
        @page="currentPage = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1" />
    </AppCard>
  </AdminLayout>
</template>
