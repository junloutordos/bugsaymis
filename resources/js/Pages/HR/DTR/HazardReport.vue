<template>
  <Head title="Hazard Report" />
  <AdminLayout title="Hazard Report">
    <div class="space-y-6">

      <AppPageHeader title="Hazard Report" subtitle="List of Personnel by Exposure Risk Level and Actual Exposure — Plantilla employees.">
        <template #actions>
          <AppButton v-if="canManage" variant="secondary" @click="openCommitteeModal">
            <UserGroupIcon class="h-4 w-4" />
            Manage Committee
          </AppButton>
          <AppButton as="a" :href="pdfHref" target="_blank" variant="secondary">
            <PrinterIcon class="h-4 w-4" />
            Download PDF
          </AppButton>
          <AppButton as="a" :href="excelHref" variant="secondary">
            <ArrowDownTrayIcon class="h-4 w-4" />
            Download Excel
          </AppButton>
        </template>
      </AppPageHeader>

      <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <div v-for="tile in summaryTiles" :key="tile.label" class="bg-white rounded-xl border border-slate-200 px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ tile.label }}</p>
          <p class="mt-1 text-2xl font-semibold tabular-nums" :class="tile.tone ?? 'text-slate-900'">{{ tile.value }}</p>
        </div>
      </div>

      <AppFilterBar :result-label="`${shownCount} of ${totalCount} plantilla employee(s)`">
        <div>
          <label class="app-label">From</label>
          <input
            v-model="filterDateFrom"
            type="date"
            @change="applyRange"
            class="border border-slate-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white"
          />
        </div>
        <div>
          <label class="app-label">To</label>
          <input
            v-model="filterDateTo"
            type="date"
            @change="applyRange"
            class="border border-slate-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white"
          />
        </div>
        <div>
          <label class="app-label">Risk Level</label>
          <select v-model="filterRisk" class="border border-slate-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white">
            <option value="">All</option>
            <option value="low">Low</option>
            <option value="high">High</option>
            <option value="for_certification">For Certification</option>
            <option value="none">Not Certified</option>
          </select>
        </div>
        <div class="min-w-[14rem]">
          <label class="app-label">Search</label>
          <div class="relative">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-slate-400" />
            <input
              v-model="search"
              type="search"
              placeholder="Name or position"
              class="w-full border border-slate-200 rounded-lg pl-8 pr-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white"
            />
          </div>
        </div>
      </AppFilterBar>

      <div v-for="section in visibleSections" :key="section.key" class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="flex items-center justify-between px-4 py-2.5 bg-slate-800 text-white">
          <span class="text-xs font-semibold uppercase tracking-wide">{{ section.label }}</span>
          <span class="text-xs text-slate-300 tabular-nums">{{ section.rows.length }}</span>
        </div>
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="text-xs font-semibold text-slate-500 uppercase tracking-wide bg-slate-50 border-b border-slate-200">
                <th class="w-8"></th>
                <th class="px-3 py-2.5 text-left">#</th>
                <th class="px-3 py-2.5 text-left">Name</th>
                <th class="px-3 py-2.5 text-left">Risk Level</th>
                <th class="px-3 py-2.5 text-center">Working Days</th>
                <th class="px-3 py-2.5 text-center">Days not in Campus</th>
                <th class="px-3 py-2.5 text-center">Low</th>
                <th class="px-3 py-2.5 text-center">High</th>
                <th class="px-3 py-2.5 text-center">Rate</th>
                <th class="px-3 py-2.5 text-left">Remarks</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <template v-for="row in section.rows" :key="row.user_id">
                <tr class="align-top" :class="expanded[row.user_id] ? 'bg-indigo-50/40' : 'hover:bg-slate-50'">
                  <td class="pl-3 py-2.5">
                    <button
                      type="button"
                      class="rounded p-0.5 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50"
                      :aria-expanded="!!expanded[row.user_id]"
                      :aria-label="`Day-by-day breakdown for ${row.name}`"
                      @click="toggleDaily(row)"
                    >
                      <ChevronRightIcon class="h-4 w-4 transition-transform" :class="{ 'rotate-90': expanded[row.user_id] }" />
                    </button>
                  </td>
                  <td class="px-3 py-2.5 text-slate-400 tabular-nums">{{ row.number }}</td>
                  <td class="px-3 py-2.5">
                    <p class="font-medium text-slate-900 whitespace-nowrap">{{ row.name }}</p>
                    <p class="text-xs text-slate-500">{{ row.position }}</p>
                  </td>
                  <td class="px-3 py-2.5">
                    <button type="button" :disabled="!canManage" @click="canManage && openRiskLevelModal(row)" class="inline-flex items-center gap-1 group" :class="{ 'cursor-default': !canManage }">
                      <AppBadge :color="riskBadgeColor(row.risk_level)">{{ riskLevelLabel(row.risk_level) }}</AppBadge>
                      <PencilSquareIcon v-if="canManage" class="h-3.5 w-3.5 text-slate-300 group-hover:text-slate-500" />
                    </button>
                  </td>
                  <td class="px-3 py-2.5 text-center tabular-nums">{{ row.working_days }}</td>
                  <td class="px-3 py-2.5 text-center tabular-nums" :class="Number(row.days_not_in_campus) > 0 ? 'text-amber-700 font-medium' : 'text-slate-400'">{{ formatDays(row.days_not_in_campus) }}</td>
                  <td class="px-3 py-2.5 text-center tabular-nums font-medium text-slate-900">{{ formatDays(row.low_days) }}</td>
                  <td class="px-3 py-2.5 text-center tabular-nums font-medium text-slate-900">{{ formatDays(row.high_days) }}</td>
                  <td class="px-3 py-2.5 text-center">
                    <span class="inline-block rounded-md bg-indigo-50 px-2 py-0.5 text-sm font-semibold text-indigo-700 tabular-nums">{{ formatRate(row.rate) }}</span>
                  </td>
                  <td class="px-3 py-2.5 text-slate-600 min-w-[20rem]">
                    <div class="flex items-start justify-between gap-2">
                      <ul class="space-y-0.5">
                        <li v-for="(line, i) in remarkLines(row.remarks)" :key="i">
                          <span v-if="line.label" class="font-medium text-slate-800">{{ line.label }}:</span>
                          {{ line.text }}
                        </li>
                      </ul>
                      <button v-if="canManage" type="button" @click="openNoteModal(row)" class="shrink-0 text-slate-300 hover:text-slate-500" aria-label="Edit remarks">
                        <PencilSquareIcon class="h-3.5 w-3.5" />
                      </button>
                    </div>
                  </td>
                </tr>
                <tr v-if="expanded[row.user_id]" class="bg-slate-50/70">
                  <td></td>
                  <td colspan="9" class="px-3 pb-4 pt-1">
                    <p v-if="daily[row.user_id]?.loading" class="text-sm text-slate-400">Loading…</p>
                    <p v-else-if="daily[row.user_id]?.error" class="text-sm text-red-600">Could not load the daily breakdown. Collapse and expand to try again.</p>
                    <p v-else-if="!daily[row.user_id]?.days.length" class="text-sm text-slate-400">No DTR records in this period.</p>
                    <table v-else class="w-full max-w-4xl text-xs bg-white border border-slate-200 rounded-lg overflow-hidden">
                      <thead>
                        <tr class="text-left font-semibold text-slate-500 uppercase tracking-wide bg-slate-50 border-b border-slate-200">
                          <th class="px-3 py-2">Date</th>
                          <th class="px-3 py-2">Status</th>
                          <th class="px-3 py-2">Official Time</th>
                          <th class="px-3 py-2">In</th>
                          <th class="px-3 py-2">Out</th>
                          <th class="px-3 py-2">Gate Pass (actual)</th>
                          <th class="px-3 py-2 text-right">In Campus</th>
                          <th class="px-3 py-2 text-center">Credit</th>
                        </tr>
                      </thead>
                      <tbody class="divide-y divide-slate-100">
                        <tr v-for="d in daily[row.user_id].days" :key="d.date">
                          <td class="px-3 py-1.5 whitespace-nowrap text-slate-700">{{ formatDayDate(d.date) }}</td>
                          <td class="px-3 py-1.5 text-slate-600">
                            {{ d.status }}
                            <span v-if="d.pending_penned" class="text-amber-700"> · penned entry pending review</span>
                            <span v-else-if="d.incomplete" class="text-amber-700"> · incomplete punches</span>
                          </td>
                          <td class="px-3 py-1.5 whitespace-nowrap text-slate-500">{{ d.official_time ?? '—' }}</td>
                          <td class="px-3 py-1.5 whitespace-nowrap tabular-nums">{{ d.time_in ?? '—' }}</td>
                          <td class="px-3 py-1.5 whitespace-nowrap tabular-nums">{{ d.time_out ?? '—' }}</td>
                          <td class="px-3 py-1.5 tabular-nums">
                            <template v-if="d.gatepasses.length">
                              <p v-for="gp in d.gatepasses" :key="gp" class="whitespace-nowrap">{{ gp }}</p>
                            </template>
                            <span v-else class="text-slate-300">—</span>
                          </td>
                          <td class="px-3 py-1.5 text-right whitespace-nowrap tabular-nums">{{ d.kind === 'campus' || d.minutes > 0 ? d.in_campus : '—' }}</td>
                          <td class="px-3 py-1.5 text-center">
                            <span class="inline-block min-w-[2rem] rounded px-1.5 py-0.5 font-semibold tabular-nums" :class="creditClass(d.credit)">{{ formatDays(d.credit) }}</span>
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </td>
                </tr>
              </template>
              <tr v-if="!section.rows.length">
                <td colspan="10" class="px-4 py-8 text-center text-slate-400">{{ isFiltered ? 'No employees match the current filters.' : 'No employees in this category.' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <p class="text-xs text-slate-500 max-w-5xl">
        A day counts as 1.0 Actual Exposure day at 6 or more hours in campus, 0.5 day at 4 to under 6 hours, and is not
        counted below 4 hours. Hours in campus are counted within the employee's official time only (early arrival and
        overtime are not counted), exclude the lunch break and the time actually outside on an approved gate pass, and
        are capped at 8 hours a day. WFH days, official travel days, and unreviewed self-declared (penned) time are
        excluded. Days not in Campus = Working Days less Actual Exposure days. Rate tiers: Low risk 10%/12%/15% and
        High risk 15%/23%/30% at &lt;8 / 8&ndash;14.9 / &ge;15 actual exposure days. "For Certification" is computed on
        the Low tiers pending DOST certification. Risk level is resolved as of the end of the selected period, from
        each employee's certification history.
      </p>

    </div>

    <!-- Risk Level modal -->
    <AppModal :show="riskLevelModal.show" title="Manage Risk Level" :subtitle="riskLevelModal.row?.name" size="lg" @close="riskLevelModal.show = false">
      <div class="space-y-5">
        <div>
          <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Certification History</h3>
          <div v-if="riskLevelModal.loading" class="text-sm text-slate-400">Loading…</div>
          <div v-else-if="riskLevelModal.loadError" class="text-sm text-red-500">Could not load history. Please try again.</div>
          <div v-else-if="!riskLevelModal.history.length" class="text-sm text-slate-400">No certifications recorded yet.</div>
          <table v-stack-table v-else class="w-full text-xs">
            <thead>
              <tr class="text-left text-slate-500 uppercase tracking-wide">
                <th class="py-1 pr-2">Level</th>
                <th class="py-1 pr-2">Effective</th>
                <th class="py-1 pr-2">Ended</th>
                <th class="py-1 pr-2">Reference</th>
                <th class="py-1 pr-2">Recorded by</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="h in riskLevelModal.history" :key="h.id">
                <td class="py-1.5 pr-2"><AppBadge :color="riskBadgeColor(h.risk_level)">{{ riskLevelLabel(h.risk_level) }}</AppBadge></td>
                <td class="py-1.5 pr-2 text-slate-600">{{ formatLocaleDate(h.effective_date) }}</td>
                <td class="py-1.5 pr-2 text-slate-600">{{ h.end_date ? formatLocaleDate(h.end_date) : 'Current' }}</td>
                <td class="py-1.5 pr-2 text-slate-600">{{ h.certificate_reference ?? '—' }}</td>
                <td class="py-1.5 pr-2 text-slate-600">{{ h.creator?.name ?? '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="border-t border-slate-100 pt-4 space-y-3">
          <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Record New Certification</h3>
          <AppSelect v-model="riskLevelForm.risk_level" label="Risk Level" required :error="riskLevelForm.errors.risk_level">
            <option value="low">Low</option>
            <option value="high">High</option>
            <option value="for_certification">For Certification</option>
          </AppSelect>
          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="app-label">Effective Date <span class="text-red-500">*</span></label>
              <input v-model="riskLevelForm.effective_date" type="date" class="app-input" />
              <p v-if="riskLevelForm.errors.effective_date" class="mt-1 text-xs text-red-500">{{ riskLevelForm.errors.effective_date }}</p>
            </div>
            <div>
              <label class="app-label">Certified Date</label>
              <input v-model="riskLevelForm.certified_date" type="date" class="app-input" />
            </div>
          </div>
          <div>
            <label class="app-label">Certificate / SO Reference</label>
            <input v-model="riskLevelForm.certificate_reference" type="text" class="app-input" />
          </div>
          <AppTextarea v-model="riskLevelForm.remarks" label="Remarks" :rows="2" :error="riskLevelForm.errors.remarks" />
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="riskLevelModal.show = false">Cancel</AppButton>
        <AppButton :loading="riskLevelForm.processing" @click="submitRiskLevel">Save Certification</AppButton>
      </template>
    </AppModal>

    <!-- Remarks / Note modal -->
    <AppModal :show="noteModal.show" title="Edit Remarks" :subtitle="noteModal.row?.name" size="md" @close="noteModal.show = false">
      <div class="space-y-4">
        <AppTextarea v-model="noteForm.note" label="Additional Remarks" placeholder="e.g. No accomplishment report." :rows="4" :error="noteForm.errors.note" />
        <label class="flex items-center gap-2 text-sm text-slate-700">
          <input v-model="noteForm.is_reclassification_pending" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          Certificate of Actual Exposure (CAE) attached in support of reclassification
        </label>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="noteModal.show = false">Cancel</AppButton>
        <AppButton :loading="noteForm.processing" @click="submitNote">Save Remarks</AppButton>
      </template>
    </AppModal>

    <!-- Committee modal -->
    <AppModal :show="committeeModal.show" title="Hazard Allowance Committee" size="lg" @close="committeeModal.show = false">
      <div class="space-y-3">
        <div v-for="(m, i) in committeeForm.members" :key="m._key" class="flex items-center gap-2">
          <AppSelect v-model="m.user_id" class="flex-1">
            <option v-for="u in members" :key="u.id" :value="u.id">{{ u.name }}</option>
          </AppSelect>
          <AppSelect v-model="m.role" class="w-40" :show-blank="false">
            <option value="chair">Chair</option>
            <option value="member">Member</option>
            <option value="secretariat">Secretariat</option>
          </AppSelect>
          <button type="button" @click="committeeForm.members.splice(i, 1)" class="text-slate-400 hover:text-red-500 shrink-0">
            <TrashIcon class="h-4 w-4" />
          </button>
        </div>
        <p v-if="committeeForm.errors.members" class="text-xs text-red-500">{{ committeeForm.errors.members }}</p>
        <AppButton variant="secondary" size="sm" @click="addCommitteeMember">
          <PlusIcon class="h-4 w-4" />
          Add Member
        </AppButton>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="committeeModal.show = false">Cancel</AppButton>
        <AppButton :loading="committeeForm.processing" @click="submitCommittee">Save Committee</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>

<script setup>
import { ref, computed, reactive, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppModal from '@/Components/AppModal.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { ArrowDownTrayIcon, PrinterIcon, UserGroupIcon, PencilSquareIcon, TrashIcon, PlusIcon, ChevronRightIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sections:   Object,
  date_from:  String,
  date_to:    String,
  committee:  Array,
  ocd:        Object,
  members:    Array,
  can_manage: Boolean,
})

const canManage = props.can_manage

const filterDateFrom = ref(props.date_from)
const filterDateTo   = ref(props.date_to)

function applyRange () {
  if (!filterDateFrom.value || !filterDateTo.value) return
  router.get(route('hr.dtr.hazard-report'), {
    date_from: filterDateFrom.value,
    date_to:   filterDateTo.value,
  }, { preserveState: true, preserveScroll: true, replace: true })
}

const pdfHref = computed(() => route('hr.dtr.hazard-report.pdf', {
  date_from: filterDateFrom.value,
  date_to:   filterDateTo.value,
}))

const excelHref = computed(() => route('hr.dtr.hazard-report.excel', {
  date_from: filterDateFrom.value,
  date_to:   filterDateTo.value,
}))

const filterRisk = ref('')
const search     = ref('')

const allRows = computed(() => [...(props.sections.non_teaching ?? []), ...(props.sections.teaching ?? [])])
const totalCount = computed(() => allRows.value.length)
const isFiltered = computed(() => !!filterRisk.value || !!search.value.trim())

function matchesFilters (row) {
  if (filterRisk.value && (row.risk_level ?? 'none') !== filterRisk.value) return false
  const q = search.value.trim().toLowerCase()
  return !q || `${row.name} ${row.position ?? ''}`.toLowerCase().includes(q)
}

// Row numbers stay those of the full roster (same as the PDF/Excel) even when filtered.
const visibleSections = computed(() => {
  let n = 0
  const numbered = (rows) => rows.map((row) => ({ ...row, number: ++n })).filter(matchesFilters)

  return [
    { key: 'non_teaching', label: 'Non-Teaching Personnel', rows: numbered(props.sections.non_teaching ?? []) },
    { key: 'teaching',     label: 'Teaching Personnel',     rows: numbered(props.sections.teaching ?? []) },
  ]
})

const shownCount = computed(() => visibleSections.value.reduce((sum, s) => sum + s.rows.length, 0))

const summaryTiles = computed(() => {
  const count = (level) => allRows.value.filter((r) => (r.risk_level ?? 'none') === level).length
  const notCertified = count('none')

  return [
    { label: 'Personnel', value: totalCount.value },
    { label: 'Low Risk', value: count('low') },
    { label: 'High Risk', value: count('high') },
    { label: 'For Certification', value: count('for_certification') },
    { label: 'Not Certified', value: notCertified, tone: notCertified ? 'text-orange-600' : 'text-slate-900' },
    { label: 'Gate Pass Days', value: allRows.value.reduce((sum, r) => sum + (r.gatepass_days ?? 0), 0) },
  ]
})

// ── Day-by-day breakdown (loaded on expand) ─────────────────────────────────
const expanded = reactive({})
const daily    = reactive({})

async function toggleDaily (row) {
  expanded[row.user_id] = !expanded[row.user_id]
  if (!expanded[row.user_id] || daily[row.user_id]?.days) return

  daily[row.user_id] = { loading: true, error: false, days: null }
  try {
    const { data } = await axios.get(route('hr.dtr.hazard-report.daily', row.user_id), {
      params: { date_from: props.date_from, date_to: props.date_to },
    })
    daily[row.user_id] = { loading: false, error: false, days: data }
  } catch {
    daily[row.user_id] = { loading: false, error: true, days: null }
  }
}

// The breakdown is per period — drop what was loaded when the range changes.
watch(() => [props.date_from, props.date_to], () => {
  Object.keys(expanded).forEach((k) => delete expanded[k])
  Object.keys(daily).forEach((k) => delete daily[k])
})

// "Label: text" lines render with the label emphasised; free-text lines as they are.
function remarkLines (remarks) {
  return String(remarks ?? '').split('\n').filter(Boolean).map((line) => {
    const m = line.match(/^(Gatepass [A-Z][a-z]{2} \d{1,2}|[^:]{1,40}): (.+)$/)
    return m ? { label: m[1], text: m[2] } : { label: null, text: line }
  })
}
function formatDayDate (value) {
  return new Date(`${value}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })
}
function creditClass (credit) {
  if (Number(credit) >= 1) return 'bg-emerald-50 text-emerald-700'
  if (Number(credit) > 0) return 'bg-amber-50 text-amber-700'
  return 'bg-slate-100 text-slate-500'
}

function riskLevelLabel (level) {
  return { low: 'Low', high: 'High', for_certification: 'For Certification' }[level] ?? 'Not Certified'
}
function riskBadgeColor (level) {
  return { low: 'green', high: 'red', for_certification: 'amber' }[level] ?? 'orange'
}
function formatDays (value) {
  if (value === null || value === undefined) return '—'
  return Number(value) % 1 === 0 ? String(Number(value)) : Number(value).toFixed(1)
}
function formatRate (value) {
  if (value === null || value === undefined) return '—'
  return `${Math.round(Number(value) * 100)}%`
}
function formatLocaleDate (value) {
  if (!value) return '—'
  return new Date(value).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}
function todayIso () {
  return new Date().toISOString().slice(0, 10)
}

// ── Risk Level modal ────────────────────────────────────────────────────────
const riskLevelModal = reactive({ show: false, row: null, loading: false, loadError: false, history: [] })
const riskLevelForm = useForm({
  risk_level: 'low',
  effective_date: todayIso(),
  certified_date: '',
  certificate_reference: '',
  remarks: '',
})

async function openRiskLevelModal (row) {
  riskLevelModal.row = row
  riskLevelModal.show = true
  riskLevelModal.loading = true
  riskLevelModal.loadError = false
  riskLevelModal.history = []

  riskLevelForm.reset()
  riskLevelForm.clearErrors()
  riskLevelForm.risk_level = row.risk_level ?? 'low'
  riskLevelForm.effective_date = todayIso()

  try {
    const { data } = await axios.get(route('hr.dtr.hazard-report.risk-level.history', row.user_id))
    riskLevelModal.history = data
  } catch {
    riskLevelModal.loadError = true
  } finally {
    riskLevelModal.loading = false
  }
}

function submitRiskLevel () {
  riskLevelForm.post(route('hr.dtr.hazard-report.risk-level.store', riskLevelModal.row.user_id), {
    preserveScroll: true,
    onSuccess: () => { riskLevelModal.show = false },
  })
}

// ── Remarks / Note modal ────────────────────────────────────────────────────
const noteModal = reactive({ show: false, row: null })
const noteForm = useForm({
  period_from: props.date_from,
  period_to: props.date_to,
  note: '',
  is_reclassification_pending: false,
})

function openNoteModal (row) {
  noteModal.row = row
  noteModal.show = true
  noteForm.reset()
  noteForm.clearErrors()
  noteForm.period_from = props.date_from
  noteForm.period_to = props.date_to
  noteForm.note = row.note ?? ''
  noteForm.is_reclassification_pending = row.is_reclassification_pending ?? false
}

function submitNote () {
  noteForm.post(route('hr.dtr.hazard-report.note', noteModal.row.user_id), {
    preserveScroll: true,
    onSuccess: () => { noteModal.show = false },
  })
}

// ── Committee modal ──────────────────────────────────────────────────────────
const committeeModal = reactive({ show: false })
const committeeForm = useForm({ members: [] })
let committeeRowKey = 0

function openCommitteeModal () {
  committeeForm.clearErrors()
  committeeForm.members = props.committee.map((m) => ({ _key: committeeRowKey++, user_id: m.user_id, role: m.role }))
  committeeModal.show = true
}

function addCommitteeMember () {
  committeeForm.members.push({ _key: committeeRowKey++, user_id: '', role: 'member' })
}

function submitCommittee () {
  committeeForm.transform((data) => ({
    members: data.members.filter((m) => m.user_id).map(({ user_id, role }) => ({ user_id, role })),
  })).put(route('hr.dtr.hazard-report.committee'), {
    preserveScroll: true,
    onSuccess: () => { committeeModal.show = false },
  })
}
</script>
