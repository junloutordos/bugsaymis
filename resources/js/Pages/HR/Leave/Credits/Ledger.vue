<script setup>
import { computed, reactive, ref, watch, onBeforeUnmount } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTable from '@/Components/AppTable.vue'
import AppTabs from '@/Components/AppTabs.vue'
import EmptyState from '@/Components/EmptyState.vue'
import TransactionTable from '@/Components/LeaveLedger/TransactionTable.vue'
import { TH, TD } from '@/Composables/useTableClasses'
import {
  balanceTextClass, cleanParams, fmtDate, fmtDays, initials, txTypeChipClass,
} from '@/Composables/useLeaveLedger.js'
import {
  ArrowLeftIcon, ArrowPathIcon, FunnelIcon, MagnifyingGlassIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  employee:       Object,
  org:            { type: Object, default: () => ({}) },
  transactions:   Object,
  summary:        { type: Array, default: () => [] },
  balances:       { type: Object, default: () => ({}) },
  balanceYear:    Number,
  serviceCredits: { type: Array, default: () => [] },
  year:           [Number, String],
  years:          { type: Array, default: () => [] },
  leaveTypes:     { type: Array, default: () => [] },
  txTypes:        { type: Array, default: () => [] },
  filters:        Object,
  lowThreshold:   { type: Number, default: 5 },
})

const url = () => route('hr.leave-credits.ledger', props.employee.id)

// ── Filters ──────────────────────────────────────────────────────────────────
const f = reactive({ ...props.filters, year: props.year })
const loading = ref(false)
const searchEl = ref(null)
const activeTab = ref('transactions')

const visit = (extra = {}) => {
  loading.value = true
  router.get(url(), cleanParams({
    year: f.year, q: f.q, leave_type_id: f.leave_type_id, type: f.type,
    date_from: f.date_from, date_to: f.date_to, ...extra,
  }), {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    only: ['transactions', 'summary', 'balances', 'balanceYear', 'year', 'filters'],
    onFinish: () => { loading.value = false },
  })
}

const apply = () => visit()
const goToPage = (page) => visit({ page })
const changeYear = (y) => { f.year = y; visit() }

const resetFilters = () => {
  Object.assign(f, { q: '', leave_type_id: '', type: '', date_from: '', date_to: '' })
  visit()
}

let searchTimer = null
watch(() => f.q, (value) => {
  if (value === props.filters.q) return
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { if (f.q !== props.filters.q) apply() }, 350)
})
const applyNow = () => { clearTimeout(searchTimer); apply() }
onBeforeUnmount(() => clearTimeout(searchTimer))

watch(() => props.filters, (server) => {
  const typing = document.activeElement === searchEl.value
  Object.assign(f, server, typing ? { q: f.q } : {})
}, { deep: true })

// Tapping a balance card narrows the ledger to that leave type.
const filterByCard = (card) => {
  if (!card.leaveTypeId) return
  f.leave_type_id = String(f.leave_type_id) === String(card.leaveTypeId) ? '' : card.leaveTypeId
  visit()
}

// ── Chips ────────────────────────────────────────────────────────────────────
const chips = computed(() => {
  const s = props.filters
  const out = []
  if (s.q)             out.push({ key: 'q', label: `Search: “${s.q}”` })
  if (s.leave_type_id) out.push({ key: 'leave_type_id', label: `Leave: ${props.leaveTypes.find((t) => String(t.id) === String(s.leave_type_id))?.code ?? s.leave_type_id}` })
  if (s.type)          out.push({ key: 'type', label: `Type: ${s.type}` })
  if (s.date_from)     out.push({ key: 'date_from', label: `From ${fmtDate(s.date_from)}` })
  if (s.date_to)       out.push({ key: 'date_to', label: `To ${fmtDate(s.date_to)}` })
  return out
})
const removeChip = (key) => { f[key] = ''; visit() }

// ── Balance cards ────────────────────────────────────────────────────────────
const balanceCards = computed(() => Object.entries(props.balances ?? {}).map(([code, b]) => ({
  code,
  leaveTypeId: b.leave_type_id ?? null,
  isService:   !!b.is_service_credit,
  balance:     Number(b.balance ?? 0),
  earned:      b.earned !== undefined ? Number(b.earned) : null,
  carriedOver: b.carried_over !== undefined ? Number(b.carried_over) : null,
  used:        b.used !== undefined ? Number(b.used) : null,
  forfeited:   b.forfeited !== undefined ? Number(b.forfeited) : null,
  monetized:   b.monetized !== undefined ? Number(b.monetized) : null,
})))

const cardTone = (bal) => {
  if (bal <= 0) return 'bg-danger-50/50 ring-danger-100'
  if (bal <= props.lowThreshold) return 'bg-warning-50/60 ring-warning-100'
  return 'bg-slate-50/70 ring-slate-100'
}

// ── Service credits ──────────────────────────────────────────────────────────
const SC_STATUS = { approved: 'green', pending: 'amber', rejected: 'red', consumed: 'indigo', expired: 'slate' }
const SC_TYPE = {
  extra_teaching_load: 'Extra teaching load', committee_work: 'Committee work',
  school_activity: 'School activity', special_assignment: 'Special assignment', other: 'Other',
}
const showServiceTab = computed(() => props.serviceCredits.length > 0 || 'SC' in (props.balances ?? {}))

const tabs = computed(() => [
  { key: 'transactions', label: 'Transactions' },
  ...(showServiceTab.value ? [{ key: 'service', label: `Service Credits (${props.serviceCredits.length})` }] : []),
])

const total = computed(() => props.transactions?.total ?? 0)
const yearLabel = computed(() => (props.year === 'all' ? 'All years' : props.year))
const subtitle = computed(() => [props.employee?.badge_id, props.employee?.position].filter(Boolean).join(' · '))
</script>

<template>
  <Head :title="`Leave Ledger — ${employee?.name ?? ''}`" />
  <AdminLayout :title="`Leave Ledger — ${employee?.name ?? ''}`">
    <div class="space-y-5">

      <!-- ── Hero: identity, balances, filters ─────────────────────────────── -->
      <section class="relative overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" aria-hidden="true"></div>

        <div class="px-4 pt-5 sm:px-6">
          <Link :href="route('hr.reports.leave-credits.ledger')"
                class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-indigo-700">
            <ArrowLeftIcon class="h-3.5 w-3.5" /> All employees
          </Link>

          <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-4">
              <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-lg font-semibold text-indigo-700 ring-1 ring-indigo-100">{{ initials(employee?.name) }}</span>
              <div class="min-w-0">
                <h1 class="font-heading text-xl font-semibold leading-tight tracking-tight text-slate-900">{{ employee?.name }}</h1>
                <p class="mt-0.5 text-sm text-slate-500">{{ subtitle || '—' }}</p>
                <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                  <AppBadge v-if="employee?.emp_category" color="slate">{{ employee.emp_category }}</AppBadge>
                  <AppBadge v-else color="amber">No category</AppBadge>
                  <AppBadge v-if="org.division" color="indigo">{{ org.division }}</AppBadge>
                  <span v-if="org.office" class="text-xs text-slate-400">{{ org.office }}</span>
                </div>
              </div>
            </div>

            <label class="flex items-center gap-2 text-sm font-medium text-slate-500">
              Year
              <select :value="year" @change="changeYear($event.target.value)"
                      class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25">
                <option value="all">All years</option>
                <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
              </select>
            </label>
          </div>
        </div>

        <!-- Balance cards -->
        <div class="px-4 pt-5 sm:px-6">
          <p class="mb-2 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
            Balances for {{ balanceYear }}<span v-if="year === 'all'" class="normal-case tracking-normal"> (current year — transactions below span all years)</span>
          </p>
          <div v-if="balanceCards.length" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <component
              :is="c.leaveTypeId ? 'button' : 'div'"
              v-for="c in balanceCards" :key="c.code"
              :type="c.leaveTypeId ? 'button' : undefined"
              :title="c.leaveTypeId ? 'Show only this leave type' : undefined"
              :class="[
                'rounded-xl p-4 text-left ring-1 transition',
                cardTone(c.balance),
                c.leaveTypeId ? 'cursor-pointer hover:shadow-sm' : '',
                String(filters.leave_type_id) === String(c.leaveTypeId) && c.leaveTypeId ? 'ring-2 !ring-indigo-400' : '',
              ]"
              @click="filterByCard(c)"
            >
              <div class="flex items-center justify-between">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ c.code }}</p>
                <AppBadge v-if="c.isService" color="blue">Service credit</AppBadge>
              </div>
              <p :class="['mt-1.5 font-heading text-3xl font-semibold tabular-nums', balanceTextClass(c.balance, lowThreshold)]">
                {{ fmtDays(c.balance) }} <span class="text-sm font-normal text-slate-400">days</span>
              </p>
              <dl v-if="!c.isService" class="mt-3 grid grid-cols-2 gap-x-4 gap-y-0.5 text-xs text-slate-500">
                <div class="flex justify-between"><dt>Earned</dt><dd class="font-medium tabular-nums text-slate-700">{{ fmtDays(c.earned ?? 0) }}</dd></div>
                <div class="flex justify-between"><dt>Carried</dt><dd class="font-medium tabular-nums text-slate-700">{{ fmtDays(c.carriedOver ?? 0) }}</dd></div>
                <div class="flex justify-between"><dt>Used</dt><dd class="font-medium tabular-nums text-slate-700">{{ fmtDays(c.used ?? 0) }}</dd></div>
                <div class="flex justify-between"><dt>Forfeited</dt><dd class="font-medium tabular-nums text-slate-700">{{ fmtDays(c.forfeited ?? 0) }}</dd></div>
                <div v-if="(c.monetized ?? 0) > 0" class="col-span-2 flex justify-between"><dt>Monetized</dt><dd class="font-medium tabular-nums text-slate-700">{{ fmtDays(c.monetized) }}</dd></div>
              </dl>
              <p v-else class="mt-3 text-xs text-slate-400">Approved, unconsumed and unexpired service credits.</p>
            </component>
          </div>
          <p v-else class="rounded-xl bg-slate-50/70 px-4 py-3 text-sm text-slate-500 ring-1 ring-slate-100">
            No credit record exists for {{ balanceYear }}.
          </p>
        </div>

        <!-- Tabs -->
        <div v-if="tabs.length > 1" class="px-4 pt-4 sm:px-6">
          <AppTabs v-model="activeTab" :tabs="tabs" />
        </div>

        <!-- Filters (transactions) -->
        <form v-show="activeTab === 'transactions'" class="space-y-3 px-4 pb-5 pt-4 sm:px-6" @submit.prevent="applyNow">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div class="lg:col-span-2">
              <label class="mb-1 block text-xs font-medium text-slate-600" for="ledger-search">Search remarks</label>
              <div class="relative">
                <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <input id="ledger-search" ref="searchEl" v-model="f.q" type="search" autocomplete="off" placeholder="e.g. monthly accrual, sick…"
                       class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm hover:border-slate-300 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
              </div>
            </div>
            <AppSelect v-model="f.leave_type_id" label="Leave type" placeholder="All leave types">
              <option v-for="lt in leaveTypes" :key="lt.id" :value="lt.id">{{ lt.code }} — {{ lt.name }}</option>
            </AppSelect>
            <AppSelect v-model="f.type" label="Transaction type" placeholder="All types">
              <option v-for="t in txTypes" :key="t" :value="t">{{ t }}</option>
            </AppSelect>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label class="mb-1 block text-xs font-medium text-slate-600" for="ledger-from">From</label>
                <input id="ledger-from" v-model="f.date_from" type="date"
                       class="w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-sm hover:border-slate-300 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
              </div>
              <div>
                <label class="mb-1 block text-xs font-medium text-slate-600" for="ledger-to">To</label>
                <input id="ledger-to" v-model="f.date_to" type="date"
                       class="w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-sm hover:border-slate-300 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
              </div>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <AppButton type="submit" size="sm" :loading="loading"><FunnelIcon class="h-4 w-4" /> Apply filters</AppButton>
            <AppButton type="button" size="sm" variant="secondary" :disabled="loading" @click="resetFilters"><ArrowPathIcon class="h-4 w-4" /> Reset</AppButton>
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
        <div v-show="activeTab !== 'transactions'" class="pb-5"></div>
      </section>

      <!-- ── Transactions ───────────────────────────────────────────────────── -->
      <template v-if="activeTab === 'transactions'">
        <div v-if="summary.length" class="flex flex-wrap gap-2">
          <div v-for="s in summary" :key="s.type"
               :class="['inline-flex items-center gap-2 rounded-lg px-3 py-1.5 text-xs font-medium ring-1', txTypeChipClass(s.type)]">
            <span>{{ s.type }}</span>
            <span class="font-bold">{{ s.count }}</span>
            <span class="font-bold tabular-nums">{{ Number(s.total_amount) >= 0 ? '+' : '' }}{{ fmtDays(s.total_amount) }}d</span>
          </div>
        </div>

        <AppCard :padded="false" title="Credit transaction history"
                 :subtitle="`${yearLabel} · ${total.toLocaleString('en-PH')} transaction(s) — full audit trail of changes to this employee’s leave credits.`">
          <div :class="['transition-opacity', loading ? 'pointer-events-none opacity-60' : '']">
            <TransactionTable :transactions="transactions" @page="goToPage"
                              :empty-title="`No transactions recorded for ${yearLabel}`" />
          </div>
        </AppCard>
      </template>

      <!-- ── Service credits ────────────────────────────────────────────────── -->
      <AppCard v-else :padded="false" title="Service credit records"
               subtitle="Extra service rendered, convertible to leave days (hours ÷ 8, rounded down to 0.5).">
        <AppTable :is-empty="!serviceCredits.length" :skeleton-cols="7" :card="false">
          <template #head>
            <tr>
              <th :class="TH">Service date</th>
              <th :class="TH">Type</th>
              <th :class="TH">Hours</th>
              <th :class="TH">Days</th>
              <th :class="TH">Status</th>
              <th :class="TH">Expires</th>
              <th :class="TH">Approved by</th>
            </tr>
          </template>
          <tr v-for="r in serviceCredits" :key="r.id" class="transition-colors hover:bg-indigo-50/40">
            <td :class="[TD, 'whitespace-nowrap text-xs']">{{ fmtDate(r.service_date) }}</td>
            <td :class="[TD, 'text-xs']">
              {{ SC_TYPE[r.service_type] ?? r.service_type }}
              <p v-if="r.remarks" class="max-w-xs truncate text-[11px] text-slate-400" :title="r.remarks">{{ r.remarks }}</p>
            </td>
            <td :class="[TD, 'text-xs tabular-nums']">{{ fmtDays(r.hours_rendered) }}</td>
            <td :class="[TD, 'text-xs font-semibold tabular-nums']">{{ fmtDays(r.days_equivalent) }}</td>
            <td :class="TD"><AppBadge :color="SC_STATUS[r.status] ?? 'slate'">{{ r.status }}</AppBadge></td>
            <td :class="[TD, 'whitespace-nowrap text-xs text-slate-500']">{{ fmtDate(r.expires_at) }}</td>
            <td :class="[TD, 'text-xs text-slate-500']">{{ r.approver ?? '—' }}</td>
          </tr>
          <template #empty><EmptyState title="No service credit records" /></template>
        </AppTable>
      </AppCard>

    </div>
  </AdminLayout>
</template>
