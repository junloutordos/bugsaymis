<script setup>
import { computed, watch, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import GeographicOriginMap from '@/Components/Registrar/GeographicOriginMap.vue'
import {
  UsersIcon,
  ExclamationTriangleIcon,
  TrophyIcon,
} from '@heroicons/vue/24/outline'
import { Bar, Doughnut } from 'vue-chartjs'
import { BRAND, CHART_COLORS, STATUS } from '@/Utils/chartTheme'
import {
  Chart as ChartJS,
  CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend,
} from 'chart.js'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend)

const props = defineProps({
  schoolYears:           Array,
  selectedSchoolYear:    Number,
  totals:                Object,
  enrollmentByGrade:     Array,
  sectionStats:          Array,
  standingDist:          Object,
  honorsDist:            Object,
  atRisk:                Array,
  gwaBuckets:            Object,
  sexDist:               Object,
  ageByGrade:            Object,
  enrollmentTypeDist:    Object,
  statusMix:             Object,
  pendingPlacementCount: Number,
  geographic:            Object,
})

const schoolYearId = ref(props.selectedSchoolYear)
watch(schoolYearId, (val) => {
  router.get(route('registrar.analytics.index'), { school_year_id: val }, { preserveState: true })
})

function atRiskColor(failedCount) {
  return failedCount >= 3 ? 'red' : 'amber'
}

// "Actively enrolled" means actually placed in a section — totals.enrolled
// also includes students pending section placement (see the KPI card for
// those separately), so they're excluded here rather than double-counted.
const activelyEnrolledCount = computed(() => props.totals.enrolled - props.pendingPlacementCount)

// ── Enrollment by grade: stacked bar (all 6 statuses) ───────────────────────
const STATUS_KEYS = ['enrolled', 'dropped', 'transferred', 'on_leave', 'completed', 'withdrawn']
const STATUS_LABELS = { enrolled: 'Enrolled', dropped: 'Dropped', transferred: 'Transferred Out', on_leave: 'On Leave', completed: 'Completed', withdrawn: 'Withdrawn' }
const STATUS_COLORS = { enrolled: STATUS.success, dropped: STATUS.danger, transferred: STATUS.warning, on_leave: CHART_COLORS[2], completed: CHART_COLORS[4], withdrawn: CHART_COLORS[5] }

const enrollmentChartData = computed(() => ({
  labels: props.enrollmentByGrade.map(r => r.label),
  datasets: STATUS_KEYS.map(key => ({
    label:           STATUS_LABELS[key],
    data:            props.enrollmentByGrade.map(r => r[key]),
    backgroundColor: STATUS_COLORS[key],
  })),
}))
const enrollmentChartOptions = {
  plugins: { legend: { position: 'bottom' } },
  scales: {
    x: { stacked: true },
    y: { stacked: true, beginAtZero: true, ticks: { stepSize: 1 } },
  },
}

// ── Section utilisation: bar chart ──────────────────────────────────────────
// 28px per row keeps each bar/label legible regardless of how many sections
// the school year has (was a fixed h-64 that crushed 23+ rows into ~11px each).
const sectionChartHeight = computed(() => `${Math.max(256, props.sectionStats.length * 28)}px`)

const sectionChartData = computed(() => ({
  labels: props.sectionStats.map(s => `Gr.${s.grade} ${s.name}`),
  datasets: [{
    label:           '% of 30-scholar standard',
    data:            props.sectionStats.map(s => s.pct),
    backgroundColor: props.sectionStats.map(s => s.pct >= 95 ? STATUS.danger : s.pct >= 80 ? STATUS.warning : BRAND),
  }],
}))
const sectionChartOptions = {
  indexAxis: 'y',
  plugins: {
    legend: { display: false },
    tooltip: {
      callbacks: {
        label: (ctx) => {
          const s = props.sectionStats[ctx.dataIndex]
          return `${s.enrolled} / 30 scholars (${s.pct}%)`
        },
      },
    },
  },
  scales: { x: { beginAtZero: true, max: 110, ticks: { callback: (v) => `${v}%` } } },
}

// ── Demographics: sex donut ──────────────────────────────────────────────────
const sexChartData = computed(() => ({
  labels: Object.keys(props.sexDist),
  datasets: [{ data: Object.values(props.sexDist), backgroundColor: [CHART_COLORS[0], CHART_COLORS[1], CHART_COLORS[2]] }],
}))
const donutOptions = { plugins: { legend: { position: 'bottom' } } }

// ── Demographics: average age by grade ────────────────────────────────────────
const ageChartData = computed(() => ({
  labels: Object.keys(props.ageByGrade).map(g => `Grade ${g}`),
  datasets: [{ label: 'Average age', data: Object.values(props.ageByGrade), backgroundColor: BRAND }],
}))
const ageChartOptions = {
  plugins: { legend: { display: false } },
  scales: { y: { beginAtZero: false } },
}

// ── Demographics: enrollment type donut ───────────────────────────────────────
const ENROLLMENT_TYPE_LABELS = { new: 'New', returning: 'Returning', transferee: 'Transferee', returnee: 'Returnee' }
const enrollmentTypeChartData = computed(() => ({
  labels: Object.keys(props.enrollmentTypeDist).map(k => ENROLLMENT_TYPE_LABELS[k] ?? k),
  datasets: [{ data: Object.values(props.enrollmentTypeDist), backgroundColor: CHART_COLORS }],
}))

// ── Demographics: full status mix donut ───────────────────────────────────────
const statusMixChartData = computed(() => {
  const keys = STATUS_KEYS.filter(k => props.statusMix[k] > 0)
  return {
    labels: keys.map(k => STATUS_LABELS[k]),
    datasets: [{ data: keys.map(k => props.statusMix[k]), backgroundColor: keys.map(k => STATUS_COLORS[k]) }],
  }
})

// ── Academic standing: horizontal bar ────────────────────────────────────────
const STANDING_COLORS = { Promoted: BRAND, Retained: STATUS.warning, Excluded: STATUS.danger }
const standingChartData = computed(() => ({
  labels: Object.keys(props.standingDist),
  datasets: [{
    data: Object.values(props.standingDist),
    backgroundColor: Object.keys(props.standingDist).map(k => STANDING_COLORS[k] ?? CHART_COLORS[3]),
  }],
}))
const standingChartOptions = {
  indexAxis: 'y',
  plugins: { legend: { display: false } },
  scales: { x: { beginAtZero: true, ticks: { stepSize: 1 } } },
}

// ── GWA distribution: bar chart ───────────────────────────────────────────────
const GWA_ORDER = ['1.00–1.25','1.26–1.50','1.51–1.75','1.76–2.00','2.01–2.50','2.51–3.00','> 3.00 (Failed)']
const GWA_COLORS = ['#15803d','#16a34a','#65a30d','#ca8a04','#f97316','#ef4444','#991b1b']
const gwaChartData = computed(() => ({
  labels: GWA_ORDER,
  datasets: [{ data: GWA_ORDER.map(label => props.gwaBuckets[label] ?? 0), backgroundColor: GWA_COLORS }],
}))
const gwaChartOptions = {
  plugins: { legend: { display: false } },
  scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } },
}

// ── Honors: donut ──────────────────────────────────────────────────────────────
const HONORS_ORDER = ['With Highest Honors', 'With High Honors', 'With Honors']
const HONORS_COLORS = ['#b45309', '#d97706', '#f59e0b']
const honorsChartData = computed(() => {
  const present = HONORS_ORDER.filter(h => props.honorsDist[h])
  return {
    labels: present,
    datasets: [{ data: present.map(h => props.honorsDist[h]), backgroundColor: present.map((_, i) => HONORS_COLORS[i]) }],
  }
})
</script>

<template>
  <Head title="Registrar Analytics" />
  <AdminLayout title="Registrar Analytics">
    <div class="space-y-6">

      <AppPageHeader title="Registrar Analytics">
        <template #actions>
          <select
            v-model="schoolYearId"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          >
            <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">
              {{ sy.name }}{{ sy.is_current ? ' (Current)' : '' }}
            </option>
          </select>
        </template>
      </AppPageHeader>

      <!-- KPI header -->
      <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
        <AppCard class="text-center">
          <p class="text-xs text-slate-500 mb-1">Actively Enrolled</p>
          <p class="text-2xl font-bold text-indigo-600">{{ activelyEnrolledCount.toLocaleString('en-PH') }}</p>
        </AppCard>
        <AppCard class="text-center">
          <p class="text-xs text-slate-500 mb-1">Pending Placement</p>
          <p class="text-2xl font-bold text-amber-500">{{ pendingPlacementCount.toLocaleString('en-PH') }}</p>
        </AppCard>
        <AppCard class="text-center">
          <p class="text-xs text-slate-500 mb-1">Withdrawn</p>
          <p class="text-2xl font-bold text-purple-600">{{ totals.withdrawn.toLocaleString('en-PH') }}</p>
        </AppCard>
        <AppCard class="text-center">
          <p class="text-xs text-slate-500 mb-1">Dropped / Transferred</p>
          <p class="text-2xl font-bold text-red-500">{{ (totals.dropped + totals.transferred).toLocaleString('en-PH') }}</p>
        </AppCard>
        <AppCard class="text-center">
          <p class="text-xs text-slate-500 mb-1">At-Risk</p>
          <p class="text-2xl font-bold text-red-600">{{ atRisk.length.toLocaleString('en-PH') }}</p>
        </AppCard>
      </div>

      <!-- Enrollment + Section utilisation -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <AppCard>
          <template #header>
            <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2">
              <UsersIcon class="w-4 h-4 text-indigo-600" />
              Enrollment by Grade & Status
            </h2>
          </template>
          <div class="h-64"><Bar :data="enrollmentChartData" :options="enrollmentChartOptions" /></div>
        </AppCard>

        <!-- Section utilisation: card height matches the Enrollment card (h-64)
             so the two stay aligned in the row; the chart itself keeps its
             28px-per-section row height inside that box and scrolls when a
             school year has more sections than fit (23+ sections made a
             non-scrolling fixed box unreadable). -->
        <AppCard title="Section Utilisation (% of 30-scholar standard)">
          <div class="h-64 overflow-y-auto">
            <div :style="{ height: sectionChartHeight }">
              <Bar v-if="sectionStats.length" :data="sectionChartData" :options="sectionChartOptions" />
              <div v-else class="flex items-center justify-center h-full text-slate-300 text-sm">No sections found for this school year.</div>
            </div>
          </div>
        </AppCard>
      </div>

      <!-- Demographics -->
      <AppCard title="Demographics">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
          <div>
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2 text-center">Sex</p>
            <div class="h-48"><Doughnut :data="sexChartData" :options="donutOptions" /></div>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2 text-center">Average Age by Grade</p>
            <div class="h-48"><Bar :data="ageChartData" :options="ageChartOptions" /></div>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2 text-center">Enrollment Type</p>
            <div class="h-48"><Doughnut :data="enrollmentTypeChartData" :options="donutOptions" /></div>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2 text-center">Status Mix</p>
            <div class="h-48"><Doughnut :data="statusMixChartData" :options="donutOptions" /></div>
          </div>
        </div>
      </AppCard>

      <!-- Geographic origin -->
      <AppCard title="Geographic Origin of Scholars">
        <GeographicOriginMap :geographic="geographic" :school-year-id="schoolYearId" />
      </AppCard>

      <!-- Academic: standing, GWA -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <AppCard title="Academic Standing Distribution">
          <div class="h-56">
            <Bar v-if="Object.keys(standingDist).length" :data="standingChartData" :options="standingChartOptions" />
            <div v-else class="flex items-center justify-center h-full text-slate-300 text-sm">No standing data computed yet.</div>
          </div>
        </AppCard>

        <AppCard title="GWA Distribution">
          <div class="h-56"><Bar :data="gwaChartData" :options="gwaChartOptions" /></div>
        </AppCard>
      </div>

      <!-- Honors + At-risk -->
      <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        <AppCard>
          <template #header>
            <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2">
              <TrophyIcon class="w-4 h-4 text-amber-500" />
              Honors Awardees
            </h2>
          </template>
          <div class="h-48 flex items-center justify-center">
            <Doughnut v-if="Object.keys(honorsDist).length" :data="honorsChartData" :options="donutOptions" />
            <div v-else class="text-slate-300 text-xs">No honors data yet.</div>
          </div>
        </AppCard>

        <AppCard class="lg:col-span-2">
          <template #header>
            <h2 class="font-heading text-sm font-semibold text-slate-900 flex items-center gap-2">
              <ExclamationTriangleIcon class="w-4 h-4 text-red-500" />
              At-Risk (Failed Subjects)
            </h2>
          </template>
          <div v-if="atRisk.length === 0" class="text-slate-400 text-sm text-center py-6">
            No at-risk data yet.
          </div>
          <div v-else class="space-y-1.5">
            <div v-for="row in atRisk" :key="row.student_id" class="flex items-center justify-between text-sm">
              <span class="text-slate-600 tabular-nums">ID {{ row.student_id }}</span>
              <AppBadge :color="atRiskColor(row.failed_count)">{{ row.failed_count }} failed</AppBadge>
            </div>
            <p class="text-xs text-slate-400 mt-2">Showing top 20 students by failed subject count.</p>
          </div>
        </AppCard>
      </div>

    </div>
  </AdminLayout>
</template>
