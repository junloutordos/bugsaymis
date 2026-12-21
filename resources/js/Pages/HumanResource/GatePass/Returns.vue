<script setup>
import { ref, computed, reactive, watch } from 'vue'
import { Head, router, usePage, useForm } from '@inertiajs/vue3'
import {
  Cog6ToothIcon, BellAlertIcon, DocumentArrowDownIcon, TableCellsIcon, ArrowUturnLeftIcon,
  CheckCircleIcon, ShieldCheckIcon, ShieldExclamationIcon, MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import ReturnStatTiles from '@/Components/GatePass/ReturnStatTiles.vue'
import ReturnEmployeeRow from '@/Components/GatePass/ReturnEmployeeRow.vue'
import ReturnSettingsPanel from '@/Components/GatePass/ReturnSettingsPanel.vue'
import { fmtDate, plural } from '@/Components/GatePass/returnFormat'
import { confirmAction, notifyError, errorMessage } from '@/Composables/useConfirm'

const props = defineProps({
  report: { type: Object, required: true },
  filters: { type: Object, required: true },
  settings: { type: Object, required: true },
  divisions: { type: Array, default: () => [] },
})

const page = usePage()
const ownId = computed(() => page.props.auth?.user?.id ?? null)

// ── Filters ────────────────────────────────────────────────────────────────
const categories = [
  { value: '', label: 'All employees' },
  { value: 'plantilla', label: 'All Plantilla' },
  { value: 'Plantilla Teaching', label: 'Plantilla Teaching' },
  { value: 'Plantilla Non-Teaching', label: 'Plantilla Non-Teaching' },
  { value: 'non_plantilla', label: 'All COS' },
  { value: 'COS Teaching', label: 'COS Teaching' },
  { value: 'COS Non Teaching', label: 'COS Non Teaching' },
]
const form = reactive({
  from: props.filters.from,
  to: props.filters.to,
  category: props.filters.category ?? '',
  division_id: props.filters.division_id ?? '',
  search: props.filters.search ?? '',
})
const month = ref(props.filters.from.slice(0, 7))
const query = () => Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null))
const apply = () => router.get(route('gatepass.returns.index'), query(), { preserveState: true, preserveScroll: true, replace: true })

function pickMonth() {
  if (!month.value) return
  const [y, m] = month.value.split('-').map(Number)
  form.from = `${month.value}-01`
  form.to = `${month.value}-${String(new Date(y, m, 0).getDate()).padStart(2, '0')}`
  apply()
}
const exportUrl = (format) => route('gatepass.returns.export', { format, ...props.filters })

// ── Selection and reminders ────────────────────────────────────────────────
const selected = ref([])
const employees = computed(() => props.report.employees)
const remindable = computed(() => employees.value.filter(e => e.overdue_count))
const allSelected = computed(() => employees.value.length > 0 && selected.value.length === employees.value.length)
watch(employees, (rows) => { selected.value = selected.value.filter(id => rows.some(e => e.user_id === id)) })

const toggle = (id) => { selected.value = selected.value.includes(id) ? selected.value.filter(i => i !== id) : [...selected.value, id] }
const toggleAll = () => { selected.value = allSelected.value ? [] : employees.value.map(e => e.user_id) }

const recipients = ref([])
const sending = ref(false)
const preview = (ids) => {
  recipients.value = remindable.value.filter(e => ids.includes(e.user_id))
}
const previewBulk = () => preview(selected.value.length ? selected.value : remindable.value.map(e => e.user_id))

function sendReminders() {
  router.post(route('gatepass.returns.remind'), {
    user_ids: recipients.value.map(e => e.user_id), from: props.filters.from, to: props.filters.to,
  }, {
    preserveScroll: true,
    onStart: () => { sending.value = true },
    onFinish: () => { sending.value = false },
    onSuccess: () => { recipients.value = []; selected.value = [] },
  })
}

// ── Record actual time (same endpoint as the Gate Pass list) ───────────────
const recording = ref(null)
const times = reactive({ actual_timeout: '', actual_timein: '' })
const saving = ref(false)

function openRecord(employee, pass) {
  recording.value = { employee, pass }
  times.actual_timeout = ''
  times.actual_timein = ''
}

async function saveTimes() {
  if (saving.value || !times.actual_timeout) return
  saving.value = true
  try {
    const res = await fetch(route('gatepass.update', recording.value.pass.gatepass_id), {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
      },
      body: JSON.stringify(times),
    })
    if (res.ok) {
      recording.value = null
      router.reload({ only: ['report'] })
    } else {
      notifyError(errorMessage({ data: await res.json().catch(() => ({})) }, 'Save failed'), 'Could not save')
    }
  } catch (e) { notifyError(e.message || 'Save failed', 'Could not save') }
  finally { saving.value = false }
}

// ── Not used / waive / release ─────────────────────────────────────────────
const reasonFor = ref(null) // { kind: 'waived' | 'release', employee, pass? }
const reasonForm = useForm({ reason: '' })

async function resolve(employee, pass, resolution) {
  if (resolution === 'waived') {
    reasonForm.reset(); reasonForm.clearErrors()
    reasonFor.value = { kind: 'waived', employee, pass }
    return
  }
  const ok = await confirmAction({ title: 'Mark as not used?', text: `${employee.name} did not use gate pass ${pass.controlno}. Nothing will be deducted.`, confirmText: 'Mark not used' })
  if (ok) router.post(route('gatepass.returns.resolve', pass.gatepass_id), { resolution }, { preserveScroll: true })
}

function openRelease(employee) {
  reasonForm.reset(); reasonForm.clearErrors()
  reasonFor.value = { kind: 'release', employee }
}

function submitReason() {
  const target = reasonFor.value
  const done = { preserveScroll: true, onSuccess: () => { reasonFor.value = null } }
  if (target.kind === 'release') {
    reasonForm.transform(d => ({ ...d, user_id: target.employee.user_id })).post(route('gatepass.returns.release'), done)
  } else {
    reasonForm.transform(d => ({ ...d, resolution: 'waived' })).post(route('gatepass.returns.resolve', target.pass.gatepass_id), done)
  }
}

const undo = async (pass) => {
  if (!await confirmAction({ title: 'Undo this resolution?', text: 'The gate pass goes back to not received.', confirmText: 'Undo' })) return
  router.delete(route('gatepass.returns.unresolve', pass.gatepass_id), { preserveScroll: true })
}

const settingsOpen = ref(false)
</script>

<template>
  <Head title="Gate Pass Returns" />
  <AdminLayout title="Gate Pass Returns">
    <div class="space-y-5">
      <AppPageHeader title="Gate Pass Returns" subtitle="Approved gate passes HR has not received back."
                     :breadcrumb="[{ label: 'Gate Pass', href: route('gatepass.index') }, { label: 'Returns' }]">
        <template #actions>
          <AppButton as="a" variant="secondary" :href="exportUrl('pdf')" target="_blank"><DocumentArrowDownIcon class="h-4 w-4" />PDF</AppButton>
          <AppButton as="a" variant="secondary" :href="exportUrl('xlsx')"><TableCellsIcon class="h-4 w-4" />Excel</AppButton>
          <AppButton variant="secondary" @click="settingsOpen = true"><Cog6ToothIcon class="h-4 w-4" />Settings</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success" role="status" class="flex items-center gap-2 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>

      <div :class="['flex items-center gap-2 rounded-lg px-4 py-2.5 text-sm ring-1', settings.block_enabled ? 'bg-indigo-50 text-indigo-800 ring-indigo-100' : 'bg-slate-50 text-slate-600 ring-slate-200']">
        <component :is="settings.block_enabled ? ShieldCheckIcon : ShieldExclamationIcon" class="h-4 w-4 shrink-0" aria-hidden="true" />
        <p v-if="settings.block_enabled">DTR printing is held for passes dated from {{ fmtDate(settings.tracking_from) }}.</p>
        <p v-else>DTR printing is not being held. Turn it on in Settings once the older passes are settled.</p>
      </div>

      <form class="grid gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70 sm:grid-cols-2 lg:grid-cols-6" @submit.prevent="apply">
        <label class="block"><span class="app-label">Month</span><input v-model="month" type="month" class="app-input" @change="pickMonth" /></label>
        <label class="block"><span class="app-label">From</span><input v-model="form.from" type="date" :max="form.to" class="app-input" /></label>
        <label class="block"><span class="app-label">To</span><input v-model="form.to" type="date" :min="form.from" class="app-input" /></label>
        <label class="block"><span class="app-label">Category</span>
          <select v-model="form.category" class="app-input"><option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option></select>
        </label>
        <label class="block"><span class="app-label">Division</span>
          <select v-model="form.division_id" class="app-input"><option value="">All divisions</option><option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.division_name }}</option></select>
        </label>
        <label class="block"><span class="app-label">Employee</span>
          <span class="flex gap-2">
            <input v-model="form.search" type="search" placeholder="Name" class="app-input min-w-0" />
            <AppButton type="submit" aria-label="Apply filters"><MagnifyingGlassIcon class="h-4 w-4" /></AppButton>
          </span>
        </label>
      </form>

      <ReturnStatTiles :stats="report.stats" />

      <section class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <div v-if="employees.length" class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 sm:px-5">
          <label class="flex items-center gap-3 text-sm font-medium text-slate-700">
            <input type="checkbox" :checked="allSelected" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="toggleAll" />
            {{ selected.length ? `${selected.length} selected` : 'Select all' }}
          </label>
          <AppButton size="sm" :disabled="!remindable.length" @click="previewBulk">
            <BellAlertIcon class="h-3.5 w-3.5" />{{ selected.length ? 'Remind selected' : 'Remind all' }}
          </AppButton>
        </div>
        <ul v-if="employees.length" class="divide-y divide-slate-100">
          <ReturnEmployeeRow v-for="e in employees" :key="e.user_id" :employee="e" :selected="selected.includes(e.user_id)"
                             :block-on="settings.block_enabled" :own-id="ownId"
                             @toggle="toggle(e.user_id)" @remind="preview([e.user_id])" @release="openRelease(e)"
                             @record="(p) => openRecord(e, p)" @resolve="(p, kind) => resolve(e, p, kind)" />
        </ul>
        <div v-else class="px-6 py-14 text-center">
          <CheckCircleIcon class="mx-auto h-10 w-10 text-success-600" aria-hidden="true" />
          <p class="mt-3 font-heading text-base font-semibold text-slate-900">Nothing outstanding</p>
          <p class="mt-1 text-sm text-slate-500">Every approved gate pass in this period has been returned.</p>
        </div>
      </section>

      <details v-if="report.resolved.length" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <summary class="cursor-pointer px-5 py-3.5 text-sm font-semibold text-slate-700">Not used or waived ({{ report.resolved.length }})</summary>
        <ul class="divide-y divide-slate-100 border-t border-slate-100">
          <li v-for="p in report.resolved" :key="p.gatepass_id" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
            <div class="min-w-0">
              <p class="text-sm font-medium text-slate-800">{{ p.name }} · {{ fmtDate(p.date) }}</p>
              <p class="text-xs text-slate-500">{{ p.controlno }} · {{ p.resolution === 'waived' ? 'Waived' : 'Not used' }}<template v-if="p.reason"> · {{ p.reason }}</template></p>
            </div>
            <AppButton size="sm" variant="secondary" @click="undo(p)"><ArrowUturnLeftIcon class="h-3.5 w-3.5" />Undo</AppButton>
          </li>
        </ul>
      </details>
    </div>

    <AppModal :show="recipients.length > 0" title="Send reminder" :subtitle="`${plural(recipients.length, 'employee')} will get an email and a notification.`" size="lg" @close="recipients = []">
      <ul class="max-h-72 divide-y divide-slate-100 overflow-y-auto rounded-lg ring-1 ring-slate-200/70">
        <li v-for="e in recipients" :key="e.user_id" class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
          <span class="truncate text-slate-800">{{ e.name }}</span>
          <span class="shrink-0 text-xs text-slate-500">{{ plural(e.overdue_count, 'pass', 'passes') }}</span>
        </li>
      </ul>
      <p class="mt-3 text-xs text-slate-500">Anyone already reminded today is skipped.</p>
      <template #footer>
        <AppButton variant="secondary" :disabled="sending" @click="recipients = []">Cancel</AppButton>
        <AppButton :loading="sending" @click="sendReminders">Send reminder</AppButton>
      </template>
    </AppModal>

    <AppModal :show="!!recording" title="Record actual time" :subtitle="recording ? `${recording.employee.name} — ${recording.pass.controlno}` : ''" size="sm" @close="recording = null">
      <div class="space-y-3">
        <div class="grid grid-cols-2 gap-3">
          <label class="block"><span class="app-label">Time out</span><input v-model="times.actual_timeout" type="time" class="app-input font-mono" /></label>
          <label class="block"><span class="app-label">Time in <span class="font-normal normal-case text-slate-400">(optional)</span></span><input v-model="times.actual_timein" type="time" class="app-input font-mono" /></label>
        </div>
        <p v-if="!times.actual_timein && recording?.pass.applied_in" class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
          Left blank, the applied time in <span class="font-mono font-semibold">{{ recording.pass.applied_in }}</span> counts as the return time.
        </p>
      </div>
      <template #footer>
        <AppButton variant="secondary" :disabled="saving" @click="recording = null">Cancel</AppButton>
        <AppButton :loading="saving" :disabled="!times.actual_timeout" @click="saveTimes">Save</AppButton>
      </template>
    </AppModal>

    <AppModal :show="!!reasonFor" :title="reasonFor?.kind === 'release' ? 'Release DTR for printing' : 'Waive gate pass'"
              :subtitle="reasonFor ? reasonFor.employee.name : ''" size="md" @close="reasonFor = null">
      <p class="text-sm text-slate-600">
        {{ reasonFor?.kind === 'release'
          ? 'The DTR will print, but these passes stay listed as unreturned and reminders continue.'
          : 'Use this when the slip will never come back, for example when it was lost.' }}
      </p>
      <label class="mt-3 block">
        <span class="app-label">Reason</span>
        <textarea v-model="reasonForm.reason" rows="3" maxlength="500" class="app-input"></textarea>
        <span v-if="reasonForm.errors.reason" class="mt-1 block text-xs text-rose-600">{{ reasonForm.errors.reason }}</span>
      </label>
      <template #footer>
        <AppButton variant="secondary" :disabled="reasonForm.processing" @click="reasonFor = null">Cancel</AppButton>
        <AppButton :loading="reasonForm.processing" :disabled="!reasonForm.reason" @click="submitReason">{{ reasonFor?.kind === 'release' ? 'Release' : 'Waive' }}</AppButton>
      </template>
    </AppModal>

    <ReturnSettingsPanel :show="settingsOpen" :settings="settings" @close="settingsOpen = false" />
  </AdminLayout>
</template>
