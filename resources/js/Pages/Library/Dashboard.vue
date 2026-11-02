<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { Bar, Line } from 'vue-chartjs'
import {
  Chart as ChartJS, Tooltip, Legend, BarElement, LineElement, PointElement,
  CategoryScale, LinearScale, Filler,
} from 'chart.js'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import { STATUS, withAlpha, gradientFill } from '@/Utils/chartTheme'
import {
  UserGroupIcon, BookOpenIcon, ClockIcon, ExclamationTriangleIcon, ArchiveBoxIcon,
  ArrowTrendingUpIcon, ArrowTrendingDownIcon, ArrowPathRoundedSquareIcon,
} from '@heroicons/vue/24/outline'

ChartJS.register(Tooltip, Legend, BarElement, LineElement, PointElement, CategoryScale, LinearScale, Filler)

const props = defineProps({
  range: { type: String, default: '30d' },
  data: { type: Object, required: true },
})

const MALE = '#0068D6'
const FEMALE = '#D97706'
const OTHER = '#CBD5E1'

const ranges = [
  { key: 'today', label: 'Today' },
  { key: '7d', label: '7 days' },
  { key: '30d', label: '30 days' },
  { key: 'month', label: 'This month' },
  { key: 'sy', label: 'School year' },
]
function setRange(key) {
  router.get(route('library.dashboard'), { range: key }, { preserveScroll: true, preserveState: false, replace: true })
}

const fmt = (n) => Number(n || 0).toLocaleString('en-PH')
const shortDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
const longDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const rangeLabel = computed(() => props.data.range.from === props.data.range.to
  ? longDate(props.data.range.from)
  : `${longDate(props.data.range.from)} – ${longDate(props.data.range.to)}`)

// ── KPIs ─────────────────────────────────────────────────────────────────────
function delta(cur, prev) {
  if (!prev) return cur ? { text: 'new', up: true } : null
  const pct = Math.round(((cur - prev) / prev) * 100)
  if (pct > 999) return { text: '>999%', up: true }
  return { text: `${pct > 0 ? '+' : ''}${pct}%`, up: pct >= 0 }
}
const k = computed(() => props.data.kpis)
const kpiCards = computed(() => [
  { label: 'Visitors today', value: k.value.visitors_today, sub: `${fmt(k.value.unique_today)} unique`, icon: UserGroupIcon, spark: k.value.spark_visits },
  { label: 'Visits in period', value: k.value.visits_range, delta: delta(k.value.visits_range, k.value.visits_prev), sub: 'vs previous period', icon: ArrowPathRoundedSquareIcon },
  { label: 'Borrowed in period', value: k.value.borrowed_range, delta: delta(k.value.borrowed_range, k.value.borrowed_prev), sub: `${fmt(k.value.borrowed_today)} today`, icon: BookOpenIcon, spark: k.value.spark_borrows },
  { label: 'Currently out', value: k.value.currently_out, sub: 'not yet returned', icon: ClockIcon },
  { label: 'Overdue', value: k.value.overdue, sub: 'school days past due', icon: ExclamationTriangleIcon, alert: k.value.overdue > 0 },
  { label: 'Collection', value: k.value.collection_total, sub: `${fmt(k.value.collection_available)} available`, icon: ArchiveBoxIcon },
])

function sparkPath(values) {
  if (!values?.length) return ''
  const max = Math.max(...values, 1)
  const w = 96, h = 28
  return values.map((v, i) => `${i ? 'L' : 'M'}${((i / (values.length - 1 || 1)) * w).toFixed(1)},${(h - 2 - (v / max) * (h - 4)).toFixed(1)}`).join(' ')
}

// ── Daily traffic ────────────────────────────────────────────────────────────
const trafficTab = ref('sex')
const tabs = [{ key: 'sex', label: 'By sex' }, { key: 'section', label: 'By section' }, { key: 'grade', label: 'By grade' }]

const gridCommon = { grid: { display: false }, border: { display: false } }
const dailyChart = computed(() => {
  const d = props.data.traffic.daily
  return {
    labels: d.map((r) => shortDate(r.date)),
    datasets: [
      { label: 'Male', data: d.map((r) => r.Male), backgroundColor: MALE, borderRadius: 3, stack: 's', maxBarThickness: 22 },
      { label: 'Female', data: d.map((r) => r.Female), backgroundColor: FEMALE, borderRadius: 3, stack: 's', maxBarThickness: 22 },
      ...(d.some((r) => r.Unspecified) ? [{ label: 'Not recorded', data: d.map((r) => r.Unspecified), backgroundColor: OTHER, borderRadius: 3, stack: 's', maxBarThickness: 22 }] : []),
    ],
  }
})
const dailyOptions = {
  scales: { x: { stacked: true, ...gridCommon, ticks: { maxTicksLimit: 12, maxRotation: 0 } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } },
  plugins: { legend: { position: 'bottom' } },
}

const sectionRows = computed(() => props.data.traffic.sections)
const sectionChart = computed(() => {
  const rows = sectionRows.value.slice(0, 20)
  return {
    labels: rows.map((r) => r.section),
    datasets: [
      { label: 'Male', data: rows.map((r) => r.male), backgroundColor: MALE, stack: 's', borderRadius: 2, maxBarThickness: 16 },
      { label: 'Female', data: rows.map((r) => r.female), backgroundColor: FEMALE, stack: 's', borderRadius: 2, maxBarThickness: 16 },
    ],
  }
})
const sectionHeight = computed(() => Math.max(240, Math.min(sectionRows.value.length, 20) * 26 + 70))
const sectionOptions = {
  indexAxis: 'y',
  scales: { x: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }, y: { stacked: true, ...gridCommon } },
  plugins: { legend: { position: 'bottom' } },
}

const gradeChart = computed(() => {
  const g = props.data.traffic.grades
  return {
    labels: g.map((r) => `Grade ${r.grade}`),
    datasets: [
      { label: 'Male', data: g.map((r) => r.male), backgroundColor: MALE, borderRadius: 3, maxBarThickness: 28 },
      { label: 'Female', data: g.map((r) => r.female), backgroundColor: FEMALE, borderRadius: 3, maxBarThickness: 28 },
    ],
  }
})
const gradeOptions = {
  scales: { x: gridCommon, y: { beginAtZero: true, ticks: { precision: 0 } } },
  plugins: { legend: { position: 'bottom' } },
}

const sexTotals = computed(() => {
  const s = props.data.traffic.by_sex
  const total = s.Male + s.Female + s.Unspecified
  return { ...s, total, malePct: total ? Math.round((s.Male / total) * 100) : 0, femalePct: total ? Math.round((s.Female / total) * 100) : 0 }
})

// ── Busy hours heatmap ───────────────────────────────────────────────────────
const weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri']
const hours = computed(() => {
  const hs = props.data.traffic.heatmap.map((c) => c.hour)
  const lo = Math.min(7, ...(hs.length ? hs : [7]))
  const hi = Math.max(17, ...(hs.length ? hs : [17]))
  return Array.from({ length: hi - lo + 1 }, (_, i) => lo + i)
})
const heatMax = computed(() => Math.max(1, ...props.data.traffic.heatmap.map((c) => c.count)))
const heatCell = (wd, hr) => props.data.traffic.heatmap.find((c) => c.weekday === wd && c.hour === hr)?.count || 0
const heatStyle = (n) => (n ? { backgroundColor: withAlpha('#0068D6', 0.12 + 0.88 * (n / heatMax.value)), color: n / heatMax.value > 0.55 ? '#fff' : '#0A2A5E' } : {})
const hourLabel = (h) => `${h % 12 || 12}${h < 12 ? 'a' : 'p'}`

// ── Borrowings ───────────────────────────────────────────────────────────────
const trendChart = computed(() => {
  const t = props.data.borrowings.trend
  return {
    labels: t.map((r) => shortDate(r.date)),
    datasets: [
      { label: 'Borrowed', data: t.map((r) => r.borrowed), borderColor: MALE, backgroundColor: gradientFill(MALE), fill: true, cubicInterpolationMode: 'monotone', pointRadius: 0, borderWidth: 2 },
      { label: 'Returned', data: t.map((r) => r.returned), borderColor: '#0D9488', backgroundColor: 'transparent', cubicInterpolationMode: 'monotone', pointRadius: 0, borderWidth: 2 },
    ],
  }
})
const trendOptions = {
  interaction: { mode: 'index', intersect: false },
  scales: { x: { ...gridCommon, ticks: { maxTicksLimit: 10, maxRotation: 0 } }, y: { beginAtZero: true, ticks: { precision: 0 } } },
  plugins: { legend: { position: 'bottom' } },
}
const maxOf = (rows) => Math.max(1, ...rows.map((r) => r.count))

// ── Collections ──────────────────────────────────────────────────────────────
const statusTone = (name) => ({
  Available: STATUS.success, Borrowed: MALE, 'Under Repair': STATUS.warning, Damaged: '#EA580C',
  Missing: STATUS.danger, Lost: '#BE123C',
}[name] || '#94A3B8')
const statusTotal = computed(() => props.data.collections.by_status.reduce((a, r) => a + r.count, 0) || 1)

// ── People ───────────────────────────────────────────────────────────────────
const mixRows = computed(() => {
  const m = props.data.people.mix
  const rows = [
    { name: 'Students', count: m.student, color: MALE },
    { name: 'Faculty', count: m.faculty, color: '#0D9488' },
    { name: 'Staff', count: m.staff, color: FEMALE },
  ]
  if (m.unmatched) rows.push({ name: 'Unmatched IDs', count: m.unmatched, color: OTHER })
  return rows
})
const mixTotal = computed(() => mixRows.value.reduce((a, r) => a + r.count, 0) || 1)
const residencyTone = { 'Regional Scholar': MALE, 'City Scholar': '#0D9488', Unclassified: OTHER }
</script>

<template>
  <Head title="Library Dashboard" />
  <AdminLayout title="Library Dashboard">
    <div class="space-y-6">
      <AppPageHeader title="Library Dashboard" :subtitle="rangeLabel">
        <template #actions>
          <div class="inline-flex max-w-full overflow-x-auto rounded-lg bg-slate-100 p-0.5 text-sm" role="tablist" aria-label="Date range">
            <button
              v-for="r in ranges" :key="r.key" role="tab" :aria-selected="range === r.key"
              class="shrink-0 rounded-md px-3 py-1.5 font-medium transition-colors"
              :class="range === r.key ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'"
              @click="setRange(r.key)"
            >{{ r.label }}</button>
          </div>
        </template>
      </AppPageHeader>

      <!-- KPI row -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
        <div v-for="c in kpiCards" :key="c.label" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
          <div class="flex items-center justify-between">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ c.label }}</p>
            <component :is="c.icon" class="h-4 w-4" :class="c.alert ? 'text-red-500' : 'text-slate-400'" />
          </div>
          <div class="mt-2 flex items-end justify-between gap-2">
            <p class="font-heading text-2xl font-semibold tabular-nums" :class="c.alert ? 'text-red-600' : 'text-slate-900'">{{ fmt(c.value) }}</p>
            <svg v-if="c.spark" viewBox="0 0 96 28" class="h-7 w-24 shrink-0" aria-hidden="true">
              <path :d="sparkPath(c.spark)" fill="none" stroke="#0068D6" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
          </div>
          <p class="mt-1 flex items-center gap-1.5 text-xs text-slate-500">
            <span v-if="c.delta" class="inline-flex items-center gap-0.5 font-medium" :class="c.delta.up ? 'text-emerald-600' : 'text-red-600'">
              <component :is="c.delta.up ? ArrowTrendingUpIcon : ArrowTrendingDownIcon" class="h-3.5 w-3.5" />{{ c.delta.text }}
            </span>
            <span>{{ c.sub }}</span>
          </p>
        </div>
      </div>

      <!-- Daily traffic -->
      <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="text-sm font-semibold text-slate-900">Daily traffic</h2>
            <p class="text-xs text-slate-500">Library visits from kiosk scans, recorded with the sex and section at the time of the scan.</p>
          </div>
          <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-sm" role="tablist">
            <button
              v-for="t in tabs" :key="t.key" role="tab" :aria-selected="trafficTab === t.key"
              class="shrink-0 rounded-md px-3 py-1.5 font-medium transition-colors"
              :class="trafficTab === t.key ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'"
              @click="trafficTab = t.key"
            >{{ t.label }}</button>
          </div>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_220px]">
          <div class="min-w-0">
            <div v-if="trafficTab === 'sex'" class="h-72"><Bar :data="dailyChart" :options="dailyOptions" /></div>
            <div v-else-if="trafficTab === 'section'">
              <p v-if="!sectionRows.length" class="py-16 text-center text-sm text-slate-400">No student scans in this period.</p>
              <div v-else :style="{ height: sectionHeight + 'px' }"><Bar :data="sectionChart" :options="sectionOptions" /></div>
              <p v-if="sectionRows.length > 20" class="mt-2 text-xs text-slate-400">Showing the 20 busiest of {{ sectionRows.length }} sections.</p>
            </div>
            <div v-else class="h-72"><Bar :data="gradeChart" :options="gradeOptions" /></div>
          </div>

          <div class="space-y-4 lg:border-l lg:border-slate-100 lg:pl-6">
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">All visits</p>
              <p class="font-heading text-3xl font-semibold tabular-nums text-slate-900">{{ fmt(sexTotals.total) }}</p>
            </div>
            <div class="flex h-2 overflow-hidden rounded-full bg-slate-100" role="img" :aria-label="`${sexTotals.malePct}% male, ${sexTotals.femalePct}% female`">
              <div :style="{ width: (sexTotals.total ? sexTotals.Male / sexTotals.total * 100 : 0) + '%', backgroundColor: MALE }"></div>
              <div :style="{ width: (sexTotals.total ? sexTotals.Female / sexTotals.total * 100 : 0) + '%', backgroundColor: FEMALE }"></div>
            </div>
            <dl class="space-y-2 text-sm">
              <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-slate-600"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: MALE }"></span>Male</dt><dd class="font-medium tabular-nums text-slate-900">{{ fmt(sexTotals.Male) }} <span class="text-xs text-slate-400">{{ sexTotals.malePct }}%</span></dd></div>
              <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-slate-600"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: FEMALE }"></span>Female</dt><dd class="font-medium tabular-nums text-slate-900">{{ fmt(sexTotals.Female) }} <span class="text-xs text-slate-400">{{ sexTotals.femalePct }}%</span></dd></div>
              <div v-if="sexTotals.Unspecified" class="flex items-center justify-between"><dt class="flex items-center gap-2 text-slate-600"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: OTHER }"></span>Not recorded</dt><dd class="font-medium tabular-nums text-slate-900">{{ fmt(sexTotals.Unspecified) }}</dd></div>
            </dl>
          </div>
        </div>
      </section>

      <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <!-- Busy hours -->
        <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 xl:col-span-2">
          <h2 class="text-sm font-semibold text-slate-900">Busiest hours</h2>
          <p class="text-xs text-slate-500">Scans by weekday and hour across the period.</p>
          <div class="mt-4 overflow-x-auto">
            <table v-stack-table class="w-full min-w-[460px] border-separate border-spacing-1 text-center text-xs">
              <thead>
                <tr>
                  <th class="w-10"></th>
                  <th v-for="h in hours" :key="h" class="font-medium text-slate-400">{{ hourLabel(h) }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(day, wd) in weekdays" :key="day">
                  <th class="pr-1 text-left font-medium text-slate-500">{{ day }}</th>
                  <td v-for="h in hours" :key="h" class="h-8 rounded-md bg-slate-50 tabular-nums" :style="heatStyle(heatCell(wd, h))" :title="`${day} ${hourLabel(h)}: ${heatCell(wd, h)} scans`">
                    {{ heatCell(wd, h) || '' }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- Who visits -->
        <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
          <h2 class="text-sm font-semibold text-slate-900">Who visits</h2>
          <p class="text-xs text-slate-500">Students, faculty and staff.</p>
          <div class="mt-4 flex h-2 overflow-hidden rounded-full bg-slate-100">
            <div v-for="r in mixRows" :key="r.name" :style="{ width: (r.count / mixTotal * 100) + '%', backgroundColor: r.color }"></div>
          </div>
          <dl class="mt-3 space-y-2 text-sm">
            <div v-for="r in mixRows" :key="r.name" class="flex items-center justify-between">
              <dt class="flex items-center gap-2 text-slate-600"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: r.color }"></span>{{ r.name }}</dt>
              <dd class="font-medium tabular-nums text-slate-900">{{ fmt(r.count) }}</dd>
            </div>
          </dl>
          <div v-if="data.people.residency.length" class="mt-5 border-t border-slate-100 pt-4">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Student residency</p>
            <dl class="mt-2 space-y-2 text-sm">
              <div v-for="r in data.people.residency" :key="r.name" class="flex items-center justify-between">
                <dt class="flex items-center gap-2 text-slate-600"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: residencyTone[r.name] || OTHER }"></span>{{ r.name }}</dt>
                <dd class="font-medium tabular-nums text-slate-900">{{ fmt(r.count) }}</dd>
              </div>
            </dl>
          </div>
        </section>
      </div>

      <!-- Borrowings -->
      <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 xl:col-span-2">
          <h2 class="text-sm font-semibold text-slate-900">Borrowings</h2>
          <p class="text-xs text-slate-500">Borrowed and returned per day.</p>
          <div class="mt-4 h-64"><Line :data="trendChart" :options="trendOptions" /></div>
          <div class="mt-5 grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Most borrowed categories</p>
              <p v-if="!data.borrowings.by_category.length" class="mt-3 text-sm text-slate-400">No borrowings in this period.</p>
              <ul v-else class="mt-2 space-y-2">
                <li v-for="r in data.borrowings.by_category" :key="r.name" class="text-sm">
                  <div class="flex justify-between"><span class="truncate text-slate-600">{{ r.name }}</span><span class="tabular-nums font-medium text-slate-900">{{ fmt(r.count) }}</span></div>
                  <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: (r.count / maxOf(data.borrowings.by_category) * 100) + '%' }"></div></div>
                </li>
              </ul>
            </div>
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Most borrowed titles</p>
              <p v-if="!data.borrowings.top_titles.length" class="mt-3 text-sm text-slate-400">No borrowings in this period.</p>
              <ol v-else class="mt-2 space-y-2 text-sm">
                <li v-for="(t, i) in data.borrowings.top_titles" :key="t.title" class="flex items-baseline gap-2">
                  <span class="w-4 text-xs tabular-nums text-slate-400">{{ i + 1 }}</span>
                  <span class="flex-1 truncate text-slate-700" :title="t.title">{{ t.title }}</span>
                  <span class="tabular-nums font-medium text-slate-900">{{ t.count }}</span>
                </li>
              </ol>
            </div>
          </div>
        </section>

        <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
          <div class="flex items-center justify-between">
            <h2 class="text-sm font-semibold text-slate-900">Overdue now</h2>
            <a :href="route('library.borrowings.index')" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Circulation Services</a>
          </div>
          <p class="text-xs text-slate-500">School days past due; weekends, holidays and suspensions excluded.</p>
          <p v-if="!data.borrowings.overdue_list.length" class="py-10 text-center text-sm text-slate-400">Nothing is overdue.</p>
          <ul v-else class="mt-3 divide-y divide-slate-100">
            <li v-for="o in data.borrowings.overdue_list" :key="o.id" class="flex items-center justify-between gap-3 py-2.5">
              <div class="min-w-0">
                <p class="truncate text-sm font-medium text-slate-800" :title="o.title">{{ o.title }}</p>
                <p class="truncate text-xs text-slate-500">{{ o.borrower ? o.borrower + ' · ' : '' }}due {{ shortDate(o.due_date) }}</p>
              </div>
              <span class="shrink-0 rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700">{{ o.days }} day{{ o.days === 1 ? '' : 's' }}</span>
            </li>
          </ul>
        </section>
      </div>

      <!-- Collections + top visitors -->
      <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 xl:col-span-2">
          <h2 class="text-sm font-semibold text-slate-900">Library collections</h2>
          <p class="text-xs text-slate-500">{{ fmt(k.collection_total) }} copies by status, type and category.</p>
          <div class="mt-4 flex h-3 overflow-hidden rounded-full bg-slate-100">
            <div v-for="r in data.collections.by_status" :key="r.name" :style="{ width: (r.count / statusTotal * 100) + '%', backgroundColor: statusTone(r.name) }" :title="`${r.name}: ${r.count}`"></div>
          </div>
          <div class="mt-3 flex flex-wrap gap-x-5 gap-y-1.5 text-sm">
            <span v-for="r in data.collections.by_status" :key="r.name" class="flex items-center gap-2 text-slate-600">
              <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: statusTone(r.name) }"></span>{{ r.name }}
              <span class="tabular-nums font-medium text-slate-900">{{ fmt(r.count) }}</span>
            </span>
          </div>
          <div class="mt-5 grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">By type</p>
              <ul class="mt-2 space-y-2">
                <li v-for="r in data.collections.by_type" :key="r.name" class="text-sm">
                  <div class="flex justify-between"><span class="text-slate-600">{{ r.name }}</span><span class="tabular-nums font-medium text-slate-900">{{ fmt(r.count) }}</span></div>
                  <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: (r.count / maxOf(data.collections.by_type) * 100) + '%' }"></div></div>
                </li>
              </ul>
            </div>
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Top categories</p>
              <ul class="mt-2 space-y-2">
                <li v-for="r in data.collections.by_category" :key="r.name" class="text-sm">
                  <div class="flex justify-between"><span class="truncate text-slate-600">{{ r.name }}</span><span class="tabular-nums font-medium text-slate-900">{{ fmt(r.count) }}</span></div>
                  <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-sky-500" :style="{ width: (r.count / maxOf(data.collections.by_category) * 100) + '%' }"></div></div>
                </li>
              </ul>
            </div>
          </div>
        </section>

        <section class="min-w-0 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
          <div class="flex items-center justify-between">
            <h2 class="text-sm font-semibold text-slate-900">Most frequent visitors</h2>
            <a :href="route('library.reports.index')" class="text-xs font-medium text-indigo-600 hover:text-indigo-800">Reports</a>
          </div>
          <p v-if="!data.people.top_visitors.length" class="py-10 text-center text-sm text-slate-400">No visits in this period.</p>
          <ol v-else class="mt-3 divide-y divide-slate-100">
            <li v-for="(p, i) in data.people.top_visitors" :key="p.name + i" class="flex items-center gap-3 py-2.5">
              <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-medium tabular-nums text-slate-600">{{ i + 1 }}</span>
              <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-slate-800">{{ p.name || 'Unnamed' }}</p>
                <p class="truncate text-xs text-slate-500">{{ p.type === 'employee' ? 'Employee' : (p.section || 'Student') }}</p>
              </div>
              <span class="tabular-nums text-sm font-medium text-slate-900">{{ p.visits }}</span>
            </li>
          </ol>
        </section>
      </div>
    </div>
  </AdminLayout>
</template>
