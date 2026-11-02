<script setup>
import { computed, ref, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import DateListInput from '@/Components/Planning/DateListInput.vue'
import { TH, TH_C, TH_END, TD } from '@/Composables/useTableClasses'
import { STATUS_META, KIND_LABEL, peso, fmtDates } from '@/Composables/planningFormat.js'
import {
  PlusIcon, ArrowUpTrayIcon, PencilSquareIcon, XCircleIcon, MagnifyingGlassIcon,
  CalendarDaysIcon, BanknotesIcon, TrophyIcon, CheckCircleIcon, ExclamationTriangleIcon, ArrowDownTrayIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  activities: Array, schoolYears: Array, schoolYearId: Number, offices: Array, employees: Array,
})

// ── Filters + local pagination ──────────────────────────────────────────────
const PER_PAGE = ref(15)
const q = ref('')
const kind = ref('')
const status = ref('')
const currentPage = ref(1)
watch([q, kind, status], () => { currentPage.value = 1 })

const filtered = computed(() => {
  const needle = q.value.trim().toLowerCase()
  return props.activities.filter((a) =>
    (!kind.value || a.kind === kind.value) &&
    (!status.value || a.status === status.value) &&
    (!needle || a.title.toLowerCase().includes(needle) || (a.proponent_name ?? '').toLowerCase().includes(needle)))
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed = computed(() => filtered.value.slice((currentPage.value - 1) * PER_PAGE.value, currentPage.value * PER_PAGE.value))

const live = computed(() => props.activities.filter((a) => a.status !== 'cancelled'))
const stats = computed(() => [
  { label: 'On the calendar', value: live.value.length, icon: CalendarDaysIcon },
  { label: 'Competitions', value: live.value.filter((a) => a.kind === 'competition').length, icon: TrophyIcon },
  { label: 'Programmed budget', value: peso(live.value.reduce((s, a) => s + a.budget, 0)), icon: BanknotesIcon },
])

function changeYear(id) { router.get(route('planning.calendar.manage'), { school_year_id: id }, { preserveState: false }) }

// ── Add / edit ──────────────────────────────────────────────────────────────
const showForm = ref(false)
const editing = ref(null)
const form = useForm({ title: '', kind: 'activity', dates: [], budget: '', proponent_id: '', office_id: '', allows_concurrent: false, remarks: '', school_year_id: props.schoolYearId })

function openForm(a = null) {
  editing.value = a
  form.clearErrors()
  form.defaults({
    title: a?.title ?? '', kind: a?.kind ?? 'activity', dates: [...(a?.dates ?? [])], budget: a?.budget ?? '',
    proponent_id: a?.proponent_id ? String(a.proponent_id) : '', office_id: a?.office_id ? String(a.office_id) : '',
    allows_concurrent: a?.allows_concurrent ?? false, remarks: a?.remarks ?? '', school_year_id: props.schoolYearId,
  }).reset()
  showForm.value = true
}

function submit() {
  const opts = { preserveScroll: true, onSuccess: () => { showForm.value = false } }
  editing.value
    ? form.put(route('planning.calendar.activities.update', editing.value.id), opts)
    : form.post(route('planning.calendar.activities.store'), opts)
}

// ── Cancel ──────────────────────────────────────────────────────────────────
const cancelTarget = ref(null)
const cancelForm = useForm({ reason: '' })
function submitCancel() {
  cancelForm.post(route('planning.calendar.activities.cancel', cancelTarget.value.id), {
    preserveScroll: true,
    onSuccess: () => { cancelTarget.value = null; cancelForm.reset() },
  })
}

// ── Import (file goes up as base64 JSON — Cloudflare blocks multipart) ──────
const showImport = ref(false)
const importFile = ref(null)
const preview = ref(null)
const importing = ref(false)
const importError = ref('')

function readFile(file) {
  return new Promise((resolve, reject) => {
    const r = new FileReader()
    r.onload = () => resolve(r.result)
    r.onerror = reject
    r.readAsDataURL(file)
  })
}

async function onFile(e) {
  const file = e.target.files?.[0]
  if (!file) return
  importError.value = ''
  preview.value = null
  importing.value = true
  try {
    importFile.value = { file_base64: await readFile(file), filename: file.name }
    const { data } = await axios.post(route('planning.calendar.import'), importFile.value)
    preview.value = data
  } catch (err) {
    importError.value = err.response?.data?.message ?? 'That file could not be read.'
  } finally { importing.value = false }
}

async function commitImport() {
  importing.value = true
  try {
    await axios.post(route('planning.calendar.import'), { ...importFile.value, commit: true })
    showImport.value = false
    preview.value = null
    router.reload({ preserveScroll: true })
  } catch (err) {
    importError.value = err.response?.data?.message ?? 'Import failed.'
    preview.value = err.response?.data?.rows ? err.response.data : preview.value
  } finally { importing.value = false }
}

function downloadTemplate() {
  const csv = 'title,kind,start,end,budget,proponent_email\nScience Fair,activity,2027-03-01,2027-03-03,15000,teacher@crc.pshs.edu.ph\nRegional Quiz Bee,competition,2027-03-10,,5000,\n'
  const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }))
  Object.assign(document.createElement('a'), { href: url, download: 'calendar-of-activities-template.csv' }).click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <Head title="Manage Calendar of Activities" />
  <AdminLayout title="Manage Calendar of Activities">
    <AppPageHeader title="Manage Calendar of Activities" subtitle="Encode the consolidated calendar from Operational Planning. Everyone sees titles and dates; budgets stay with Planning and Budget.">
      <template #actions>
        <AppButton variant="secondary" data-help="import" @click="showImport = true"><ArrowUpTrayIcon class="h-4 w-4" /> Import</AppButton>
        <AppButton data-help="add-entry" @click="openForm()"><PlusIcon class="h-4 w-4" /> Add entry</AppButton>
      </template>
    </AppPageHeader>

    <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3" data-help="summary">
      <div v-for="s in stats" :key="s.label" class="flex items-center gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
        <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><component :is="s.icon" class="h-5 w-5" /></span>
        <div>
          <p class="text-xs font-medium text-slate-500">{{ s.label }}</p>
          <p class="text-lg font-semibold tabular-nums text-slate-900">{{ s.value }}</p>
        </div>
      </div>
    </div>

    <div class="mb-4 flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70" data-help="filters">
      <div class="relative min-w-[14rem] flex-1">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input v-model="q" type="search" placeholder="Search title or proponent" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
      </div>
      <AppSelect :model-value="String(schoolYearId ?? '')" :show-blank="false" class="w-60" @update:model-value="changeYear">
        <option v-for="sy in schoolYears" :key="sy.id" :value="String(sy.id)">{{ sy.name }}{{ sy.is_current ? ' · now' : '' }}</option>
      </AppSelect>
      <AppSelect v-model="kind" placeholder="All kinds" class="w-40">
        <option v-for="(l, k) in KIND_LABEL" :key="k" :value="k">{{ l }}</option>
      </AppSelect>
      <AppSelect v-model="status" placeholder="All statuses" class="w-44">
        <option v-for="(m, k) in STATUS_META" :key="k" :value="k">{{ m.label }}</option>
      </AppSelect>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" data-help="table">
      <div class="overflow-x-auto">
        <table v-stack-table class="min-w-full divide-y divide-slate-100">
          <thead class="bg-slate-50/80">
            <tr>
              <th :class="TH">Activity / Competition</th>
              <th :class="TH">Date/s</th>
              <th :class="TH">Proponent</th>
              <th :class="TH_END">Budget</th>
              <th :class="TH_END">Available</th>
              <th :class="TH_C">Status</th>
              <th :class="TH_END"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="a in displayed" :key="a.id" :class="['transition-colors hover:bg-slate-50/60', a.status === 'cancelled' && 'opacity-60']">
              <td :class="TD">
                <div class="flex items-center gap-2">
                  <span class="font-medium text-slate-900" :class="a.status === 'cancelled' && 'line-through'">{{ a.title }}</span>
                  <AppBadge v-if="a.kind === 'competition'" color="purple">Competition</AppBadge>
                  <AppBadge v-if="a.allows_concurrent" color="slate">Concurrent OK</AppBadge>
                </div>
                <p v-if="a.office_name" class="mt-0.5 text-xs text-slate-400">{{ a.office_name }}</p>
              </td>
              <td :class="TD + ' whitespace-nowrap'">{{ fmtDates(a.dates) }}</td>
              <td :class="TD">{{ a.proponent_name ?? '—' }}</td>
              <td :class="TD + ' text-right tabular-nums'">{{ peso(a.budget) }}</td>
              <td :class="TD + ' text-right tabular-nums text-slate-500'">{{ peso(a.budget_remaining) }}</td>
              <td :class="TD + ' text-center'"><AppBadge :color="STATUS_META[a.status]?.color">{{ STATUS_META[a.status]?.label ?? a.status }}</AppBadge></td>
              <td :class="TD + ' text-right whitespace-nowrap'">
                <template v-if="a.status !== 'cancelled'">
                  <button class="rounded-md p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-indigo-600" title="Edit" @click="openForm(a)"><PencilSquareIcon class="h-4 w-4" /></button>
                  <button class="rounded-md p-1.5 text-slate-400 transition hover:bg-red-50 hover:text-red-600" title="Cancel entry" @click="cancelTarget = a"><XCircleIcon class="h-4 w-4" /></button>
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <EmptyState v-if="!displayed.length" :icon="CalendarDaysIcon" title="Nothing on the calendar yet" subtitle="Add an entry, or import the consolidated calendar from Planning." />
      <div class="border-t border-slate-100 px-4 py-3">
        <PaginationControl :current-page="currentPage" :total-pages="totalPages" @prev="currentPage--" @next="currentPage++" :per-page="PER_PAGE" :total="filtered.length" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1" />
      </div>
    </div>

    <!-- Add / edit -->
    <AppModal :show="showForm" :title="editing ? 'Edit calendar entry' : 'Add calendar entry'" subtitle="Budget is visible only to Planning, Budget and the proponent." size="2xl" @close="showForm = false">
      <form class="space-y-4" @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <div class="sm:col-span-2"><AppInput v-model="form.title" label="Activity / Competition title" required :error="form.errors.title" /></div>
          <AppSelect v-model="form.kind" label="Kind" :show-blank="false" :error="form.errors.kind">
            <option v-for="(l, k) in KIND_LABEL" :key="k" :value="k">{{ l }}</option>
          </AppSelect>
        </div>
        <DateListInput v-model="form.dates" :error="form.errors.dates" />
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <AppInput v-model="form.budget" type="number" step="0.01" min="0" label="Programmed budget (₱)" required :error="form.errors.budget" />
          <AppSelect v-model="form.proponent_id" label="Proponent (date holder)" placeholder="No one yet" :error="form.errors.proponent_id">
            <option v-for="u in employees" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
          </AppSelect>
          <AppSelect v-model="form.office_id" label="Office" placeholder="—" :error="form.errors.office_id">
            <option v-for="o in offices" :key="o.id" :value="String(o.id)">{{ o.name }}</option>
          </AppSelect>
        </div>
        <label class="flex items-start gap-2 text-sm text-slate-600">
          <input v-model="form.allows_concurrent" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          <span>Allow other activities on the same dates <span class="block text-xs text-slate-400">Proposals will not raise a date conflict against this entry.</span></span>
        </label>
        <AppTextarea v-model="form.remarks" label="Remarks" rows="2" :error="form.errors.remarks" />
        <p v-if="form.errors.activity" class="text-sm text-red-500">{{ form.errors.activity }}</p>
        <div class="flex justify-end gap-2 pt-1">
          <AppButton variant="secondary" @click="showForm = false">Close</AppButton>
          <AppButton type="submit" :loading="form.processing">{{ editing ? 'Save changes' : 'Add to calendar' }}</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Cancel -->
    <AppModal :show="!!cancelTarget" title="Cancel this entry?" :subtitle="cancelTarget?.title" size="md" @close="cancelTarget = null">
      <form class="space-y-4" @submit.prevent="submitCancel">
        <p class="text-sm text-slate-600">The entry stays in the history but leaves the calendar, and its dates and budget are released.</p>
        <AppTextarea v-model="cancelForm.reason" label="Reason" rows="2" required :error="cancelForm.errors.reason" />
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="cancelTarget = null">Keep it</AppButton>
          <AppButton type="submit" variant="danger" :loading="cancelForm.processing">Cancel entry</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Import -->
    <AppModal :show="showImport" title="Import consolidated calendar" subtitle="CSV or Excel with title, kind, start, end, budget and proponent email." size="3xl" @close="showImport = false">
      <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
          <input type="file" accept=".csv,.xlsx" class="block text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 hover:file:bg-indigo-100" @change="onFile" />
          <button type="button" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700" @click="downloadTemplate"><ArrowDownTrayIcon class="h-4 w-4" /> Download template</button>
        </div>
        <p v-if="importError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-600">{{ importError }}</p>
        <template v-if="preview">
          <div class="flex items-center gap-4 text-sm">
            <span class="inline-flex items-center gap-1 font-medium text-emerald-700"><CheckCircleIcon class="h-4 w-4" /> {{ preview.valid }} ready</span>
            <span v-if="preview.invalid" class="inline-flex items-center gap-1 font-medium text-red-600"><ExclamationTriangleIcon class="h-4 w-4" /> {{ preview.invalid }} need fixing</span>
          </div>
          <div class="max-h-80 overflow-auto rounded-lg ring-1 ring-slate-200">
            <table v-stack-table class="min-w-full divide-y divide-slate-100 text-sm">
              <thead class="sticky top-0 bg-slate-50"><tr><th :class="TH">Row</th><th :class="TH">Title</th><th :class="TH">Date/s</th><th :class="TH_END">Budget</th><th :class="TH">Check</th></tr></thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="r in preview.rows" :key="r.line" :class="r.errors.length && 'bg-red-50/50'">
                  <td :class="TD">{{ r.line }}</td>
                  <td :class="TD">{{ r.title || '—' }}</td>
                  <td :class="TD + ' whitespace-nowrap'">{{ fmtDates(r.dates) || '—' }}</td>
                  <td :class="TD + ' text-right tabular-nums'">{{ peso(r.budget) }}</td>
                  <td :class="TD + ' text-xs'"><span v-if="!r.errors.length" class="text-emerald-600">OK</span><span v-else class="text-red-600">{{ r.errors.join(' ') }}</span></td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="showImport = false">Close</AppButton>
          <AppButton :disabled="!preview || preview.invalid > 0 || !preview.valid" :loading="importing" @click="commitImport">Import {{ preview?.valid ?? 0 }} entries</AppButton>
        </div>
      </div>
    </AppModal>
  </AdminLayout>
</template>
