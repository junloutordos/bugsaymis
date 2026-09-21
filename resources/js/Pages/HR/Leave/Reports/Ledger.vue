<script setup>
import { computed, reactive, ref, watch, onBeforeUnmount } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTable from '@/Components/AppTable.vue'
import AppTabs from '@/Components/AppTabs.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import TransactionTable from '@/Components/LeaveLedger/TransactionTable.vue'
import { useCountUp } from '@/Composables/useCountUp.js'
import { TH, TH_END, TD } from '@/Composables/useTableClasses'
import {
  balanceStateMeta, balanceTextClass, cleanParams, fmtDate, fmtDays, initials, txTypeChipClass,
} from '@/Composables/useLeaveLedger.js'
import {
  ArrowDownIcon, ArrowRightIcon, ArrowUpIcon, ExclamationTriangleIcon, FunnelIcon,
  MagnifyingGlassIcon, UserMinusIcon, UsersIcon, XMarkIcon, ArrowPathIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  tab:          { type: String, default: 'employees' },
  year:         Number,
  filters:      Object,
  employees:    { type: Object, default: null },
  kpis:         { type: Object, default: null },
  transactions: { type: Object, default: null },
  summary:      { type: Array, default: () => [] },
  leaveTypes:   { type: Array, default: () => [] },
  divisions:    { type: Array, default: () => [] },
  offices:      { type: Array, default: () => [] },
  categories:   { type: Array, default: () => [] },
  txTypes:      { type: Array, default: () => [] },
  years:        { type: Array, default: () => [] },
  lowThreshold: { type: Number, default: 5 },
})

const ROUTE = 'hr.reports.leave-credits.ledger'

// ── Filter state ─────────────────────────────────────────────────────────────
// Local copy of the server-echoed filters; Apply pushes it to the URL.
const f = reactive({ ...props.filters })
const loading = ref(false)
const searchEl = ref(null)

const buildParams = (tab, extra = {}) => {
  const common = { tab: tab === 'employees' ? undefined : tab, q: f.q, year: f.year, leave_type_id: f.leave_type_id }
  const scoped = tab === 'employees'
    ? {
        emp_category: f.emp_category, division_id: f.division_id, office_id: f.office_id,
        balance_status: f.balance_status, include_inactive: f.include_inactive ? 1 : undefined,
        sort: f.sort !== 'name' || f.dir !== 'asc' ? f.sort : undefined,
        dir:  f.sort !== 'name' || f.dir !== 'asc' ? f.dir : undefined,
      }
    : { type: f.type, date_from: f.date_from, date_to: f.date_to }

  return cleanParams({ ...common, ...scoped, ...extra })
}

const visit = (extra = {}, tab = props.tab) => {
  loading.value = true
  const keys = tab === 'employees' ? ['employees', 'kpis'] : ['transactions', 'summary']
  router.get(route(ROUTE), buildParams(tab, extra), {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    only: ['tab', 'year', 'filters', ...keys],
    onFinish: () => { loading.value = false },
  })
}

const apply = () => visit()
const goToPage = (page) => visit({ page })

const resetFilters = () => {
  Object.assign(f, {
    q: '', leave_type_id: '', emp_category: '', division_id: '', office_id: '', balance_status: '',
    include_inactive: false, type: '', date_from: '', date_to: '', sort: 'name', dir: 'asc',
  })
  visit()
}

const switchTab = (tab) => {
  if (tab !== props.tab) visit({}, tab)
}

const changeYear = (y) => {
  f.year = Number(y)
  visit()
}

// Search: apply after a short pause, or immediately on Enter.
let searchTimer = null
watch(() => f.q, (value) => {
  if (value === props.filters.q) return
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { if (f.q !== props.filters.q) apply() }, 350)
})
const applyNow = () => { clearTimeout(searchTimer); apply() }
onBeforeUnmount(() => clearTimeout(searchTimer))

// Keep the form in step with the URL (back/forward, chip removal) without
// clobbering a query the user is still typing.
watch(() => props.filters, (server) => {
  const typing = document.activeElement === searchEl.value
  Object.assign(f, server, typing ? { q: f.q } : {})
}, { deep: true })

// ── Sorting ──────────────────────────────────────────────────────────────────
const toggleSort = (col) => {
  f.dir  = props.filters.sort === col && props.filters.dir === 'asc' ? 'desc' : 'asc'
  f.sort = col
  visit({ page: undefined })
}
const sortIcon = (col) => props.filters.sort !== col ? null : (props.filters.dir === 'desc' ? ArrowDownIcon : ArrowUpIcon)

// ── Cascading selects ────────────────────────────────────────────────────────
const officeOptions = computed(() => f.division_id
  ? props.offices.filter((o) => String(o.division_id) === String(f.division_id))
  : props.offices)

watch(() => f.division_id, () => {
  if (f.office_id && !officeOptions.value.some((o) => String(o.id) === String(f.office_id))) f.office_id = ''
})

// ── Active filter chips ──────────────────────────────────────────────────────
const nameOf = (list, id, key = 'name') => list.find((x) => String(x.id) === String(id))?.[key] ?? id
const STATUS_LABEL = { low: 'Low balance', zero: 'Depleted', none: 'No record' }

const chips = computed(() => {
  const s = props.filters
  const out = []
  if (s.q)             out.push({ key: 'q', label: `Search: “${s.q}”` })
  if (s.leave_type_id) out.push({ key: 'leave_type_id', label: `Leave: ${nameOf(props.leaveTypes, s.leave_type_id, 'code')}` })
  if (props.tab === 'employees') {
    if (s.emp_category)   out.push({ key: 'emp_category', label: s.emp_category === '__none' ? 'No category' : s.emp_category })
    if (s.division_id)    out.push({ key: 'division_id', label: `Division: ${nameOf(props.divisions, s.division_id, 'acronym')}` })
    if (s.office_id)      out.push({ key: 'office_id', label: `Office: ${nameOf(props.offices, s.office_id)}` })
    if (s.balance_status) out.push({ key: 'balance_status', label: STATUS_LABEL[s.balance_status] })
    if (s.include_inactive) out.push({ key: 'include_inactive', label: 'Incl. inactive' })
  } else {
    if (s.type)      out.push({ key: 'type', label: `Type: ${s.type}` })
    if (s.date_from) out.push({ key: 'date_from', label: `From ${fmtDate(s.date_from)}` })
    if (s.date_to)   out.push({ key: 'date_to', label: `To ${fmtDate(s.date_to)}` })
  }
  return out
})

const removeChip = (key) => {
  f[key] = key === 'include_inactive' ? false : ''
  visit({ page: undefined })
}

// ── Hero KPIs ────────────────────────────────────────────────────────────────
const kpiTiles = computed(() => {
  const k = props.kpis ?? {}
  return [
    { key: 'employees',  label: 'Employees',        value: k.employees ?? 0,  fmt: (v) => Math.round(v).toLocaleString('en-PH'), icon: UsersIcon },
    { key: 'vl',         label: 'Total VL balance', value: k.vl_total ?? 0,   fmt: fmtDays, caption: 'days' },
    { key: 'sl',         label: 'Total SL balance', value: k.sl_total ?? 0,   fmt: fmtDays, caption: 'days' },
    { key: 'used',       label: `Used in ${props.year}`, value: k.used_total ?? 0, fmt: fmtDays, caption: 'days' },
    { key: 'low',        label: 'Low or depleted',  value: k.low ?? 0,        fmt: (v) => Math.round(v), icon: ExclamationTriangleIcon,
      attention: (k.low ?? 0) > 0, status: 'low', hint: `≤ ${props.lowThreshold} days` },
    { key: 'none',       label: 'No credit record', value: k.none ?? 0,       fmt: (v) => Math.round(v), icon: UserMinusIcon,
      attention: (k.none ?? 0) > 0, status: 'none', hint: 'Excludes teaching and COS staff' },
  ]
})
const { values: kpiValues } = useCountUp(() => kpiTiles.value.map((t) => t.value))

const filterByStatus = (status) => {
  if (!status) return
  f.balance_status = f.balance_status === status ? '' : status
  visit({ page: undefined })
}

// ── Table helpers ────────────────────────────────────────────────────────────
const rows      = computed(() => props.employees?.data ?? [])
const focusType = computed(() => props.leaveTypes.find((t) => String(t.id) === String(props.filters.leave_type_id)))
const showFocus = computed(() => focusType.value && !['VL', 'SL'].includes(focusType.value.code))

const tabs = computed(() => [
  { key: 'employees',    label: 'Employees' },
  { key: 'transactions', label: 'All Transactions' },
])

const summaryChips = computed(() => props.summary ?? [])
const totalTx = computed(() => props.transactions?.total ?? 0)
</script>

<template>
  <Head title="Leave Credit Ledger" />
  <AdminLayout title="Leave Credit Ledger">
    <div class="space-y-5">

      <!-- ── Hero: title, KPIs, filters ─────────────────────────────────────── -->
      <section class="relative overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" aria-hidden="true"></div>

        <div class="flex flex-col gap-3 px-4 pt-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
          <div>
            <h1 class="font-heading text-xl font-semibold leading-tight tracking-tight text-slate-900">Leave Credit Ledger</h1>
            <p class="mt-0.5 text-sm text-slate-500">Every employee’s leave credit standing. Open a Full Ledger to see all of their transactions.</p>
          </div>
          <label class="flex items-center gap-2 text-sm font-medium text-slate-500">
            Year
            <select :value="year" @change="changeYear($event.target.value)"
                    class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25">
              <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
            </select>
          </label>
        </div>

        <!-- KPI strip (employees tab) -->
        <div v-if="tab === 'employees' && kpis" class="grid grid-cols-2 gap-3 px-4 pt-5 sm:px-6 md:grid-cols-3 xl:grid-cols-6">
          <component
            :is="t.status ? 'button' : 'div'"
            v-for="(t, i) in kpiTiles" :key="t.key"
            :type="t.status ? 'button' : undefined"
            :title="t.hint"
            :class="[
              'rounded-xl p-3.5 text-left ring-1 transition',
              t.status ? 'cursor-pointer hover:shadow-sm' : '',
              t.status && f.balance_status === t.status ? 'bg-indigo-50 ring-indigo-300'
                : t.attention ? 'bg-warning-50/60 ring-warning-100' : 'bg-slate-50/70 ring-slate-100',
            ]"
            @click="filterByStatus(t.status)"
          >
            <div class="flex items-center justify-between">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">{{ t.label }}</p>
              <component :is="t.icon" v-if="t.icon" :class="['h-4 w-4', t.attention ? 'text-warning-600' : 'text-slate-300']" />
            </div>
            <p class="mt-1.5 font-heading text-2xl font-semibold tabular-nums text-slate-900">
              {{ t.fmt(kpiValues[i] ?? t.value) }}
              <span v-if="t.caption" class="text-xs font-normal text-slate-400">{{ t.caption }}</span>
            </p>
          </component>
        </div>

        <!-- Tabs -->
        <div class="px-4 pt-4 sm:px-6">
          <AppTabs :tabs="tabs" :model-value="tab" @update:model-value="switchTab" />
        </div>

        <!-- Filters -->
        <form class="space-y-3 px-4 pb-5 pt-4 sm:px-6" @submit.prevent="applyNow">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="sm:col-span-2">
              <label class="mb-1 block text-xs font-medium text-slate-600" for="ledger-search">Search</label>
              <div class="relative">
                <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <input id="ledger-search" ref="searchEl" v-model="f.q" type="search" autocomplete="off"
                       :placeholder="tab === 'employees' ? 'Name, badge ID or position…' : 'Employee, badge ID or remarks…'"
                       class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm hover:border-slate-300 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
              </div>
            </div>

            <AppSelect v-model="f.leave_type_id" label="Leave type" placeholder="All leave types">
              <option v-for="lt in leaveTypes" :key="lt.id" :value="lt.id">{{ lt.code }} — {{ lt.name }}</option>
            </AppSelect>

            <template v-if="tab === 'employees'">
              <AppSelect v-model="f.balance_status" label="Balance status" placeholder="Any status">
                <option value="low">Low (≤ {{ lowThreshold }} days)</option>
                <option value="zero">Depleted (≤ 0)</option>
                <option value="none">No credit record</option>
              </AppSelect>
              <AppSelect v-model="f.emp_category" label="Employee category" placeholder="All categories">
                <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                <option value="__none">No category set</option>
              </AppSelect>
              <AppSelect v-model="f.division_id" label="Division" placeholder="All divisions">
                <option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.acronym || d.division_name }}</option>
              </AppSelect>
              <AppSelect v-model="f.office_id" label="Office" placeholder="All offices">
                <option v-for="o in officeOptions" :key="o.id" :value="o.id">{{ o.name }}</option>
              </AppSelect>
              <label class="flex items-end gap-2 pb-2 text-sm text-slate-600">
                <input v-model="f.include_inactive" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                Include inactive employees
              </label>
            </template>

            <template v-else>
              <AppSelect v-model="f.type" label="Transaction type" placeholder="All types">
                <option v-for="t in txTypes" :key="t" :value="t">{{ t }}</option>
              </AppSelect>
              <div>
                <label class="mb-1 block text-xs font-medium text-slate-600" for="ledger-from">From</label>
                <input id="ledger-from" v-model="f.date_from" type="date"
                       class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm hover:border-slate-300 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
              </div>
              <div>
                <label class="mb-1 block text-xs font-medium text-slate-600" for="ledger-to">To</label>
                <input id="ledger-to" v-model="f.date_to" type="date"
                       class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm hover:border-slate-300 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
              </div>
            </template>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <AppButton type="submit" size="sm" :loading="loading">
              <FunnelIcon class="h-4 w-4" /> Apply filters
            </AppButton>
            <AppButton type="button" size="sm" variant="secondary" :disabled="loading" @click="resetFilters">
              <ArrowPathIcon class="h-4 w-4" /> Reset
            </AppButton>

            <div v-if="chips.length" class="flex flex-wrap items-center gap-1.5 sm:ml-2">
              <span v-for="c in chips" :key="c.key"
                    class="inline-flex items-center gap-1 rounded-full bg-indigo-50 py-1 pl-2.5 pr-1 text-xs font-medium text-indigo-700">
                {{ c.label }}
                <button type="button" class="rounded-full p-0.5 hover:bg-indigo-100" :aria-label="`Remove ${c.label}`" @click="removeChip(c.key)">
                  <XMarkIcon class="h-3.5 w-3.5" />
                </button>
              </span>
            </div>
          </div>
        </form>
      </section>

      <!-- ── Employees tab ──────────────────────────────────────────────────── -->
      <AppCard v-if="tab === 'employees'" :padded="false" title="Employees"
               :subtitle="`${(employees?.total ?? 0).toLocaleString('en-PH')} employee(s) · balances for ${year}`">
        <div :class="['transition-opacity', loading ? 'pointer-events-none opacity-60' : '']">
          <AppTable :loading="loading && !rows.length" :is-empty="!rows.length" :skeleton-cols="8" :card="false">
            <template #head>
              <tr>
                <th :class="TH">
                  <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-600" @click="toggleSort('name')">
                    Employee
                    <component :is="sortIcon('name')" v-if="sortIcon('name')" class="h-3 w-3 text-indigo-600" />
                  </button>
                </th>
                <th :class="TH">Division / Office</th>
                <th :class="TH">
                  <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-600" @click="toggleSort('category')">
                    Category
                    <component :is="sortIcon('category')" v-if="sortIcon('category')" class="h-3 w-3 text-indigo-600" />
                  </button>
                </th>
                <th :class="TH_END">
                  <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-600" @click="toggleSort('vl')">
                    VL
                    <component :is="sortIcon('vl')" v-if="sortIcon('vl')" class="h-3 w-3 text-indigo-600" />
                  </button>
                </th>
                <th :class="TH_END">
                  <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-600" @click="toggleSort('sl')">
                    SL
                    <component :is="sortIcon('sl')" v-if="sortIcon('sl')" class="h-3 w-3 text-indigo-600" />
                  </button>
                </th>
                <th v-if="showFocus" :class="TH_END">{{ focusType.code }}</th>
                <th :class="TH_END">CTO / SC</th>
                <th :class="TH_END">
                  <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-600" @click="toggleSort('used')">
                    Used
                    <component :is="sortIcon('used')" v-if="sortIcon('used')" class="h-3 w-3 text-indigo-600" />
                  </button>
                </th>
                <th :class="TH">
                  <button type="button" class="inline-flex items-center gap-1 uppercase tracking-wider hover:text-slate-600" @click="toggleSort('last_tx')">
                    Last activity
                    <component :is="sortIcon('last_tx')" v-if="sortIcon('last_tx')" class="h-3 w-3 text-indigo-600" />
                  </button>
                </th>
                <th :class="TH_END"><span class="sr-only">Actions</span></th>
              </tr>
            </template>

            <tr v-for="e in rows" :key="e.id" class="transition-colors hover:bg-indigo-50/40">
              <td :class="TD">
                <div class="flex items-center gap-3">
                  <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700 ring-1 ring-indigo-100">{{ initials(e.name) }}</span>
                  <div class="min-w-0">
                    <Link :href="route('hr.leave-credits.ledger', e.id)" class="block truncate text-sm font-medium text-slate-800 hover:text-indigo-700">{{ e.name }}</Link>
                    <p class="truncate text-[11px] text-slate-400">{{ [e.badge_id, e.position].filter(Boolean).join(' · ') || '—' }}</p>
                  </div>
                </div>
              </td>
              <td :class="[TD, 'text-xs text-slate-500']">
                <p class="text-slate-700">{{ e.division ?? '—' }}</p>
                <p class="truncate text-[11px] text-slate-400">{{ e.office_name ?? '' }}</p>
              </td>
              <td :class="TD">
                <AppBadge v-if="e.emp_category" color="slate">{{ e.emp_category }}</AppBadge>
                <AppBadge v-else color="amber">No category</AppBadge>
              </td>
              <td :class="[TD, 'text-right font-mono text-sm font-semibold tabular-nums']">
                <AppBadge v-if="e.balance_state === 'none'" color="amber">No record</AppBadge>
                <AppBadge v-else-if="e.balance_state === 'not_entitled'" color="slate">Not entitled</AppBadge>
                <span v-else :class="balanceTextClass(e.vl_balance, lowThreshold)">{{ fmtDays(e.vl_balance) }}</span>
              </td>
              <td :class="[TD, 'text-right font-mono text-sm font-semibold tabular-nums', balanceTextClass(e.sl_balance, lowThreshold)]">
                {{ ['none', 'not_entitled'].includes(e.balance_state) ? '' : fmtDays(e.sl_balance) }}
              </td>
              <td v-if="showFocus" :class="[TD, 'text-right font-mono text-sm font-semibold tabular-nums', balanceTextClass(e.focus_balance, lowThreshold)]">
                {{ fmtDays(e.focus_balance) }}
              </td>
              <td :class="[TD, 'text-right text-xs tabular-nums text-slate-500']">
                <p v-if="e.cto_balance !== null">CTO <span class="font-medium text-slate-700">{{ fmtDays(e.cto_balance) }}</span></p>
                <p v-if="e.sc_balance > 0">SC <span class="font-medium text-slate-700">{{ fmtDays(e.sc_balance) }}</span></p>
                <span v-if="e.cto_balance === null && !(e.sc_balance > 0)" class="text-slate-300">—</span>
              </td>
              <td :class="[TD, 'text-right font-mono text-xs tabular-nums text-slate-600']">{{ fmtDays(e.used_total) }}</td>
              <td :class="[TD, 'whitespace-nowrap text-xs text-slate-500']">{{ fmtDate(e.last_tx_at) }}</td>
              <td :class="[TD, 'text-right']">
                <AppButton as="link" :href="route('hr.leave-credits.ledger', e.id)" size="sm" variant="secondary">
                  Full Ledger <ArrowRightIcon class="h-3.5 w-3.5" />
                </AppButton>
              </td>
            </tr>

            <template #mobileCard>
              <div v-for="e in rows" :key="e.id" class="space-y-3 p-4">
                <div class="flex items-start justify-between gap-3">
                  <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700">{{ initials(e.name) }}</span>
                    <div class="min-w-0">
                      <p class="truncate text-sm font-medium text-slate-800">{{ e.name }}</p>
                      <p class="truncate text-[11px] text-slate-400">{{ [e.badge_id, e.position].filter(Boolean).join(' · ') || '—' }}</p>
                    </div>
                  </div>
                  <AppBadge :color="balanceStateMeta(e.balance_state).badge">{{ balanceStateMeta(e.balance_state).label }}</AppBadge>
                </div>
                <div class="grid grid-cols-3 gap-2 text-xs">
                  <div><p class="text-slate-400">VL</p><p :class="['font-mono font-semibold', balanceTextClass(e.vl_balance, lowThreshold)]">{{ fmtDays(e.vl_balance) }}</p></div>
                  <div><p class="text-slate-400">SL</p><p :class="['font-mono font-semibold', balanceTextClass(e.sl_balance, lowThreshold)]">{{ fmtDays(e.sl_balance) }}</p></div>
                  <div><p class="text-slate-400">Used</p><p class="font-mono text-slate-600">{{ fmtDays(e.used_total) }}</p></div>
                </div>
                <p class="text-[11px] text-slate-400">{{ [e.division, e.emp_category ?? 'No category'].filter(Boolean).join(' · ') }}</p>
                <AppButton as="link" :href="route('hr.leave-credits.ledger', e.id)" size="sm" variant="secondary" block>
                  Full Ledger <ArrowRightIcon class="h-3.5 w-3.5" />
                </AppButton>
              </div>
            </template>

            <template #empty>
              <EmptyState title="No employees match these filters" subtitle="Clear a filter or search for a different name." :icon="UsersIcon" />
            </template>

            <template #footer>
              <PaginationControl
                :current-page="employees?.current_page ?? 1"
                :total-pages="employees?.last_page ?? 1"
                :total="employees?.total ?? 0"
                @prev="goToPage((employees?.current_page ?? 1) - 1)"
                @next="goToPage((employees?.current_page ?? 1) + 1)"
                @page="goToPage"
              />
            </template>
          </AppTable>
        </div>
      </AppCard>

      <!-- ── All Transactions tab ───────────────────────────────────────────── -->
      <template v-else>
        <div v-if="summaryChips.length" class="flex flex-wrap gap-2">
          <div v-for="s in summaryChips" :key="s.type"
               :class="['inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium ring-1', txTypeChipClass(s.type)]">
            <span>{{ s.type }}</span>
            <span class="font-bold">{{ s.count }}</span>
            <span class="opacity-70">txns</span>
            <span class="font-bold tabular-nums">{{ Number(s.total_amount) >= 0 ? '+' : '' }}{{ fmtDays(s.total_amount) }}d</span>
          </div>
        </div>

        <AppCard :padded="false" title="All Transactions" :subtitle="`${totalTx.toLocaleString('en-PH')} transaction(s) · ${year}`">
          <div :class="['transition-opacity', loading ? 'pointer-events-none opacity-60' : '']">
            <TransactionTable v-if="transactions" :transactions="transactions" show-employee :loading="loading && !transactions?.data?.length" @page="goToPage" />
          </div>
        </AppCard>
      </template>

    </div>
  </AdminLayout>
</template>
