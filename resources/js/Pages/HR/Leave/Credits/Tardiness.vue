<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { TH, TH_END, TD } from '@/Composables/useTableClasses'
import { fmtDays } from '@/Composables/useLeaveLedger.js'
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import Swal from 'sweetalert2'

const props = defineProps({
  rows:       { type: Array, default: () => [] },
  kpis:       { type: Object, default: () => ({}) },
  month:      String,
  firstMonth: String,
  divisor:    { type: Number, default: 22 },
})

const monthInput     = ref(props.month)
const selected       = ref([])
const reviewId       = ref(null)
const busy           = ref(false)
const showSalaryEdit = ref(false)
const salaryInput    = ref('')

const review     = computed(() => props.rows.find((r) => r.id === reviewId.value) ?? null)
const postable   = computed(() => props.rows.filter((r) => r.can_post))
const allChecked = computed(() => postable.value.length > 0 && postable.value.every((r) => selected.value.includes(r.id)))
const monthLabel = computed(() => new Date(`${props.month}-01T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' }))

// After every reload keep only selections that are still postable.
watch(() => props.rows, (rows) => {
  selected.value = selected.value.filter((id) => rows.some((r) => r.id === id && r.can_post))
})

// ── Formatting ───────────────────────────────────────────────────────────────
const peso = (v) => (v === null || v === undefined
  ? '—'
  : '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

const hm = (minutes) => {
  const m = Math.round(Number(minutes) || 0)
  return m >= 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m} min`
}

const fmtDate = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })

const sourceLabel = (r) => ({
  payroll_upload: `Payroll upload ${r.salary_source_ref}`,
  salary_grade:   `Salary grade ${r.salary_source_ref}`,
  manual:         'Entered by HR',
}[r.salary_source] ?? null)

const esc = (t) => String(t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]))

const statusColor = { draft: 'amber', posted: 'green', voided: 'slate' }

// ── Requests ─────────────────────────────────────────────────────────────────
const visit = (method, url, data = {}, options = {}) => {
  busy.value = true
  router[method](url, data, {
    preserveScroll: true,
    preserveState:  true,
    onFinish: () => { busy.value = false },
    ...options,
  })
}

const changeMonth = () => {
  router.get(route('hr.leave-credits.tardiness'), { month: monthInput.value }, { preserveState: false })
}

const prepare = () => visit('post', route('hr.leave-credits.tardiness.prepare'), { month: props.month })

const exportSummary = (format) => {
  window.open(route('hr.leave-credits.tardiness.export', { month: props.month, format }), '_blank')
}

const toggleAll = () => {
  selected.value = allChecked.value ? [] : postable.value.map((r) => r.id)
}

// ── Review modal ─────────────────────────────────────────────────────────────
const openReview = (row) => {
  reviewId.value       = row.id
  showSalaryEdit.value = false
  salaryInput.value    = row.monthly_salary ?? ''
}

const setCharge = (line, code) => {
  visit('patch', route('hr.leave-credits.tardiness.lines.update', line.id), { charge_to: code })
}

const toggleExclude = async (line, event) => {
  if (line.is_excluded) {
    visit('patch', route('hr.leave-credits.tardiness.lines.update', line.id), { is_excluded: false })
    return
  }

  const res = await Swal.fire({
    title: 'Exclude this day?',
    text: `${fmtDate(line.work_date)} will not be charged.`,
    input: 'text',
    inputPlaceholder: 'Reason (e.g. approved OB, work suspension)',
    showCancelButton: true,
    confirmButtonText: 'Exclude',
    reverseButtons: true,
    inputValidator: (v) => (!v || !v.trim() ? 'A reason is required.' : undefined),
  })

  if (!res.isConfirmed) {
    if (event?.target) event.target.checked = false
    return
  }

  visit('patch', route('hr.leave-credits.tardiness.lines.update', line.id), {
    is_excluded: true,
    exclusion_reason: res.value.trim(),
  })
}

const saveSalary = () => {
  visit('post', route('hr.leave-credits.tardiness.salary', review.value.id), { monthly_salary: salaryInput.value }, {
    onSuccess: () => { showSalaryEdit.value = false },
  })
}

// ── Post / void (always behind a confirmation) ───────────────────────────────
const confirmPost = async (rows) => {
  if (!rows.length) return

  const warnings    = rows.flatMap((r) => r.warnings.map((w) => `${r.user.name}: ${w.message}`))
  const hasWarnings = warnings.length > 0
  const credits     = rows.reduce((sum, r) => sum + r.charged_vl + r.charged_sl, 0)
  const lwop        = rows.reduce((sum, r) => sum + r.lwop_days, 0)
  const amount      = rows.reduce((sum, r) => sum + r.salary_deduction_amount, 0)

  const html = `
    <div style="text-align:left;font-size:14px">
      <p><b>${rows.length}</b> employee(s) · <b>${fmtDays(credits)}</b> day(s) charged to leave credits ·
         <b>${fmtDays(lwop)}</b> day(s) without pay · <b>${peso(amount)}</b> salary deduction</p>
      <p style="margin-top:8px;color:#64748b;font-size:12px">This writes to the leave-credit ledger. Posted deductions can only be voided, not edited.</p>
      ${hasWarnings ? `<ul style="margin-top:8px;color:#b45309;font-size:12px;padding-left:18px;list-style:disc">${warnings.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>` : ''}
    </div>`

  const res = await Swal.fire({
    title: hasWarnings ? 'Post with warnings?' : 'Post these deductions?',
    html,
    icon: hasWarnings ? 'warning' : 'question',
    showCancelButton: true,
    confirmButtonText: hasWarnings ? 'Post anyway' : 'Post',
    reverseButtons: true,
  })
  if (!res.isConfirmed) return

  visit('post', route('hr.leave-credits.tardiness.post'), { ids: rows.map((r) => r.id), override: hasWarnings }, {
    onSuccess: () => { selected.value = [] },
  })
}

const voidRow = async (row) => {
  const res = await Swal.fire({
    title: 'Void this deduction?',
    html: `Credits charged to <b>${esc(row.user.name)}</b> will be restored and a new draft opened for re-processing.`,
    input: 'textarea',
    inputPlaceholder: 'Reason for voiding (e.g. DTR corrected)',
    showCancelButton: true,
    confirmButtonText: 'Void',
    confirmButtonColor: '#dc2626',
    reverseButtons: true,
    inputValidator: (v) => (!v || !v.trim() ? 'A reason is required.' : undefined),
  })
  if (!res.isConfirmed) return

  visit('post', route('hr.leave-credits.tardiness.void', row.id), { reason: res.value.trim() }, {
    onSuccess: () => { reviewId.value = null },
  })
}
</script>

<template>
  <Head title="Lates & Undertime" />
  <AdminLayout title="Lates & Undertime">
    <div class="space-y-6">
      <AppPageHeader
        title="Lates & Undertime Deductions"
        subtitle="Convert each employee's DTR lates and undertime into a CSC-compliant deduction — charged to Vacation Leave credits or to salary."
      >
        <template #actions>
          <input
            type="month" v-model="monthInput" :min="firstMonth" @change="changeMonth"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          />
          <AppButton variant="secondary" :loading="busy" @click="prepare">
            {{ rows.length ? 'Refresh drafts' : 'Prepare drafts' }}
          </AppButton>
          <AppButton variant="secondary" :disabled="!rows.length" @click="exportSummary('pdf')">Export PDF</AppButton>
          <AppButton variant="secondary" :disabled="!rows.length" @click="exportSummary('xlsx')">Export Excel</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm">{{ $page.props.flash.success }}</div>
      <div v-if="$page.props.flash?.error" class="bg-danger-50 border border-danger-100 text-danger-700 rounded-lg px-4 py-3 text-sm">{{ $page.props.flash.error }}</div>

      <!-- KPIs -->
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Employees with lates</p>
          <p class="mt-1 text-2xl font-semibold text-slate-800">{{ kpis.employees ?? 0 }}</p>
          <p class="text-xs text-slate-400">{{ kpis.posted ?? 0 }} posted · {{ kpis.drafts ?? 0 }} draft</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">CSC day equivalent</p>
          <p class="mt-1 text-2xl font-semibold text-slate-800">{{ fmtDays(kpis.day_equivalent) }}</p>
          <p class="text-xs text-slate-400">{{ monthLabel }}</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Charged to VL</p>
          <p class="mt-1 text-2xl font-semibold text-indigo-700">{{ fmtDays(kpis.charged_vl) }}</p>
          <p class="text-xs text-slate-400">day(s) from leave credits</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Without pay</p>
          <p class="mt-1 text-2xl font-semibold text-slate-800">{{ fmtDays(kpis.lwop_days) }}</p>
          <p class="text-xs text-slate-400">{{ peso(kpis.amount) }} salary deduction</p>
        </div>
      </div>

      <AppCard :padded="false">
        <template #header>
          <div>
            <h3 class="font-heading text-sm font-semibold text-slate-900">{{ monthLabel }}</h3>
            <p class="text-xs text-slate-400 mt-0.5">Minutes are totalled for the month, then converted once with CSC Table IV. Daily rate = monthly salary ÷ {{ divisor }}.</p>
          </div>
          <AppButton :disabled="!selected.length || busy" @click="confirmPost(rows.filter((r) => selected.includes(r.id)))">
            Post selected ({{ selected.length }})
          </AppButton>
        </template>

        <AppTable :is-empty="rows.length === 0" :skeleton-cols="9" :card="false">
          <template #head>
            <tr>
              <th :class="TH"><input type="checkbox" :checked="allChecked" :disabled="!postable.length" @change="toggleAll" /></th>
              <th :class="TH">Employee</th>
              <th :class="TH">Charged to</th>
              <th :class="TH_END">Days late</th>
              <th :class="TH_END">Lates + UT</th>
              <th :class="TH_END">CSC day eq.</th>
              <th :class="TH_END">VL balance</th>
              <th :class="TH">Charge</th>
              <th :class="TH">Status</th>
              <th :class="TH_END"></th>
            </tr>
          </template>

          <tr v-for="r in rows" :key="r.id" class="hover:bg-indigo-50/40">
            <td :class="TD"><input type="checkbox" v-model="selected" :value="r.id" :disabled="!r.can_post" :title="r.block_reason ?? ''" /></td>
            <td :class="TD">
              <p class="font-medium text-slate-800">{{ r.user.name }}</p>
              <p class="text-xs text-slate-400">{{ r.user.emp_category }}</p>
            </td>
            <td :class="TD"><AppBadge :color="r.basis === 'leave_credit' ? 'indigo' : 'slate'">{{ r.basis === 'leave_credit' ? 'Leave credits' : 'Salary' }}</AppBadge></td>
            <td :class="[TD, 'text-right tabular-nums']">{{ r.days_late }}</td>
            <td :class="[TD, 'text-right tabular-nums']">
              {{ hm(r.total_minutes) }}
              <p v-if="r.excluded_minutes" class="text-xs text-slate-400">{{ hm(r.excluded_minutes) }} excluded</p>
            </td>
            <td :class="[TD, 'text-right font-mono tabular-nums']">{{ fmtDays(r.day_equivalent) }}</td>
            <td :class="[TD, 'text-right font-mono tabular-nums']">{{ r.basis === 'leave_credit' ? fmtDays(r.vl_balance) : '—' }}</td>
            <td :class="TD">
              <p v-if="r.basis === 'leave_credit'" class="text-sm">VL {{ fmtDays(r.charged_vl) }}<span v-if="r.charged_sl"> · SL {{ fmtDays(r.charged_sl) }}</span></p>
              <p v-if="r.lwop_days > 0" class="text-xs" :class="r.monthly_salary === null ? 'text-warning-700' : 'text-slate-600'">
                Without pay {{ fmtDays(r.lwop_days) }} d ·
                <template v-if="r.monthly_salary !== null">{{ peso(r.salary_deduction_amount) }}</template>
                <button v-else class="underline" @click="openReview(r)">enter salary</button>
              </p>
            </td>
            <td :class="TD">
              <AppBadge :color="statusColor[r.status]">{{ r.status }}</AppBadge>
              <ExclamationTriangleIcon v-if="r.warnings.length" class="inline h-4 w-4 ml-1 text-warning-700" :title="r.warnings.map((w) => w.message).join(' ')" />
            </td>
            <td :class="[TD, 'text-right whitespace-nowrap']">
              <AppButton size="sm" variant="secondary" @click="openReview(r)">{{ r.status === 'draft' ? 'Review' : 'View' }}</AppButton>
              <AppButton v-if="r.status === 'posted'" size="sm" variant="ghost" @click="voidRow(r)">Void</AppButton>
            </td>
          </tr>

          <template #empty>
            <EmptyState
              title="No drafts for this month yet"
              description="Choose Prepare drafts to build them from the DTR. Only employees with lates or undertime are listed."
            />
          </template>
        </AppTable>
      </AppCard>
    </div>

    <!-- Review modal -->
    <AppModal
      :show="!!review"
      :title="review ? review.user.name : ''"
      :subtitle="review ? `${monthLabel} · ${review.basis === 'leave_credit' ? 'charged to leave credits' : 'deducted from salary'}` : ''"
      size="2xl"
      @close="reviewId = null"
    >
      <div v-if="review" class="space-y-5">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
          <div><p class="text-xs text-slate-400">Lates + undertime</p><p class="font-semibold text-slate-800">{{ hm(review.total_minutes) }}</p></div>
          <div><p class="text-xs text-slate-400">CSC equivalent</p><p class="font-semibold text-slate-800">{{ fmtDays(review.day_equivalent) }} day(s)</p></div>
          <div v-if="review.basis === 'leave_credit'"><p class="text-xs text-slate-400">Charged to VL</p><p class="font-semibold text-indigo-700">{{ fmtDays(review.charged_vl) }} of {{ fmtDays(review.vl_balance) }}</p></div>
          <div><p class="text-xs text-slate-400">Without pay</p><p class="font-semibold text-slate-800">{{ fmtDays(review.lwop_days) }} d · {{ peso(review.salary_deduction_amount) }}</p></div>
        </div>

        <div v-if="review.warnings.length" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
          <p v-for="w in review.warnings" :key="w.code">{{ w.message }}</p>
        </div>

        <table class="w-full text-sm">
          <thead>
            <tr>
              <th :class="TH">Date</th>
              <th :class="TH_END">Late (min)</th>
              <th :class="TH_END">Undertime (min)</th>
              <th :class="TH">Charge to</th>
              <th :class="TH">Exclude</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="l in review.lines" :key="l.id" :class="l.is_excluded ? 'bg-slate-50 text-slate-400' : ''">
              <td :class="TD">{{ fmtDate(l.work_date) }}</td>
              <td :class="[TD, 'text-right tabular-nums']">{{ l.late_minutes || '—' }}</td>
              <td :class="[TD, 'text-right tabular-nums']">{{ l.undertime_minutes || '—' }}</td>
              <td :class="TD">
                <select
                  v-if="review.status === 'draft' && review.basis === 'leave_credit'"
                  :value="l.charge_to" :disabled="l.is_excluded || busy"
                  class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm"
                  @change="setCharge(l, $event.target.value)"
                >
                  <option value="VL">VL</option>
                  <option value="SL">SL (medical)</option>
                </select>
                <span v-else>{{ l.charge_to }}</span>
              </td>
              <td :class="TD">
                <label v-if="review.status === 'draft'" class="inline-flex items-center gap-2">
                  <input type="checkbox" :checked="l.is_excluded" :disabled="busy" @change="toggleExclude(l, $event)" />
                  <span class="text-xs">Exclude</span>
                </label>
                <p v-if="l.is_excluded" class="text-xs">{{ l.exclusion_reason }}</p>
              </td>
            </tr>
          </tbody>
        </table>

        <div v-if="review.status === 'draft'" class="rounded-xl border border-slate-200 p-4 space-y-2">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Monthly salary</p>
          <p v-if="review.monthly_salary !== null && !showSalaryEdit" class="text-sm text-slate-700">
            {{ peso(review.monthly_salary) }} · {{ sourceLabel(review) }} · daily rate {{ peso(review.daily_rate) }} (÷ {{ divisor }})
            <button class="ml-2 text-xs text-indigo-600 hover:underline" @click="showSalaryEdit = true">Override</button>
          </p>
          <div v-else class="flex items-center gap-2">
            <input
              type="number" step="0.01" min="1" v-model="salaryInput" placeholder="Monthly salary"
              class="w-48 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
            <AppButton size="sm" :loading="busy" @click="saveSalary">Save salary</AppButton>
          </div>
          <p v-if="review.monthly_salary === null" class="text-xs text-warning-700">
            No salary found in the cashier uploads or salary grades — enter it to compute the peso deduction.
          </p>
        </div>

        <div class="flex items-center justify-between">
          <p class="text-xs text-slate-500">{{ review.block_reason ?? '' }}</p>
          <div class="flex gap-2">
            <AppButton variant="secondary" @click="reviewId = null">Close</AppButton>
            <AppButton v-if="review.status === 'draft'" :disabled="!review.can_post || busy" @click="confirmPost([review])">Post this deduction</AppButton>
          </div>
        </div>
      </div>
    </AppModal>
  </AdminLayout>
</template>
