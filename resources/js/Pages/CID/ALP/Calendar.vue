<script setup>
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import { subjectColor, subjectColorStyle } from '@/Utils/subjectColor.js'
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  MapPinIcon,
  ClockIcon,
  ArrowTopRightOnSquareIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  activities: { type: Array, default: () => [] },
  schoolYears: { type: Array, default: () => [] },
  selectedSchoolYearId: [Number, String],
  clubs: { type: Array, default: () => [] },
})

const STATUSES = [
  { value: 'draft', label: 'Draft' },
  { value: 'submitted', label: 'Submitted' },
  { value: 'approved', label: 'Approved' },
  { value: 'completed', label: 'Completed' },
  { value: 'returned', label: 'Returned' },
]

const summarySemester = ref('')
const summaryUrl = computed(() => route('alp.calendar.summary.pdf', { school_year_id: props.selectedSchoolYearId, ...(summarySemester.value ? { semester: summarySemester.value } : {}) }))
const selectYear = (schoolYearId) => router.get(route('alp.calendar.index'), { school_year_id: schoolYearId }, { preserveState: true })

// --- Filters (client-side only — the full school year's activities are already loaded) ---
const selectedClubs = ref(props.clubs.map(c => c.code))
const selectedStatuses = ref(STATUSES.map(s => s.value))

function toggleClub(code) {
  selectedClubs.value = selectedClubs.value.includes(code)
    ? selectedClubs.value.filter(c => c !== code)
    : [...selectedClubs.value, code]
}
function toggleStatus(status) {
  selectedStatuses.value = selectedStatuses.value.includes(status)
    ? selectedStatuses.value.filter(s => s !== status)
    : [...selectedStatuses.value, status]
}

const visibleActivities = computed(() => props.activities.filter(
  a => selectedClubs.value.includes(a.program_code) && selectedStatuses.value.includes(a.status),
))

// --- Month grid ---
const today = new Date()
const viewYear = ref(today.getFullYear())
const viewMonth = ref(today.getMonth()) // 0-11

const monthLabel = computed(() => new Date(viewYear.value, viewMonth.value, 1)
  .toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }))

function shiftMonth(delta) {
  const d = new Date(viewYear.value, viewMonth.value + delta, 1)
  viewYear.value = d.getFullYear()
  viewMonth.value = d.getMonth()
}
function goToday() {
  viewYear.value = today.getFullYear()
  viewMonth.value = today.getMonth()
}

function pad(n) { return String(n).padStart(2, '0') }
function toDateKey(d) { return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}` }
const todayKey = toDateKey(today)

// 6 fixed rows (42 cells) so every month renders the same grid height.
const gridDays = computed(() => {
  const firstOfMonth = new Date(viewYear.value, viewMonth.value, 1)
  const start = new Date(firstOfMonth)
  start.setDate(start.getDate() - start.getDay())

  return Array.from({ length: 42 }, (_, i) => {
    const date = new Date(start)
    date.setDate(start.getDate() + i)
    return { date, key: toDateKey(date), inMonth: date.getMonth() === viewMonth.value }
  })
})

function activitiesOn(dateKey) {
  return visibleActivities.value.filter(a => dateKey >= a.start_date && dateKey <= (a.end_date || a.start_date))
}

const MAX_CHIPS = 3

// --- Day agenda modal ---
const showDayModal = ref(false)
const activeDayKey = ref(null)
const activeDayActivities = computed(() => activeDayKey.value ? activitiesOn(activeDayKey.value) : [])
const activeDayLabel = computed(() => activeDayKey.value
  ? new Date(`${activeDayKey.value}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })
  : '')

function openDay(dateKey) {
  if (!activitiesOn(dateKey).length) return
  activeDayKey.value = dateKey
  showDayModal.value = true
}

// --- Presentation helpers ---
function label(value) { return String(value || '').replaceAll('_', ' ').replace(/\b\w/g, c => c.toUpperCase()) }

function formatTime(time) {
  if (!time) return null
  const [h, m] = time.split(':').map(Number)
  return new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit' }).format(new Date(2000, 0, 1, h, m))
}
function timeRange(activity) {
  const start = formatTime(activity.start_time)
  const end = formatTime(activity.end_time)
  if (!start && !end) return 'All day'
  if (start && end) return `${start} – ${end}`
  return start || end
}
function dateRange(activity) {
  if (activity.start_date === activity.end_date) return activity.start_date
  return `${activity.start_date} to ${activity.end_date}`
}

const STATUS_COLOR = { approved: 'green', completed: 'green', submitted: 'amber', draft: 'slate', returned: 'red' }
function statusColor(status) { return STATUS_COLOR[status] || 'slate' }

// Club color = fill/border/text; status = border pattern layered on top, so
// the same club always reads the same color everywhere, while the border
// style alone tells you whether it's confirmed, still pending, or bounced.
const STATUS_BORDER_STYLE = { approved: 'solid', completed: 'solid', submitted: 'dashed', draft: 'dashed', returned: 'dotted' }
function chipStyle(activity) {
  const color = subjectColor(activity.program_code)
  return {
    backgroundColor: color.bg,
    borderColor: activity.status === 'returned' ? '#fb7185' : color.border,
    color: color.text,
    borderStyle: STATUS_BORDER_STYLE[activity.status] || 'solid',
  }
}
function clubDotStyle(code) { return { backgroundColor: subjectColor(code).hex } }
</script>

<template>
  <Head title="ALP Activity Calendar" />
  <AdminLayout title="ALP Activity Calendar">
    <div class="space-y-6">
      <AppPageHeader
        hero
        title="ALP Activity Calendar"
        subtitle="Every club's planned, approved, and completed activities in one schedule — spot venue conflicts and overlapping dates at a glance."
      >
        <template #actions>
          <AppButton as="link" variant="secondary" :href="route('alp.index')">Back to ALP</AppButton>
          <AppSelect v-model="summarySemester" :show-blank="false" aria-label="Semester for the summary" class="min-w-36">
            <option value="">All semesters</option><option value="1st">1st Semester</option><option value="2nd">2nd Semester</option>
          </AppSelect>
          <AppButton data-help="alp-calendar-summary" as="a" variant="secondary" target="_blank" :href="summaryUrl">Summary PDF (DSA-30)</AppButton>
          <AppSelect
            :model-value="selectedSchoolYearId"
            :show-blank="false"
            aria-label="School year"
            class="min-w-40"
            @update:model-value="selectYear"
          >
            <option v-for="year in schoolYears" :key="year.id" :value="year.id">{{ year.name }}</option>
          </AppSelect>
        </template>
      </AppPageHeader>

      <!-- Filters + legend -->
      <div data-help="alp-calendar-filters" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
          <div>
            <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Clubs</p>
            <div class="flex flex-wrap gap-1.5">
              <button v-if="!clubs.length" type="button" disabled class="text-xs text-slate-400">No clubs with activities yet.</button>
              <button
                v-for="club in clubs"
                :key="club.code"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition"
                :class="selectedClubs.includes(club.code)
                  ? 'border-slate-200 bg-white text-slate-700 shadow-sm'
                  : 'border-transparent bg-slate-50 text-slate-400 opacity-60'"
                @click="toggleClub(club.code)"
              >
                <span class="h-2 w-2 rounded-full" :style="clubDotStyle(club.code)" />
                {{ club.name }}
              </button>
            </div>
          </div>

          <div>
            <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Status</p>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="status in STATUSES"
                :key="status.value"
                type="button"
                class="rounded-full border px-2.5 py-1 text-xs font-medium transition"
                :class="selectedStatuses.includes(status.value)
                  ? 'border-slate-200 bg-white text-slate-700 shadow-sm'
                  : 'border-transparent bg-slate-50 text-slate-400 opacity-60'"
                @click="toggleStatus(status.value)"
              >{{ status.label }}</button>
            </div>
          </div>
        </div>

        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-slate-100 pt-3 text-[11px] text-slate-400">
          <span class="font-semibold uppercase tracking-wide text-slate-400">Border key</span>
          <span class="flex items-center gap-1"><span class="h-2.5 w-4 rounded-sm border-2 border-solid border-slate-400" /> Approved / Completed</span>
          <span class="flex items-center gap-1"><span class="h-2.5 w-4 rounded-sm border-2 border-dashed border-slate-400" /> Draft / Submitted</span>
          <span class="flex items-center gap-1"><span class="h-2.5 w-4 rounded-sm border-2 border-dotted border-rose-400" /> Returned</span>
        </div>
      </div>

      <!-- Month grid (desktop / tablet) -->
      <div data-help="alp-calendar-grid" class="hidden overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70 sm:block">
        <div class="flex items-center justify-between gap-3 border-b border-slate-100 bg-gradient-to-r from-indigo-50 to-slate-50 px-4 py-3">
          <h2 class="font-heading text-sm font-semibold text-slate-800">{{ monthLabel }}</h2>
          <div class="flex items-center gap-1">
            <AppButton size="sm" variant="ghost" @click="goToday">Today</AppButton>
            <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-white" @click="shiftMonth(-1)"><ChevronLeftIcon class="h-4 w-4" /></button>
            <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-white" @click="shiftMonth(1)"><ChevronRightIcon class="h-4 w-4" /></button>
          </div>
        </div>

        <div class="grid grid-cols-7 border-b border-slate-100 bg-slate-50/60">
          <div v-for="d in ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']" :key="d"
            class="px-2 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ d }}</div>
        </div>

        <div class="grid grid-cols-7">
          <div
            v-for="day in gridDays"
            :key="day.key"
            class="min-h-[108px] border-b border-r border-slate-100 p-1.5 [&:nth-child(7n)]:border-r-0 transition-colors"
            :class="[
              day.inMonth ? 'bg-white' : 'bg-slate-50/40',
              activitiesOn(day.key).length ? 'cursor-pointer hover:bg-indigo-50/40' : '',
            ]"
            @click="openDay(day.key)"
          >
            <span
              class="inline-flex h-5 w-5 items-center justify-center rounded-full text-[11px] font-semibold"
              :class="[
                day.key === todayKey ? 'bg-indigo-600 text-white' : day.inMonth ? 'text-slate-600' : 'text-slate-300',
              ]"
            >{{ day.date.getDate() }}</span>

            <div class="mt-1 space-y-1">
              <div
                v-for="activity in activitiesOn(day.key).slice(0, MAX_CHIPS)"
                :key="activity.id + '-' + day.key"
                class="truncate rounded border px-1.5 py-0.5 text-[11px] font-medium leading-tight"
                :style="chipStyle(activity)"
                :title="`${activity.title} — ${activity.program_name}`"
              >{{ activity.title }}</div>
              <div v-if="activitiesOn(day.key).length > MAX_CHIPS" class="px-1.5 text-[10px] font-semibold text-indigo-600">
                +{{ activitiesOn(day.key).length - MAX_CHIPS }} more
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Agenda list (mobile) -->
      <div class="space-y-3 sm:hidden">
        <div class="flex items-center justify-between gap-3 rounded-xl bg-white px-4 py-3 shadow-sm ring-1 ring-slate-200/70">
          <h2 class="font-heading text-sm font-semibold text-slate-800">{{ monthLabel }}</h2>
          <div class="flex items-center gap-1">
            <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-50" @click="shiftMonth(-1)"><ChevronLeftIcon class="h-4 w-4" /></button>
            <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-50" @click="shiftMonth(1)"><ChevronRightIcon class="h-4 w-4" /></button>
          </div>
        </div>

        <template v-for="day in gridDays.filter(d => d.inMonth && activitiesOn(d.key).length)" :key="day.key">
          <div class="rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200/70" @click="openDay(day.key)">
            <p class="mb-2 text-xs font-semibold text-slate-500">
              {{ day.date.toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' }) }}
              <span v-if="day.key === todayKey" class="ml-1 text-indigo-600">· Today</span>
            </p>
            <div class="space-y-1">
              <div v-for="activity in activitiesOn(day.key)" :key="activity.id" class="truncate rounded border px-2 py-1 text-xs font-medium" :style="chipStyle(activity)">
                {{ activity.title }} <span class="opacity-70">· {{ activity.program_name }}</span>
              </div>
            </div>
          </div>
        </template>

        <div v-if="!gridDays.some(d => d.inMonth && activitiesOn(d.key).length)" class="rounded-xl bg-white p-6 text-center text-sm text-slate-400 shadow-sm ring-1 ring-slate-200/70">
          No activities scheduled this month.
        </div>
      </div>
    </div>

    <!-- Day agenda modal -->
    <AppModal :show="showDayModal" :title="activeDayLabel" size="lg" @close="showDayModal = false">
      <div class="space-y-3">
        <div v-for="activity in activeDayActivities" :key="activity.id" class="rounded-xl border border-slate-100 p-3">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="flex items-center gap-2">
                <span class="h-2 w-2 shrink-0 rounded-full" :style="clubDotStyle(activity.program_code)" />
                <p class="truncate text-sm font-semibold text-slate-800">{{ activity.title }}</p>
              </div>
              <p class="mt-0.5 text-xs text-slate-500">{{ activity.program_name }} · {{ label(activity.activity_type) }}</p>
            </div>
            <AppBadge :color="statusColor(activity.status)">{{ label(activity.status) }}</AppBadge>
          </div>

          <div class="mt-2.5 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
            <span class="flex items-center gap-1"><ClockIcon class="h-3.5 w-3.5 text-slate-400" /> {{ timeRange(activity) }}</span>
            <span class="flex items-center gap-1"><MapPinIcon class="h-3.5 w-3.5 text-slate-400" /> {{ activity.venue }}<template v-if="activity.is_off_campus"> (off-campus)</template></span>
          </div>
          <p v-if="activity.start_date !== activity.end_date" class="mt-1 text-[11px] text-slate-400">Runs {{ dateRange(activity) }}</p>

          <div class="mt-3">
            <AppButton as="link" size="sm" variant="secondary" :href="route('alp.cycles.show', activity.cycle_id)">
              <ArrowTopRightOnSquareIcon class="h-3.5 w-3.5" /> Open {{ activity.program_name }}
            </AppButton>
          </div>
        </div>
      </div>
    </AppModal>
  </AdminLayout>
</template>
