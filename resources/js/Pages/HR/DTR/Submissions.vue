<script setup>
import { ref, reactive, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import AppSelect from '@/Components/AppSelect.vue'
import SearchInput from '@/Components/SearchInput.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { confirmAction } from '@/Composables/useConfirm.js'
import { CheckCircleIcon, XCircleIcon, Cog6ToothIcon, BellAlertIcon, LockClosedIcon, LockOpenIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  rows: { type: Array, default: () => [] },
  counts: { type: Object, default: () => ({}) },
  settings: { type: Object, default: () => ({}) },
  canManage: Boolean,
  group: { type: String, default: null },
})

const PER_PAGE = 15

const STATES = {
  not_due:   { label: 'Not due',      color: 'slate' },
  due:       { label: 'Due soon',     color: 'amber' },
  overdue:   { label: 'Overdue',      color: 'red' },
  submitted: { label: 'For approval', color: 'blue' },
  approved:  { label: 'Approved',     color: 'green' },
  returned:  { label: 'Returned',     color: 'orange' },
  locked:    { label: 'Locked',       color: 'purple' },
}
const PRINTED = {
  not_filed:           { label: 'Not filed',          color: 'slate' },
  with_unit_head:      { label: 'Unit Head',          color: 'blue' },
  with_division_chief: { label: 'Division Chief',     color: 'blue' },
  with_ocd:            { label: 'OCD',                color: 'blue' },
  at_hr:               { label: 'At HR',              color: 'indigo' },
  completed:           { label: 'Completed',          color: 'green' },
  returned:            { label: 'Returned',           color: 'orange' },
  rejected:            { label: 'Rejected',           color: 'red' },
  in_transit:          { label: 'In transit',         color: 'blue' },
}
const GROUPS = { plantilla: 'Plantilla', non_plantilla: 'Non-plantilla (COS)' }

const search = ref('')
const stateFilter = ref('')
const groupFilter = ref(props.group ?? '')
const page = ref(1)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.rows.filter(r =>
    (!stateFilter.value || r.state === stateFilter.value) &&
    (!groupFilter.value || r.group === groupFilter.value) &&
    (!q || r.name.toLowerCase().includes(q) || (r.division ?? '').toLowerCase().includes(q))
  )
})
watch([search, stateFilter, groupFilter], () => { page.value = 1 })

const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))

const fmtDateTime = (d) => d ? new Date(d.replace(' ', 'T')).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—'
const fmt = (d) => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—'
const todayStr = (() => { const n = new Date(); return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}` })()

const inertia = usePage()
const flashSuccess = computed(() => inertia.props.flash?.success)
const flashError = computed(() => inertia.props.flash?.error)

const busy = ref(false)
function post(url, data = {}, opts = {}) {
  busy.value = true
  router.post(url, data, { preserveScroll: true, ...opts, onFinish: () => { busy.value = false; opts.onFinish?.() } })
}

// ── Row actions ───────────────────────────────────────────────────────────────
async function approve(r) {
  if (!(await confirmAction({ title: 'Approve penned entries?', text: `${r.name}: ${fmt(r.last_from)} – ${fmt(r.last_to)}`, confirmText: 'Approve' }))) return
  post(route('hr.dtr-submissions.approve', r.submission_id))
}

function remind(r) {
  post(route('hr.dtr-submissions.remind'), { user_id: r.user_id })
}

async function remindAll() {
  if (!(await confirmAction({ title: 'Remind everyone not submitted?', text: 'Sends a reminder to every employee who is due or overdue (once per day each).', confirmText: 'Send reminders' }))) return
  post(route('hr.dtr-submissions.remind'))
}

// Reason modal (unlock / return)
const reasonModal = reactive({ open: false, title: '', submissionId: null, reason: '', error: '' })
function openUnlock(r) {
  reasonModal.open = true
  reasonModal.submissionId = r.locked_id ?? r.submission_id
  reasonModal.title = r.locked ? `Unlock ${r.name}` : `Return ${r.name}'s DTR for correction`
  reasonModal.reason = ''
  reasonModal.error = ''
}
function openReturn(r) {
  reasonModal.open = true
  reasonModal.submissionId = r.submission_id
  reasonModal.title = `Return ${r.name}'s DTR for correction`
  reasonModal.reason = ''
  reasonModal.error = ''
}
function submitReason() {
  if (reasonModal.reason.trim().length < 5) { reasonModal.error = 'Give a reason (at least 5 characters).'; return }
  post(route('hr.dtr-submissions.unlock', reasonModal.submissionId), { reason: reasonModal.reason }, { onSuccess: () => { reasonModal.open = false } })
}

// Lock modal
const lockModal = reactive({ open: false, row: null, from: '', to: '', reason: '' })
function openLock(r) {
  Object.assign(lockModal, { open: true, row: r, from: r.period_from, to: r.period_to, reason: '' })
}
function submitLock() {
  post(route('hr.dtr-submissions.lock'), {
    user_id: lockModal.row.user_id, date_from: lockModal.from, date_to: lockModal.to, reason: lockModal.reason || null,
  }, { onSuccess: () => { lockModal.open = false } })
}

// Adjust range modal
const adjustModal = reactive({ open: false, row: null, from: '', to: '' })
function openAdjust(r) {
  Object.assign(adjustModal, { open: true, row: r, from: r.last_from, to: r.last_to })
}
function submitAdjust() {
  busy.value = true
  router.patch(route('hr.dtr-submissions.adjust', adjustModal.row.submission_id), { date_from: adjustModal.from, date_to: adjustModal.to }, {
    preserveScroll: true, onSuccess: () => { adjustModal.open = false }, onFinish: () => { busy.value = false },
  })
}

// Receipt modal (HR notes when the physical printed DTR arrived)
const receiptModal = reactive({ open: false, row: null, at: '', complete: true, note: '', error: '' })
function nowLocal() {
  const n = new Date()
  return `${todayStr}T${String(n.getHours()).padStart(2, '0')}:${String(n.getMinutes()).padStart(2, '0')}`
}
function openReceipt(r) {
  Object.assign(receiptModal, {
    open: true, row: r, error: '',
    at: r.printed_received_at ? r.printed_received_at.replace(' ', 'T').slice(0, 16) : nowLocal(),
    complete: r.printed_attachments_complete ?? true, note: r.printed_receipt_note ?? '',
  })
}
function submitReceipt() {
  if (!receiptModal.at) { receiptModal.error = 'Enter the date and time received.'; return }
  post(route('hr.dtr-submissions.printed-receipt', receiptModal.row.printed_submission_id), {
    received_at: receiptModal.at.replace('T', ' '), attachments_complete: receiptModal.complete, note: receiptModal.note || null,
  }, { onSuccess: () => { receiptModal.open = false } })
}
async function clearReceipt(r) {
  if (!(await confirmAction({ title: 'Clear the recorded receipt?', text: `${r.name}: the date and time received will be removed.`, confirmText: 'Clear receipt' }))) return
  busy.value = true
  router.delete(route('hr.dtr-submissions.printed-receipt.clear', r.printed_submission_id), { preserveScroll: true, onFinish: () => { busy.value = false } })
}

// ── Bulk lock / unlock ───────────────────────────────────────────────────────
const bulk = reactive({ open: false, mode: 'lock', group: 'non_plantilla', from: '', to: '', reason: '', count: null, checking: false, error: '' })
function openBulk(mode) {
  Object.assign(bulk, { open: true, mode, count: null, error: '', reason: '', from: '', to: todayStr })
}
watch(() => [bulk.group, bulk.from, bulk.to, bulk.mode], () => { bulk.count = null })

async function checkBulk() {
  bulk.error = ''
  if (!bulk.from || !bulk.to) { bulk.error = 'Choose the period dates first.'; return }
  bulk.checking = true
  try {
    const url = route(bulk.mode === 'lock' ? 'hr.dtr-submissions.bulk-lock' : 'hr.dtr-submissions.bulk-unlock')
    const { data } = await axios.post(url, { group: bulk.group, date_from: bulk.from, date_to: bulk.to, dry_run: true })
    bulk.count = data.count
  } catch (e) {
    bulk.error = e.response?.data?.message ?? 'Could not check how many employees this affects.'
  } finally {
    bulk.checking = false
  }
}
function confirmBulk() {
  if (bulk.mode === 'unlock' && bulk.reason.trim().length < 5) { bulk.error = 'Give a reason for unlocking (at least 5 characters).'; return }
  const url = route(bulk.mode === 'lock' ? 'hr.dtr-submissions.bulk-lock' : 'hr.dtr-submissions.bulk-unlock')
  post(url, { group: bulk.group, date_from: bulk.from, date_to: bulk.to, reason: bulk.reason || undefined }, { onSuccess: () => { bulk.open = false } })
}

// ── Settings ──────────────────────────────────────────────────────────────────
const showSettings = ref(false)
const settingsForm = reactive(Object.fromEntries(['plantilla', 'non_plantilla'].map(g => [g, {
  due_days_after_period_end: props.settings[g]?.due_days_after_period_end ?? 5,
  expected_cycle_days: props.settings[g]?.expected_cycle_days ?? 15,
  auto_lock_working_days: props.settings[g]?.auto_lock_working_days ?? 7,
  required_from: (props.settings[g]?.required_from ?? '2026-11-01').slice(0, 10),
}])))
function saveSettings(g) {
  busy.value = true
  router.put(route('hr.dtr-submissions.settings', g), settingsForm[g], { preserveScroll: true, onFinish: () => { busy.value = false } })
}

const inputCls = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const thCls = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap'
</script>

<template>
  <Head title="DTR Submissions" />
  <AdminLayout title="DTR Submissions">
    <div class="space-y-6">
      <AppPageHeader title="DTR Submissions" subtitle="Who has submitted their DTR for the current period, and who still has not.">
        <template v-if="canManage" #actions>
          <AppButton variant="secondary" @click="showSettings = !showSettings"><Cog6ToothIcon class="h-4 w-4" />Settings</AppButton>
          <AppButton variant="secondary" :disabled="busy" @click="remindAll"><BellAlertIcon class="h-4 w-4" />Remind all not submitted</AppButton>
          <AppButton variant="secondary" @click="openBulk('unlock')"><LockOpenIcon class="h-4 w-4" />Unlock all</AppButton>
          <AppButton @click="openBulk('lock')"><LockClosedIcon class="h-4 w-4" />Lock all</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="flashSuccess" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ flashSuccess }}
      </div>
      <div v-if="flashError" class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <XCircleIcon class="h-4 w-4 shrink-0" />{{ flashError }}
      </div>

      <!-- Settings (HR only) -->
      <div v-if="canManage && showSettings" class="grid gap-4 md:grid-cols-2">
        <div v-for="(label, g) in GROUPS" :key="g" class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
          <h2 class="font-heading text-sm font-semibold text-slate-800">{{ label }}</h2>
          <div class="mt-3 grid grid-cols-2 gap-3">
            <label class="text-xs text-slate-600">Due (days after period end)
              <input v-model.number="settingsForm[g].due_days_after_period_end" type="number" min="0" max="60" :class="inputCls" />
            </label>
            <label v-if="g === 'non_plantilla'" class="text-xs text-slate-600">Expected cycle (days)
              <input v-model.number="settingsForm[g].expected_cycle_days" type="number" min="1" max="31" :class="inputCls" />
            </label>
            <label class="text-xs text-slate-600">Auto-lock (working days after)
              <input v-model.number="settingsForm[g].auto_lock_working_days" type="number" min="1" max="30" :class="inputCls" />
            </label>
            <label class="text-xs text-slate-600">Required from
              <input v-model="settingsForm[g].required_from" type="date" :class="inputCls" />
            </label>
          </div>
          <div class="mt-4 flex justify-end"><AppButton :disabled="busy" @click="saveSettings(g)">Save</AppButton></div>
        </div>
      </div>

      <!-- State chips -->
      <div class="flex flex-wrap gap-2">
        <button type="button" :class="['rounded-full px-3 py-1 text-xs font-medium ring-1 transition-colors', !stateFilter ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50']" @click="stateFilter = ''">
          All <span class="tabular-nums">{{ rows.length }}</span>
        </button>
        <button v-for="(m, key) in STATES" :key="key" type="button"
          :class="['rounded-full px-3 py-1 text-xs font-medium ring-1 transition-colors', stateFilter === key ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50']"
          @click="stateFilter = stateFilter === key ? '' : key">
          {{ m.label }} <span class="tabular-nums">{{ counts[key] ?? 0 }}</span>
        </button>
      </div>

      <div class="flex flex-wrap items-center gap-3">
        <SearchInput v-model="search" placeholder="Search name or division…" />
        <AppSelect v-model="groupFilter" placeholder="All employee groups" class="min-w-[200px]">
          <option v-for="(label, g) in GROUPS" :key="g" :value="g">{{ label }}</option>
        </AppSelect>
      </div>

      <AppTable :is-empty="!filtered.length" :skeleton-cols="9">
        <template #head>
          <tr>
            <th :class="thCls">Employee</th>
            <th :class="thCls">Period</th>
            <th :class="thCls">Covered through</th>
            <th :class="thCls">Due</th>
            <th :class="thCls">Status</th>
            <th :class="thCls">Late / overdue</th>
            <th :class="thCls">Printed DTR</th>
            <th :class="thCls">Received by HR</th>
            <th v-if="canManage" :class="thCls + ' text-right'">Actions</th>
          </tr>
        </template>

        <tr v-for="r in displayed" :key="r.user_id" class="hover:bg-indigo-50/30 transition-colors">
          <td class="px-4 py-3">
            <div class="font-medium text-slate-800 leading-tight">{{ r.name }}</div>
            <div class="mt-0.5 text-xs text-slate-400">{{ r.emp_category }}<span v-if="r.division"> · {{ r.division }}</span></div>
          </td>
          <td class="px-4 py-3 text-sm text-slate-600 whitespace-nowrap">
            {{ fmt(r.period_from) }} – {{ fmt(r.period_to) }}
            <span v-if="r.group === 'non_plantilla'" class="block text-[11px] text-slate-400">expected cut-off</span>
          </td>
          <td class="px-4 py-3 text-sm text-slate-600 whitespace-nowrap">{{ fmt(r.covered_through) }}</td>
          <td class="px-4 py-3 text-sm text-slate-600 whitespace-nowrap">{{ fmt(r.due_date) }}</td>
          <td class="px-4 py-3">
            <AppBadge :color="STATES[r.state].color">{{ STATES[r.state].label }}</AppBadge>
            <span v-if="r.pending_review && r.state !== 'submitted'" class="ml-1 text-[11px] text-blue-600">+ 1 for approval</span>
          </td>
          <td class="px-4 py-3 text-sm tabular-nums">
            <span v-if="r.days_overdue > 0" class="font-medium text-red-600">{{ r.days_overdue }} d overdue</span>
            <span v-else-if="r.late_days > 0" class="text-amber-600">submitted {{ r.late_days }} d late</span>
            <span v-else class="text-slate-300">—</span>
          </td>
          <td class="px-4 py-3">
            <template v-if="r.printed_stage">
              <AppBadge :color="PRINTED[r.printed_stage]?.color ?? 'slate'">{{ PRINTED[r.printed_stage]?.label ?? r.printed_stage }}</AppBadge>
              <div v-if="r.printed_holder" class="mt-0.5 text-xs text-slate-500">{{ r.printed_holder }}</div>
              <div v-if="r.printed_stalled_days > 0" class="text-xs font-medium text-red-600">{{ r.printed_stalled_days }} d waiting</div>
              <a v-if="r.printed_document_id" :href="route('document-tracking.show', r.printed_document_id)" class="text-[11px] text-indigo-600 hover:text-indigo-800">{{ r.printed_tracking_no }}</a>
            </template>
            <span v-else class="text-slate-300">—</span>
          </td>
          <td class="px-4 py-3 text-sm">
            <template v-if="r.printed_received_at">
              <div class="text-slate-700">{{ fmtDateTime(r.printed_received_at) }}</div>
              <div class="text-xs" :class="r.printed_attachments_complete ? 'text-success-600' : 'text-amber-600'">
                {{ r.printed_attachments_complete ? 'Attachments complete' : 'Attachments incomplete' }}
              </div>
            </template>
            <span v-else class="text-slate-300">—</span>
          </td>
          <td v-if="canManage" class="px-4 py-3">
            <div class="flex flex-wrap justify-end gap-1.5">
              <AppButton v-if="r.printed_document_id" size="sm" variant="secondary" @click="openReceipt(r)">{{ r.printed_received_at ? 'Edit receipt' : 'Record receipt' }}</AppButton>
              <AppButton v-if="r.printed_received_at" size="sm" variant="ghost" :disabled="busy" @click="clearReceipt(r)">Clear</AppButton>
              <AppButton v-if="r.pending_review" size="sm" :disabled="busy" @click="approve(r)">Approve</AppButton>
              <AppButton v-if="r.pending_review" size="sm" variant="secondary" @click="openAdjust(r)">Adjust</AppButton>
              <AppButton v-if="r.pending_review" size="sm" variant="secondary" @click="openReturn(r)">Return</AppButton>
              <AppButton v-if="r.locked" size="sm" variant="secondary" @click="openUnlock(r)">Unlock</AppButton>
              <AppButton v-else-if="!['submitted', 'approved'].includes(r.state)" size="sm" variant="secondary" @click="openLock(r)">Lock</AppButton>
              <AppButton v-if="['due', 'overdue'].includes(r.state)" size="sm" variant="secondary" :disabled="busy" @click="remind(r)">Remind</AppButton>
            </div>
          </td>
        </tr>

        <template #empty>
          <div class="px-4 py-10 text-center text-sm text-slate-500">No employees match these filters.</div>
        </template>
      </AppTable>

      <PaginationControl v-if="filtered.length > PER_PAGE" :current-page="page" :total-pages="totalPages" :total="filtered.length" :per-page="PER_PAGE"
        @prev="page--" @next="page++" @page="page = $event" />
    </div>

    <!-- Unlock / return -->
    <AppModal :show="reasonModal.open" :title="reasonModal.title" size="md" @close="reasonModal.open = false">
      <label class="block text-xs font-medium text-slate-600">Reason (the employee will see it)
        <textarea v-model="reasonModal.reason" rows="3" maxlength="255" :class="inputCls + ' mt-1'" />
      </label>
      <p v-if="reasonModal.error" class="mt-1 text-xs text-red-600">{{ reasonModal.error }}</p>
      <template #footer>
        <AppButton variant="secondary" @click="reasonModal.open = false">Cancel</AppButton>
        <AppButton :disabled="busy" @click="submitReason">Confirm</AppButton>
      </template>
    </AppModal>

    <!-- Lock one -->
    <AppModal :show="lockModal.open" :title="`Lock ${lockModal.row?.name ?? ''}`" size="md" @close="lockModal.open = false">
      <p class="text-sm text-slate-500">The employee can no longer edit penned entries or submit this period until you unlock it.</p>
      <div class="mt-3 grid grid-cols-2 gap-3">
        <label class="text-xs text-slate-600">From<input v-model="lockModal.from" type="date" :class="inputCls" /></label>
        <label class="text-xs text-slate-600">To<input v-model="lockModal.to" type="date" :class="inputCls" /></label>
      </div>
      <label class="mt-3 block text-xs text-slate-600">Reason (optional)<input v-model="lockModal.reason" maxlength="255" :class="inputCls" /></label>
      <template #footer>
        <AppButton variant="secondary" @click="lockModal.open = false">Cancel</AppButton>
        <AppButton :disabled="busy" @click="submitLock">Lock period</AppButton>
      </template>
    </AppModal>

    <!-- Adjust range -->
    <AppModal :show="adjustModal.open" :title="`Adjust range: ${adjustModal.row?.name ?? ''}`" size="md" @close="adjustModal.open = false">
      <div class="grid grid-cols-2 gap-3">
        <label class="text-xs text-slate-600">From<input v-model="adjustModal.from" type="date" :class="inputCls" /></label>
        <label class="text-xs text-slate-600">To<input v-model="adjustModal.to" type="date" :class="inputCls" /></label>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="adjustModal.open = false">Cancel</AppButton>
        <AppButton :disabled="busy" @click="submitAdjust">Save range</AppButton>
      </template>
    </AppModal>

    <!-- Record receipt of the printed DTR -->
    <AppModal :show="receiptModal.open" :title="`Printed DTR received: ${receiptModal.row?.name ?? ''}`" size="md" @close="receiptModal.open = false">
      <label class="block text-xs text-slate-600">Date and time received
        <input v-model="receiptModal.at" type="datetime-local" :max="nowLocal()" :class="inputCls" />
      </label>
      <label class="mt-3 flex items-center gap-2 text-sm text-slate-700">
        <input v-model="receiptModal.complete" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        The printed DTR came with all its attachments
      </label>
      <label class="mt-3 block text-xs text-slate-600">Note (optional)<input v-model="receiptModal.note" maxlength="255" :class="inputCls" /></label>
      <p v-if="receiptModal.error" class="mt-2 text-xs text-red-600">{{ receiptModal.error }}</p>
      <template #footer>
        <AppButton variant="secondary" @click="receiptModal.open = false">Cancel</AppButton>
        <AppButton :disabled="busy" @click="submitReceipt">Save receipt</AppButton>
      </template>
    </AppModal>

    <!-- Bulk lock / unlock -->
    <AppModal :show="bulk.open" :title="bulk.mode === 'lock' ? 'Lock all for a period' : 'Unlock all for a period'" size="md" @close="bulk.open = false">
      <AppSelect v-model="bulk.group" label="Employee group">
        <option v-for="(label, g) in GROUPS" :key="g" :value="g">{{ label }}</option>
      </AppSelect>
      <div class="mt-3 grid grid-cols-2 gap-3">
        <label class="text-xs text-slate-600">Period from<input v-model="bulk.from" type="date" :class="inputCls" /></label>
        <label class="text-xs text-slate-600">Period to<input v-model="bulk.to" type="date" :class="inputCls" /></label>
      </div>
      <label v-if="bulk.mode === 'unlock'" class="mt-3 block text-xs text-slate-600">Reason (required)
        <input v-model="bulk.reason" maxlength="255" :class="inputCls" />
      </label>
      <p v-if="bulk.error" class="mt-2 text-xs text-red-600">{{ bulk.error }}</p>
      <p v-if="bulk.count !== null" class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
        This will {{ bulk.mode }} <strong>{{ bulk.count }}</strong> {{ bulk.mode === 'lock' ? 'employee(s)' : 'period(s)' }}.
      </p>
      <template #footer>
        <AppButton variant="secondary" @click="bulk.open = false">Cancel</AppButton>
        <AppButton v-if="bulk.count === null" :disabled="bulk.checking" @click="checkBulk">{{ bulk.checking ? 'Checking…' : 'Check who is affected' }}</AppButton>
        <AppButton v-else :disabled="busy || bulk.count === 0" @click="confirmBulk">{{ bulk.mode === 'lock' ? 'Lock them' : 'Unlock them' }}</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
