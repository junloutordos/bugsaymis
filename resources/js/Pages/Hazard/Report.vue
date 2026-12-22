<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, reactive, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import HazardShell from './Partials/HazardShell.vue'
import RiskLevelModal from './Partials/RiskLevelModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { ArrowDownTrayIcon, PrinterIcon, PencilSquareIcon, ChevronRightIcon, MagnifyingGlassIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sections:   Object,
  date_from:  String,
  date_to:    String,
  review:     Object,
  can_manage: Boolean,
  basis:       { type: String, default: 'actual' },
  cut_off:     { type: String, default: null },
  differences: { type: Array, default: null },
})

const canManage = props.can_manage
const frozen = computed(() => !!props.review?.frozen)

const filterDateFrom = ref(props.date_from)
const filterDateTo   = ref(props.date_to)
const filterCutOff   = ref(props.cut_off)
watch(() => props.cut_off, (v) => { filterCutOff.value = v })

const advance = computed(() => props.basis === 'advance')
const basisQuery = computed(() => (advance.value ? { basis: 'advance', cut_off: filterCutOff.value } : {}))
const differenceByUser = computed(() => Object.fromEntries((props.differences ?? []).map((d) => [d.user_id, d])))

function applyRange () {
  if (!filterDateFrom.value || !filterDateTo.value) return
  router.get(route('hazard.report'), {
    date_from: filterDateFrom.value,
    date_to:   filterDateTo.value,
    ...basisQuery.value,
  }, { preserveState: true, preserveScroll: true, replace: true })
}

const pdfHref = computed(() => route('hazard.report.pdf', {
  date_from: filterDateFrom.value,
  date_to:   filterDateTo.value,
  ...basisQuery.value,
}))

const excelHref = computed(() => route('hazard.report.excel', {
  date_from: filterDateFrom.value,
  date_to:   filterDateTo.value,
  ...basisQuery.value,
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
    const { data } = await axios.get(route('hazard.report.daily', row.user_id), {
      params: { date_from: props.date_from, date_to: props.date_to, ...basisQuery.value },
    })
    daily[row.user_id] = { loading: false, error: false, days: data }
  } catch {
    daily[row.user_id] = { loading: false, error: true, days: null }
  }
}

// The breakdown is per period — drop what was loaded when the range changes.
watch(() => [props.date_from, props.date_to, props.basis, props.cut_off], () => {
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


const dtrHref = (row) => route('hazard.dtr.show', { user: row.user_id, month: props.date_from.slice(0, 7) })

const STATUS = {
  draft:        { label: 'Draft',        color: 'slate' },
  under_review: { label: 'Under committee review', color: 'amber' },
  returned:     { label: 'Returned for correction', color: 'orange' },
  endorsed:     { label: 'Endorsed',     color: 'green' },
}
const status = computed(() => STATUS[props.review?.status] ?? STATUS.draft)

// ── Risk Level modal (shared component) ─────────────────────────────────────
const riskModal = reactive({ show: false, row: null })
function openRiskLevelModal (row) {
  riskModal.row = row
  riskModal.show = true
}

// ── Remarks / Note modal ────────────────────────────────────────────────────
const noteModal = reactive({ show: false, row: null })
const noteForm = useForm({
  period_from: props.date_from,
  period_to: props.date_to,
  note: '',
  is_reclassification_pending: false,
  basis: props.basis,
})

function openNoteModal (row) {
  noteModal.row = row
  noteModal.show = true
  noteForm.reset()
  noteForm.clearErrors()
  noteForm.period_from = props.date_from
  noteForm.period_to = props.date_to
  noteForm.basis = props.basis
  noteForm.note = row.note ?? ''
  noteForm.is_reclassification_pending = row.is_reclassification_pending ?? false
}

function submitNote () {
  noteForm.post(route('hazard.note', noteModal.row.user_id), {
    preserveScroll: true,
    onSuccess: () => { noteModal.show = false },
  })
}
</script>

<template>
  <HazardShell
    title="Hazard Report"
    subtitle="List of Personnel by Exposure Risk Level and Actual Exposure — Plantilla employees."
    active="report"
    :query="{ date_from, date_to }"
    :basis="basis"
    :cut-off="cut_off"
  >
    <template #actions>
      <AppButton as="a" :href="pdfHref" target="_blank" variant="secondary">
        <PrinterIcon class="h-4 w-4" />
        Download PDF
      </AppButton>
      <AppButton as="a" :href="excelHref" variant="secondary">
        <ArrowDownTrayIcon class="h-4 w-4" />
        Download Excel
      </AppButton>
    </template>

    <div v-if="review?.status && review.status !== 'draft'" class="flex items-start gap-3 rounded-xl border px-4 py-3 text-sm"
      :class="review.status === 'endorsed' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : review.status === 'under_review' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-orange-200 bg-orange-50 text-orange-900'">
      <LockClosedIcon v-if="frozen" class="mt-0.5 h-4 w-4 shrink-0" />
      <p class="flex-1">
        <span class="font-semibold">{{ status.label }}.</span>
        <template v-if="frozen"> This is the report exactly as submitted to the committee; it will not change until the period is reopened.</template>
        <template v-else> Live figures — the committee returned this period. Correct it, then submit again.</template>
        <Link :href="route('hazard.review', { date_from, date_to, ...basisQuery })" class="ml-1 font-medium underline underline-offset-2">Open review</Link>
      </p>
    </div>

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
        <div v-if="advance">
          <label class="app-label" for="cutoff">Actual DTR up to</label>
          <input
            id="cutoff"
            v-model="filterCutOff"
            type="date"
            :disabled="frozen || !!review?.feedback"
            @change="applyRange"
            class="border border-slate-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white disabled:bg-slate-50 disabled:text-slate-400"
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

 <section v-if="differences" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <header class="border-b border-slate-100 px-4 py-3">
          <h2 class="text-sm font-semibold text-slate-900">Changes from the endorsed advance computation</h2>
          <p class="text-xs text-slate-500">{{ differences.length ? `${differences.length} employee(s) differ in exposure days or rate.` : 'Everyone matches the advance computation.' }}</p>
        </header>
        <div v-if="differences.length" class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="border-b border-slate-100 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th class="px-4 py-2 text-left">Name</th><th class="px-3 py-2 text-center">Advance</th><th class="px-3 py-2 text-center">Actual</th><th class="px-3 py-2 text-center">Rate</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="d in differences" :key="d.user_id">
                <td class="whitespace-nowrap px-4 py-2 text-slate-800">{{ d.name }}</td>
                <td class="px-3 py-2 text-center tabular-nums">{{ formatDays(d.advance_days) }}</td>
                <td class="px-3 py-2 text-center tabular-nums font-medium">{{ formatDays(d.actual_days) }}</td>
                <td class="whitespace-nowrap px-3 py-2 text-center tabular-nums" :class="d.advance_rate !== d.actual_rate ? 'font-semibold text-orange-700' : 'text-slate-500'">
                  {{ formatRate(d.advance_rate) }} → {{ formatRate(d.actual_rate) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <div v-for="section in visibleSections" :key="section.key" class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="flex items-center justify-between px-4 py-2.5 bg-slate-800 text-white">
          <span class="text-xs font-semibold uppercase tracking-wide">{{ section.label }}</span>
          <span class="text-xs text-mist tabular-nums">{{ section.rows.length }}</span>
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
                    <Link :href="dtrHref(row)" class="font-medium text-slate-900 whitespace-nowrap hover:text-indigo-700 hover:underline" title="View this employee's DTR (read-only)">{{ row.name }}</Link>
                    <p class="text-xs text-slate-500">{{ row.position }}</p>
                  </td>
                  <td class="px-3 py-2.5">
                    <button type="button" @click="openRiskLevelModal(row)" class="inline-flex items-center gap-1 group" title="Risk level history">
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
                    <p v-if="advance && row.projected_days > 0" class="mt-1 whitespace-nowrap text-[11px] text-slate-500">{{ formatDays(row.projected_days) }} projected</p>
                    <p v-if="differenceByUser[row.user_id]" class="mt-1 whitespace-nowrap text-[11px] text-orange-700">advance {{ formatDays(differenceByUser[row.user_id].advance_days) }}</p>
                  </td>
                  <td class="px-3 py-2.5 text-slate-600 min-w-[20rem]">
                    <div class="flex items-start justify-between gap-2">
                      <ul class="space-y-0.5">
                        <li v-for="(line, i) in remarkLines(row.remarks)" :key="i">
                          <span v-if="line.label" class="font-medium text-slate-800">{{ line.label }}:</span>
                          {{ line.text }}
                        </li>
                      </ul>
                      <button v-if="canManage && !frozen" type="button" @click="openNoteModal(row)" class="shrink-0 text-slate-300 hover:text-slate-500" aria-label="Edit remarks">
                        <PencilSquareIcon class="h-3.5 w-3.5" />
                      </button>
                    </div>
                  </td>
                </tr>
                <tr v-if="expanded[row.user_id]" class="bg-slate-50/70">
                  <td></td>
                  <td colspan="9" class="px-3 pb-4 pt-1">
                    <SkeletonRows v-if="daily[row.user_id]?.loading" :rows="3" height="h-5" />
                    <p v-else-if="daily[row.user_id]?.error" class="text-sm text-red-600">Could not load the daily breakdown. Collapse and expand to try again.</p>
                    <p v-else-if="!daily[row.user_id]?.days.length" class="text-sm text-slate-400">No days to show for this period.</p>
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

    <RiskLevelModal :show="riskModal.show" :row="riskModal.row" :can-manage="canManage" @close="riskModal.show = false" />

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
  </HazardShell>
</template>
