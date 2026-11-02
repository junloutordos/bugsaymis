<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import SearchInput from '@/Components/SearchInput.vue'
import EmptyState from '@/Components/EmptyState.vue'
import WorkbenchGrid from './Components/WorkbenchGrid.vue'
import RowDrawer from './Components/RowDrawer.vue'
import CertificationPanel from './Components/CertificationPanel.vue'
import FlagChip from './Components/FlagChip.vue'
import { useSubmit } from '@/Composables/useSubmit'
import { ArrowPathIcon, CheckCircleIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  period: Object,
  lines: Array,
  components: Array,
  gate: Object,
  canEdit: Boolean,
  certification: Object,
})

const { isSubmitting, submit } = useSubmit()
const page = usePage()
const errors = computed(() => page.props.errors ?? {})

const MONTHS = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
const STATUS = {
  draft: { label: 'Draft', color: 'slate' }, computed: { label: 'Computed', color: 'blue' }, in_certification: { label: 'In certification', color: 'amber' },
  approved: { label: 'Approved', color: 'blue' }, paid: { label: 'Paid', color: 'blue' }, closed: { label: 'Released', color: 'green' },
}
const peso = (v) => '₱' + Number(v ?? 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

// ── data ────────────────────────────────────────────────────────────────────
const rows = ref(props.lines.map((l) => ({ ...l })))
const totals = ref(props.period.totals)
watch(() => props.lines, (v) => { rows.value = v.map((l) => ({ ...l })) })
watch(() => props.period.totals, (v) => { totals.value = v })

const editError = ref('')
function applyResponse(data) {
  const i = rows.value.findIndex((l) => l.id === data.line.id)
  if (i >= 0) rows.value[i] = data.line
  if (data.totals) totals.value = data.totals
}

// ── filters ─────────────────────────────────────────────────────────────────
const search = ref('')
const section = ref('')
const flaggedOnly = ref(false)
const shown = computed(() => {
  const q = search.value.trim().toLowerCase()
  return rows.value.filter((l) =>
    (!q || l.name.toLowerCase().includes(q)) &&
    (!section.value || l.section === section.value) &&
    (!flaggedOnly.value || l.flags.some((f) => f.severity !== 'info')))
})
const flagCount = computed(() => rows.value.filter((l) => l.flags.some((f) => f.severity !== 'info')).length)

// ── period details ──────────────────────────────────────────────────────────
const meta = ref({ payroll_no: props.period.payroll_no, fund_cluster: props.period.fund_cluster, ors_burs_no: props.period.ors_burs_no ?? '', ors_date: props.period.ors_date ?? '', jev_no: props.period.jev_no ?? '', jev_date: props.period.jev_date ?? '' })
function saveMeta() {
  submit((opts) => router.patch(route('payroll.workbench.update', props.period.id), meta.value, { ...opts, preserveScroll: true }))
}

// ── compute / refresh ───────────────────────────────────────────────────────
const preview = ref(null)
const overrideReason = ref('')
const previewing = ref(false)

async function openCompute() {
  previewing.value = true
  editError.value = ''
  try {
    const { data } = await axios.post(route('payroll.workbench.compute', props.period.id), { preview: true })
    preview.value = data
    overrideReason.value = ''
  } catch (e) {
    editError.value = e.response?.data?.message ?? 'Could not check the payroll.'
  } finally {
    previewing.value = false
  }
}
function runCompute() {
  submit((opts) => router.post(route('payroll.workbench.compute', props.period.id),
    { override_reason: overrideReason.value || undefined },
    { ...opts, preserveScroll: true, onSuccess: () => { preview.value = null } }))
}

// ── cell edits ──────────────────────────────────────────────────────────────
const RULE_BASED = ['salary', 'fixed', 'percent', 'lates_feed']
const pending = ref(null) // { line, comp, value }
const note = ref('')

function onCommit({ line, comp, value }) {
  const origin = line.amounts[comp.code]?.origin
  if (RULE_BASED.includes(comp.calc) && !['manual', 'override'].includes(origin)) {
    pending.value = { line, comp, value }
    note.value = ''
    return
  }
  send(line, comp, value, '')
}

async function send(line, comp, value, noteText) {
  editError.value = ''
  try {
    const { data } = await axios.patch(route('payroll.workbench.amount', [line.id, comp.id]), { amount: value, note: noteText || undefined })
    applyResponse(data)
    pending.value = null
  } catch (e) {
    editError.value = e.response?.data?.errors?.note?.[0] ?? e.response?.data?.message ?? 'Could not save that amount.'
  }
}

// ── drawer / remove ─────────────────────────────────────────────────────────
const openId = ref(null)
const removing = ref(null)
const removeReason = ref('')

function removeConfirm() {
  submit((opts) => router.delete(route('payroll.workbench.employees.remove', removing.value.id), { // confirm-ok: the reason modal is the confirmation
    ...opts, data: { reason: removeReason.value }, preserveScroll: true,
    onSuccess: () => { removing.value = null; openId.value = null; removeReason.value = '' },
  }))
}
</script>

<template>
  <Head :title="`${MONTHS[period.month]} ${period.year} Payroll`" />
  <AdminLayout title="Payroll Workbench">
    <div class="space-y-5">
      <AppPageHeader data-help="wb-header" :title="`${MONTHS[period.month]} ${period.year} payroll`"
        :subtitle="`Payroll No. ${period.payroll_no} · Fund Cluster ${period.fund_cluster} · Attendance from ${MONTHS[period.attendance_month]} ${period.attendance_year}`"
        :breadcrumb="[{ label: 'Payroll Workbench', href: route('payroll.workbench.index') }, { label: `${MONTHS[period.month]} ${period.year}` }]">
        <template #actions>
          <AppBadge :color="STATUS[period.status]?.color">{{ STATUS[period.status]?.label ?? period.status }}</AppBadge>
          <AppButton v-if="canEdit" data-help="wb-compute" :loading="previewing || isSubmitting" @click="openCompute">
            <ArrowPathIcon class="h-4 w-4" />
            {{ period.status === 'draft' ? 'Compute payroll' : 'Refresh' }}
          </AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success" class="flex items-center gap-2 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700"><CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}</div>
      <div v-if="$page.props.flash?.error || editError" class="rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600">{{ $page.props.flash?.error || editError }}</div>

      <div v-if="period.source === 'import'" class="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">
        <span>Imported from Accounting's Excel — read-only history.</span>
        <AppButton as="a" :href="route('payroll.workbench.form.pdf', [period.id, { mode: 'blank' }])" target="_blank" variant="secondary" size="sm">Print blank form</AppButton>
        <AppButton as="a" :href="route('payroll.workbench.form.xlsx', period.id)" variant="secondary" size="sm">Excel</AppButton>
      </div>

      <div v-if="period.source !== 'import' && ['in_certification', 'approved', 'paid'].includes(period.status)" class="rounded-lg border border-warning-100 bg-warning-50/60 px-4 py-3 text-sm text-warning-700">In certification — the payroll is locked. Use "Reopen to edit" below if something must change.</div>

      <CertificationPanel v-if="certification && period.status !== 'draft' && period.source !== 'import'" :period="period" :certification="certification" />

      <div v-if="!gate.ok && period.source !== 'import' && ['draft', 'computed'].includes(period.status)" class="rounded-xl border border-warning-100 bg-warning-50/60 p-4 text-sm">
        <p class="flex items-center gap-2 font-medium text-warning-700"><ExclamationTriangleIcon class="h-4 w-4" /> Last month's attendance is not ready</p>
        <ul class="mt-1.5 list-disc space-y-0.5 pl-6 text-slate-700"><li v-for="i in gate.issues" :key="i.code">{{ i.message }}</li></ul>
        <p class="mt-1.5 text-xs text-slate-500">You can still compute, but a reason is required and it is recorded.</p>
      </div>

      <details data-help="wb-details" class="rounded-xl bg-white ring-1 ring-slate-200/70">
        <summary class="cursor-pointer select-none px-4 py-3 text-sm font-medium text-slate-700">Payroll details — Payroll No., Fund Cluster, ORS/BURS, JEV</summary>
        <form class="grid gap-3 border-t border-slate-100 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="saveMeta">
          <AppInput v-model="meta.payroll_no" label="Payroll No." :disabled="!canEdit" :error="errors.payroll_no" />
          <AppInput v-model="meta.fund_cluster" label="Fund Cluster" :disabled="!canEdit" :error="errors.fund_cluster" />
          <AppInput v-model="meta.ors_burs_no" label="ORS/BURS No." :disabled="!canEdit" :error="errors.ors_burs_no" />
          <AppInput v-model="meta.ors_date" label="ORS/BURS date" type="date" :disabled="!canEdit" :error="errors.ors_date" />
          <AppInput v-model="meta.jev_no" label="JEV No." :disabled="!canEdit" :error="errors.jev_no" />
          <AppInput v-model="meta.jev_date" label="JEV date" type="date" :disabled="!canEdit" :error="errors.jev_date" />
          <div v-if="canEdit" class="sm:col-span-2 lg:col-span-4"><AppButton type="submit" size="sm" variant="secondary" :loading="isSubmitting">Save details</AppButton></div>
        </form>
      </details>

      <div v-if="totals" data-help="wb-totals" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Employees</p><p class="mt-1 text-lg font-medium tabular-nums">{{ totals.headcount }}</p></div>
        <div class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Gross</p><p class="mt-1 text-lg font-medium tabular-nums">{{ peso(totals.gross) }}</p></div>
        <div class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Deductions</p><p class="mt-1 text-lg font-medium tabular-nums">{{ peso(totals.deductions) }}</p></div>
        <div class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Net pay</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ peso(totals.net) }}</p></div>
      </div>

      <template v-if="rows.length">
        <div data-help="wb-filters" class="flex flex-col gap-3 lg:flex-row lg:items-center">
          <SearchInput v-model="search" class="lg:!max-w-sm" placeholder="Find an employee…" @search="() => {}" />
          <select v-model="section" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" aria-label="Section">
            <option value="">Staff and faculty</option><option value="STAFF">Staff</option><option value="FACULTY">Faculty</option>
          </select>
          <label class="inline-flex items-center gap-2 text-sm text-slate-600"><input v-model="flaggedOnly" type="checkbox" class="rounded border-slate-300 text-indigo-600" /> Needs attention ({{ flagCount }})</label>
          <p class="text-xs text-slate-400 lg:ml-auto"><span class="mr-3"><span class="mr-1 inline-block h-1.5 w-1.5 rounded-full bg-indigo-400" />hand entry</span><span class="mr-3"><span class="mr-1 inline-block h-1.5 w-1.5 rounded-full bg-warning-500" />override</span><span><span class="mr-1 inline-block h-1.5 w-1.5 rounded-full bg-sky-400" />from HR</span> · amounts in ₱</p>
        </div>

        <div data-help="payroll-grid" class="hidden sm:block">
          <WorkbenchGrid :lines="shown" :components="components" :can-edit="canEdit" @open="(l) => (openId = l.id)" @commit="onCommit" />
        </div>

        <div class="space-y-2 sm:hidden">
          <button v-for="l in shown" :key="l.id" type="button" class="block w-full rounded-xl bg-white p-4 text-left ring-1 ring-slate-200/70" @click="openId = l.id">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0"><p class="truncate font-medium text-slate-900">{{ l.name }}</p><p class="text-xs text-slate-500">{{ l.position || '—' }}</p></div>
              <p :class="['text-sm font-semibold tabular-nums', l.net < 0 ? 'text-danger-600' : 'text-slate-900']">{{ peso(l.net) }}</p>
            </div>
            <p class="mt-1 text-xs text-slate-500">Gross {{ peso(l.gross) }} · Deductions {{ peso(l.total_deductions) }}</p>
            <div v-if="l.flags.length" class="mt-2 flex flex-wrap gap-1"><FlagChip v-for="f in l.flags" :key="f.code" :flag="f" /></div>
          </button>
        </div>
      </template>

      <EmptyState v-else title="This payroll has not been computed yet" subtitle="Compute pulls the roster, salary basis and last month's attendance." />
    </div>

    <RowDrawer :line-id="openId" :components="components" :can-edit="canEdit && period.status !== 'closed'"
      @close="openId = null" @changed="applyResponse" @remove="(l) => (removing = l)" />

    <AppModal :show="!!preview" title="Compute payroll" size="lg" @close="preview = null">
      <div v-if="preview" class="space-y-4 text-sm">
        <div v-if="!preview.gate.ok" class="rounded-lg border border-warning-100 bg-warning-50/60 p-3">
          <p class="font-medium text-warning-700">Attendance is not fully ready</p>
          <ul class="mt-1 list-disc pl-5 text-slate-700"><li v-for="i in preview.gate.issues" :key="i.code">{{ i.message }}</li></ul>
          <AppTextarea v-model="overrideReason" class="mt-3" label="Reason to compute anyway" required :error="errors.override_reason" placeholder="e.g. HR confirmed the DTR is final" />
        </div>
        <p v-if="period.status === 'draft'" class="text-slate-700">This builds the payroll for every Plantilla employee on the roster. Nothing is overwritten.</p>
        <template v-else>
          <p class="text-slate-700">{{ [preview.created ? `${preview.created} employee(s) will be added` : '', preview.removed ? `${preview.removed} will be removed` : '', preview.diffs.length ? `${preview.diffs.length} computed amount(s) will change` : ''].filter(Boolean).join(', ') || 'Nothing computed would change' }}. Hand entries and overrides are kept.</p>
          <ul v-if="preview.diffs.length" class="max-h-48 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
            <li v-for="(d, i) in preview.diffs.slice(0, 50)" :key="i" class="flex items-center justify-between gap-2 px-3 py-1.5 text-xs">
              <span class="truncate text-slate-700">{{ d.name }} · {{ d.code }}</span>
              <span class="shrink-0 tabular-nums text-slate-500">{{ peso(d.from) }} → <span class="font-medium text-slate-900">{{ peso(d.to) }}</span></span>
            </li>
          </ul>
        </template>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="preview = null">Cancel</AppButton>
          <AppButton :loading="isSubmitting" :disabled="!preview.gate.ok && overrideReason.trim().length < 5" @click="runCompute">{{ period.status === 'draft' ? 'Compute' : 'Apply changes' }}</AppButton>
        </div>
      </div>
    </AppModal>

    <AppModal :show="!!pending" title="Override a computed amount" size="md" @close="pending = null">
      <form v-if="pending" class="space-y-3 text-sm" @submit.prevent="send(pending.line, pending.comp, pending.value, note)">
        <p class="text-slate-700">{{ pending.comp.label }} for <strong>{{ pending.line.name }}</strong> is computed by rule. Change it to <strong>{{ peso(pending.value) }}</strong>?</p>
        <AppTextarea v-model="note" label="Reason" required placeholder="e.g. Per GSIS statement" />
        <div class="flex justify-end gap-2"><AppButton type="button" variant="secondary" @click="pending = null">Cancel</AppButton><AppButton type="submit" :disabled="!note.trim()">Override</AppButton></div>
      </form>
    </AppModal>

    <AppModal :show="!!removing" title="Remove from this payroll" size="md" @close="removing = null">
      <form v-if="removing" class="space-y-3 text-sm" @submit.prevent="removeConfirm">
        <p class="text-slate-700">Remove <strong>{{ removing.name }}</strong> from the {{ MONTHS[period.month] }} payroll? They stay out when you refresh, until you add them back.</p>
        <AppTextarea v-model="removeReason" label="Reason" required :error="errors.reason" />
        <div class="flex justify-end gap-2"><AppButton type="button" variant="secondary" @click="removing = null">Cancel</AppButton><AppButton type="submit" variant="danger" :loading="isSubmitting" :disabled="removeReason.trim().length < 3">Remove</AppButton></div>
      </form>
    </AppModal>
  </AdminLayout>
</template>
