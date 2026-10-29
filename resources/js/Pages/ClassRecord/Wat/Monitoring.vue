<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import {
  DocumentArrowDownIcon, TableCellsIcon, MagnifyingGlassIcon, ChevronDownIcon, ChevronRightIcon,
  CheckCircleIcon, ExclamationTriangleIcon, InformationCircleIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  schoolYear: String,
  period: Object,
  filters: Object,
  sections: Array,
  viewerRole: String,
  rules: Object,
  report: Object,
  exportQuery: Object,
})

const PER_PAGE = 15
const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-indigo-500'

// ── Period / filter form ─────────────────────────────────────────────────────
const PERIODS = [
  { key: 'week', label: 'Week' },
  { key: 'month', label: 'Month' },
  { key: 'range', label: 'Date range' },
  { key: 'semester', label: 'Semester' },
  { key: 'year', label: 'School year' },
]
const form = ref({
  type: props.period.type,
  week: props.period.from,
  month: props.period.from.slice(0, 7),
  from: props.period.from,
  to: props.period.to,
  semester: props.exportQuery?.semester ?? (new Date(props.period.from).getMonth() >= 5 && new Date(props.period.from).getMonth() <= 11 ? 1 : 2),
  section_id: props.filters?.section_id ?? '',
  grade: props.filters?.grade ?? '',
})

const grades = computed(() => [...new Set(props.sections.map(s => s.level))].sort((a, b) => a - b))
const visibleSections = computed(() => props.sections.filter(s => !form.value.grade || s.level === Number(form.value.grade)))

function queryParams() {
  const f = form.value
  const q = { type: f.type }
  if (f.type === 'week') q.week = f.week
  if (f.type === 'month') q.month = f.month
  if (f.type === 'range') { q.from = f.from; q.to = f.to }
  if (f.type === 'semester') q.semester = f.semester
  if (f.section_id) q.section_id = f.section_id
  if (f.grade) q.grade = f.grade
  return q
}

const loading = ref(false)
function generate() {
  router.get(route('class-records.wat.monitoring'), queryParams(), {
    preserveScroll: true,
    onStart: () => { loading.value = true },
    onFinish: () => { loading.value = false },
  })
}
const exportHref = kind => route(`class-records.wat.monitoring.${kind}`, queryParams())

// ── Formatting ───────────────────────────────────────────────────────────────
const pct = v => `${Number(v ?? 0).toLocaleString('en-PH', { maximumFractionDigits: 1 })}%`
const stamp = iso => iso
  ? new Date(iso).toLocaleString('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
  : '—'
const shortDate = d => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

const STATUS = {
  advance: { label: 'Advance', cls: 'bg-emerald-50 text-emerald-700 ring-emerald-200', dot: 'bg-emerald-500' },
  on_time: { label: 'On time', cls: 'bg-sky-50 text-sky-700 ring-sky-200', dot: 'bg-sky-500' },
  late: { label: 'Late', cls: 'bg-rose-50 text-rose-700 ring-rose-200', dot: 'bg-rose-500' },
  excused: { label: 'Revision / admin', cls: 'bg-slate-100 text-slate-600 ring-slate-200', dot: 'bg-slate-400' },
}
const HABIT = {
  consistently_early: { label: 'Consistently early', cls: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
  on_track: { label: 'On track', cls: 'bg-sky-50 text-sky-700 ring-sky-200' },
  occasionally_late: { label: 'Occasionally late', cls: 'bg-amber-50 text-amber-700 ring-amber-200' },
  usually_late: { label: 'Usually late', cls: 'bg-rose-50 text-rose-700 ring-rose-200' },
  not_enough_data: { label: 'Not enough data', cls: 'bg-slate-100 text-slate-500 ring-slate-200' },
  no_plots: { label: 'No plots', cls: 'bg-slate-100 text-slate-500 ring-slate-200' },
}
function timing(p) {
  const h = Math.abs(p.delta_hours)
  const span = h >= 48 ? `${Math.floor(h / 24)} days` : `${h} h`
  return p.delta_hours > 0 ? `${span} after the deadline` : `${span} before the deadline`
}

// ── KPIs ─────────────────────────────────────────────────────────────────────
const k = computed(() => props.report.kpis)
const distribution = computed(() => [
  { key: 'advance', value: k.value.advance_pct, cls: 'bg-emerald-500' },
  { key: 'on_time', value: k.value.on_time_pct, cls: 'bg-sky-500' },
  { key: 'late', value: k.value.late_pct, cls: 'bg-rose-500' },
])
const maxTrend = computed(() => Math.max(1, ...props.report.trend.map(t => t.total)))

// ── Teacher table ────────────────────────────────────────────────────────────
const search = ref('')
const chip = ref('all')
const currentPage = ref(1)
const CHIPS = computed(() => [
  { key: 'all', label: 'All teachers', n: props.report.teachers.length },
  { key: 'usually_late', label: 'Usually late', n: props.report.teachers.filter(t => t.habit === 'usually_late').length },
  { key: 'occasionally_late', label: 'Occasionally late', n: props.report.teachers.filter(t => t.habit === 'occasionally_late').length },
  { key: 'consistently_early', label: 'Consistently early', n: props.report.teachers.filter(t => t.habit === 'consistently_early').length },
  { key: 'incomplete', label: 'Sections not fully plotted', n: props.report.teachers.filter(t => t.coverage.sections_total && !t.coverage.complete).length },
])
const filtered = computed(() => {
  const needle = search.value.trim().toLowerCase()
  return props.report.teachers.filter(t => {
    if (needle && !t.name.toLowerCase().includes(needle)) return false
    if (chip.value === 'incomplete') return t.coverage.sections_total && !t.coverage.complete
    return chip.value === 'all' || t.habit === chip.value
  })
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((currentPage.value - 1) * PER_PAGE, currentPage.value * PER_PAGE))
watch([search, chip], () => { currentPage.value = 1 })

// ── Per-teacher timeline (loaded on demand) ──────────────────────────────────
const openId = ref(null)
const details = ref({})
const detailLoading = ref(false)
const detailError = ref('')

async function toggle(t) {
  if (openId.value === t.teacher_id) { openId.value = null; return }
  openId.value = t.teacher_id
  detailError.value = ''
  if (details.value[t.teacher_id]) return
  detailLoading.value = true
  try {
    const { data } = await axios.get(route('class-records.wat.monitoring.teacher', { teacher: t.teacher_id, ...queryParams() }))
    details.value = { ...details.value, [t.teacher_id]: data.plots }
  } catch (e) {
    detailError.value = e.response?.data?.message ?? 'Could not load the plots.'
  } finally {
    detailLoading.value = false
  }
}
</script>

<template>
  <Head title="Plotting Monitoring" />
  <AdminLayout title="Plotting Monitoring">
    <div class="space-y-6">
      <!-- Header + export -->
      <div class="flex flex-wrap items-end gap-3">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Plotting Monitoring</h1>
          <p class="text-sm text-slate-500">
            Weekly Assessment Tracker · SY {{ schoolYear }} ·
            {{ viewerRole === 'acidaa' ? 'All sections' : 'Your sections' }}
          </p>
        </div>
        <div class="ml-auto flex flex-wrap items-center gap-2">
          <a :href="exportHref('xlsx')"
            class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
            <TableCellsIcon class="h-4 w-4" /> Excel
          </a>
          <a :href="exportHref('pdf')" target="_blank" rel="noopener"
            class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-medium text-white hover:bg-indigo-700">
            <DocumentArrowDownIcon class="h-4 w-4" /> PDF report
          </a>
        </div>
      </div>

      <!-- Period + filters -->
      <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
          <div class="inline-flex rounded-lg bg-slate-100 p-0.5" role="tablist">
            <button v-for="p in PERIODS" :key="p.key" type="button" role="tab" :aria-selected="form.type === p.key"
              :class="['rounded-md px-3 py-1.5 text-sm font-medium transition',
                form.type === p.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
              @click="form.type = p.key">{{ p.label }}</button>
          </div>

          <input v-if="form.type === 'week'" v-model="form.week" type="date" :class="input" aria-label="Any day in the week" />
          <input v-if="form.type === 'month'" v-model="form.month" type="month" :class="input" aria-label="Month" />
          <template v-if="form.type === 'range'">
            <input v-model="form.from" type="date" :class="input" aria-label="From" />
            <span class="text-sm text-slate-400">to</span>
            <input v-model="form.to" type="date" :class="input" aria-label="To" />
          </template>
          <select v-if="form.type === 'semester'" v-model="form.semester" :class="input" aria-label="Semester">
            <option :value="1">1st semester (Q1–Q2)</option>
            <option :value="2">2nd semester (Q3–Q4)</option>
          </select>

          <select v-model="form.grade" :class="input" aria-label="Grade level" @change="form.section_id = ''">
            <option value="">All grades</option>
            <option v-for="g in grades" :key="g" :value="g">Grade {{ g }}</option>
          </select>
          <select v-model="form.section_id" :class="input" aria-label="Section">
            <option value="">All sections</option>
            <option v-for="s in visibleSections" :key="s.id" :value="s.id">{{ s.label }}</option>
          </select>

          <button type="button" :disabled="loading"
            class="ml-auto rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-60"
            @click="generate">{{ loading ? 'Generating…' : 'Generate report' }}</button>
        </div>
        <p class="mt-3 text-xs text-slate-500">
          Showing <strong class="text-slate-700">{{ period.label }}</strong> · {{ shortDate(period.from) }} – {{ shortDate(period.to) }}.
          Plots are grouped by the week of implementation and judged against its Wednesday 12 NN deadline.
        </p>
      </div>

      <!-- KPI row -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Plots counted</p>
          <p class="mt-1 text-2xl font-semibold text-slate-900">{{ k.countable.toLocaleString('en-PH') }}</p>
          <p class="mt-0.5 text-xs text-slate-400">{{ k.excused }} revision / admin not counted</p>
        </div>
        <div v-for="s in [['advance_pct', 'In advance', 'text-emerald-600', `${rules.advance_days}+ days early`], ['on_time_pct', 'On time', 'text-sky-600', 'Before the deadline'], ['late_pct', 'Late', 'text-rose-600', 'After the deadline']]"
          :key="s[0]" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ s[1] }}</p>
          <p :class="['mt-1 text-2xl font-semibold', s[2]]">{{ pct(k[s[0]]) }}</p>
          <p class="mt-0.5 text-xs text-slate-400">{{ s[3] }}</p>
        </div>
        <div class="col-span-2 rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:col-span-1">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">All sections plotted</p>
          <p class="mt-1 text-2xl font-semibold text-slate-900">{{ k.teachers_complete }}<span class="text-base font-medium text-slate-400"> / {{ k.teachers_with_sections }}</span></p>
          <p class="mt-0.5 text-xs text-slate-400">teachers</p>
        </div>
      </div>

      <!-- Distribution + trend -->
      <div class="grid gap-4 lg:grid-cols-5">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-2">
          <h2 class="text-sm font-semibold text-slate-900">How plots were timed</h2>
          <div v-if="k.countable" class="mt-4 flex h-3 overflow-hidden rounded-full bg-slate-100" role="img"
            :aria-label="`${pct(k.advance_pct)} in advance, ${pct(k.on_time_pct)} on time, ${pct(k.late_pct)} late`">
            <div v-for="d in distribution" :key="d.key" :class="d.cls" :style="{ width: d.value + '%' }" />
          </div>
          <p v-else class="mt-4 text-sm text-slate-400">No plots in this period.</p>
          <ul class="mt-4 space-y-1.5 text-sm">
            <li v-for="key in ['advance', 'on_time', 'late']" :key="key" class="flex items-center gap-2 text-slate-600">
              <span :class="['h-2.5 w-2.5 rounded-full', STATUS[key].dot]" /> {{ STATUS[key].label }}
              <span class="ml-auto font-medium text-slate-900">{{ pct(k[key + '_pct']) }}</span>
            </li>
          </ul>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm lg:col-span-3">
          <h2 class="text-sm font-semibold text-slate-900">By month</h2>
          <div v-if="report.trend.length" class="mt-4 flex items-end gap-3 overflow-x-auto pb-1" style="min-height: 9rem">
            <div v-for="m in report.trend" :key="m.month" class="flex min-w-[3.25rem] flex-1 flex-col items-center gap-1.5">
              <div class="flex h-28 w-full flex-col-reverse overflow-hidden rounded-md bg-slate-100"
                :title="`${m.label}: ${m.advance} advance, ${m.on_time} on time, ${m.late} late`">
                <div class="bg-emerald-500" :style="{ height: (m.advance / maxTrend) * 100 + '%' }" />
                <div class="bg-sky-500" :style="{ height: (m.on_time / maxTrend) * 100 + '%' }" />
                <div class="bg-rose-500" :style="{ height: (m.late / maxTrend) * 100 + '%' }" />
              </div>
              <span class="text-[11px] text-slate-500">{{ m.label }}</span>
            </div>
          </div>
          <p v-else class="mt-4 text-sm text-slate-400">No plots in this period.</p>
        </div>
      </div>

      <!-- Advance / usually late -->
      <div class="grid gap-4 md:grid-cols-2">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <h2 class="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <CheckCircleIcon class="h-5 w-5 text-emerald-500" /> Plot in advance
          </h2>
          <ul v-if="report.early.length" class="mt-3 divide-y divide-slate-100 text-sm">
            <li v-for="t in report.early.slice(0, 8)" :key="t.teacher_id" class="flex items-center gap-3 py-2">
              <span class="truncate text-slate-800">{{ t.name }}</span>
              <span class="ml-auto shrink-0 text-xs text-slate-500">{{ pct(t.advance_pct) }} in advance · {{ t.avg_lead_days ?? '—' }} days early</span>
            </li>
          </ul>
          <p v-else class="mt-3 text-sm text-slate-400">No teacher met the consistently-early mark in this period.</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
          <h2 class="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <ExclamationTriangleIcon class="h-5 w-5 text-rose-500" /> Usually late
          </h2>
          <ul v-if="report.late.length" class="mt-3 divide-y divide-slate-100 text-sm">
            <li v-for="t in report.late.slice(0, 8)" :key="t.teacher_id" class="flex items-center gap-3 py-2">
              <span class="truncate text-slate-800">{{ t.name }}</span>
              <span class="ml-auto shrink-0 text-xs text-slate-500">{{ pct(t.late_pct) }} late · {{ t.late }} of {{ t.advance + t.on_time + t.late }}</span>
            </li>
          </ul>
          <p v-else class="mt-3 text-sm text-slate-400">No teacher was late on more than {{ rules.usually_late_above }}% of plots.</p>
        </div>
      </div>

      <!-- Teacher table -->
      <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center gap-3 border-b border-slate-100 p-4">
          <h2 class="text-sm font-semibold text-slate-900">Teachers</h2>
          <div class="relative ml-auto w-full sm:w-64">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
            <input v-model="search" type="search" placeholder="Search teacher" :class="[input, 'w-full pl-9']" />
          </div>
        </div>
        <div class="flex flex-wrap gap-2 border-b border-slate-100 px-4 py-3">
          <button v-for="c in CHIPS" :key="c.key" type="button"
            :class="['rounded-full px-3 py-1 text-xs font-medium ring-1 transition',
              chip === c.key ? 'bg-slate-900 text-white ring-slate-900' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50']"
            @click="chip = c.key">{{ c.label }} <span class="opacity-60">{{ c.n }}</span></button>
        </div>

        <div class="overflow-x-auto">
          <table class="min-w-full text-left text-sm">
            <thead>
              <tr class="text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th class="w-8 px-4 py-2.5" />
                <th class="px-2 py-2.5">Teacher</th>
                <th class="px-3 py-2.5 text-right">Plots</th>
                <th class="px-3 py-2.5">Timing</th>
                <th class="px-3 py-2.5 text-right">Late</th>
                <th class="px-3 py-2.5">Habit</th>
                <th class="px-3 py-2.5">Sections plotted</th>
                <th class="px-4 py-2.5">Last plotted</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="t in displayed" :key="t.teacher_id">
                <tr class="cursor-pointer border-t border-slate-100 hover:bg-slate-50/70" @click="toggle(t)">
                  <td class="px-4 py-3 text-slate-400">
                    <component :is="openId === t.teacher_id ? ChevronDownIcon : ChevronRightIcon" class="h-4 w-4" />
                  </td>
                  <td class="px-2 py-3 font-medium text-slate-900">{{ t.name }}</td>
                  <td class="px-3 py-3 text-right tabular-nums text-slate-700">{{ t.total }}</td>
                  <td class="px-3 py-3">
                    <div v-if="t.advance + t.on_time + t.late" class="flex h-2 w-36 overflow-hidden rounded-full bg-slate-100"
                      :title="`${t.advance} advance · ${t.on_time} on time · ${t.late} late`">
                      <div class="bg-emerald-500" :style="{ width: t.advance_pct + '%' }" />
                      <div class="bg-sky-500" :style="{ width: t.on_time_pct + '%' }" />
                      <div class="bg-rose-500" :style="{ width: t.late_pct + '%' }" />
                    </div>
                    <span v-else class="text-slate-300">—</span>
                  </td>
                  <td class="px-3 py-3 text-right tabular-nums" :class="t.late_pct > rules.usually_late_above ? 'font-semibold text-rose-600' : 'text-slate-700'">
                    {{ t.advance + t.on_time + t.late ? pct(t.late_pct) : '—' }}
                  </td>
                  <td class="px-3 py-3">
                    <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ring-1', HABIT[t.habit].cls]">{{ HABIT[t.habit].label }}</span>
                  </td>
                  <td class="px-3 py-3">
                    <span v-if="!t.coverage.sections_total" class="text-slate-300">—</span>
                    <span v-else :class="['inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1',
                      t.coverage.complete ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-amber-50 text-amber-700 ring-amber-200']">
                      {{ t.coverage.sections_plotted }}/{{ t.coverage.sections_total }}
                      {{ t.coverage.complete ? 'all plotted' : 'incomplete' }}
                    </span>
                  </td>
                  <td class="whitespace-nowrap px-4 py-3 text-xs text-slate-500">{{ stamp(t.last_plotted_at) }}</td>
                </tr>

                <tr v-if="openId === t.teacher_id" class="bg-slate-50/60">
                  <td colspan="8" class="px-4 pb-5 pt-2 sm:px-8">
                    <div v-if="t.coverage.subjects.some(s => !s.complete)" class="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                      <p class="font-semibold">Section coverage</p>
                      <ul class="mt-1 space-y-1">
                        <template v-for="s in t.coverage.subjects" :key="s.subject">
                          <li v-if="!s.complete">
                            <strong>{{ s.subject }}</strong> — plotted in {{ s.sections_plotted }} of {{ s.sections_total }} sections.
                            <span v-if="s.missing_sections.length">No plot in {{ s.missing_sections.join(', ') }}.</span>
                            <span v-for="g in s.gaps" :key="g" class="block text-amber-800/80">{{ g }}</span>
                            <span v-if="s.gap_count > s.gaps.length" class="block text-amber-800/80">and {{ s.gap_count - s.gaps.length }} more.</span>
                          </li>
                        </template>
                      </ul>
                    </div>

                    <p v-if="detailLoading && !details[t.teacher_id]" class="py-4 text-sm text-slate-400">Loading plots…</p>
                    <p v-else-if="detailError" class="py-4 text-sm text-rose-600">{{ detailError }}</p>
                    <div v-else-if="details[t.teacher_id]?.length" class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                      <table class="min-w-full text-left text-xs">
                        <thead>
                          <tr class="bg-slate-50 font-semibold uppercase tracking-wide text-slate-500">
                            <th class="px-3 py-2">Assessment</th>
                            <th class="px-3 py-2">Section</th>
                            <th class="px-3 py-2">Week of</th>
                            <th class="px-3 py-2">Plotted</th>
                            <th class="px-3 py-2">Deadline</th>
                            <th class="px-3 py-2">Status</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="p in details[t.teacher_id]" :key="p.assessment_id + p.week_start" class="border-t border-slate-100">
                            <td class="px-3 py-2 text-slate-800">{{ p.title }} <span class="text-slate-400">· {{ p.category }}, Q{{ p.quarter }}</span></td>
                            <td class="whitespace-nowrap px-3 py-2 text-slate-600">{{ p.section }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-slate-600">{{ shortDate(p.week_start) }}</td>
                            <td class="whitespace-nowrap px-3 py-2 tabular-nums text-slate-700">{{ stamp(p.plotted_at) }}</td>
                            <td class="whitespace-nowrap px-3 py-2 tabular-nums text-slate-500">{{ stamp(p.deadline) }}</td>
                            <td class="px-3 py-2">
                              <span :class="['inline-flex rounded-full px-2 py-0.5 font-medium ring-1', STATUS[p.status].cls]">{{ STATUS[p.status].label }}</span>
                              <span class="ml-2 text-slate-400">{{ timing(p) }}</span>
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                    <p v-else class="py-4 text-sm text-slate-400">This teacher has no plots in the selected period.</p>
                  </td>
                </tr>
              </template>
              <tr v-if="!displayed.length">
                <td colspan="8" class="px-4 py-10 text-center text-sm text-slate-400">No teachers match.</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="totalPages > 1" class="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-sm text-slate-500">
          <span>Page {{ currentPage }} of {{ totalPages }} · {{ filtered.length }} teachers</span>
          <div class="flex gap-2">
            <button type="button" :disabled="currentPage === 1" class="rounded-lg border border-slate-200 px-3 py-1.5 hover:bg-slate-50 disabled:opacity-40" @click="currentPage--">Previous</button>
            <button type="button" :disabled="currentPage === totalPages" class="rounded-lg border border-slate-200 px-3 py-1.5 hover:bg-slate-50 disabled:opacity-40" @click="currentPage++">Next</button>
          </div>
        </div>
      </div>

      <!-- How it is measured -->
      <div class="flex gap-3 rounded-xl border border-slate-200 bg-white p-4 text-xs leading-relaxed text-slate-500 shadow-sm">
        <InformationCircleIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
        <p>
          A plot counts once per assessment per week. <strong class="text-slate-700">Advance</strong> is {{ rules.advance_days }} or more days before the deadline,
          <strong class="text-slate-700">On time</strong> is before it, <strong class="text-slate-700">Late</strong> is after it.
          Plots made by an administrator or inside a revision window you opened are shown as Revision / admin and are not counted against the teacher.
          A habit label needs at least {{ rules.min_plots }} counted plots; "Usually late" means more than {{ rules.usually_late_above }}% late.
          Plot times recorded before this report existed cannot say who made the entry, so older admin entries may show as late.
        </p>
      </div>
    </div>
  </AdminLayout>
</template>
