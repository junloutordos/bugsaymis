<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppButton from '@/Components/AppButton.vue'
import SubjectComplianceMatrix from '../components/SubjectComplianceMatrix.vue'
import HeatStrip from './HeatStrip.vue'
import TeacherCard from './TeacherCard.vue'
import TeacherDrawer from './TeacherDrawer.vue'
import ReportModal from './ReportModal.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import {
  BellAlertIcon, DocumentChartBarIcon, ChevronDownIcon, ExclamationTriangleIcon, CheckBadgeIcon,
} from '@heroicons/vue/24/outline'

const { showError } = useErrorHandler()

const props = defineProps({
  schoolYear: Object,
  sections: Array,
  tabs: Array,
  defaultQuarter: Number,
  canOverview: Boolean,
  reminderSettings: Object,
  initialSection: { type: Number, default: null },
  initialQuarter: { type: Number, default: null },
  initialTeacher: { type: Number, default: null },
})

const sectionId = ref(String(props.initialSection ?? props.sections[0]?.id ?? ''))   // section id, or 'all'
const quarter = ref(String(props.initialQuarter ?? props.defaultQuarter))
const loading = ref(true)
const data = ref(null)          // single-section payload
const overview = ref(null)      // all-sections payload
const reminding = ref(null)
const remindingAll = ref(false)
const drawerTeacher = ref(null)
const showReport = ref(false)
const showMatrix = ref(false)
const matrixKey = ref(0)

const isAll = computed(() => sectionId.value === 'all')
const quarterTabs = computed(() => props.tabs.map(t => ({ key: String(t.quarter), label: t.label })))
const quarterLabel = computed(() => (props.tabs.find(t => String(t.quarter) === quarter.value)?.label === 'Unassigned' ? 'Unassigned dates' : `Quarter ${quarter.value}`))
const sectionName = computed(() => { const s = props.sections.find(x => String(x.id) === sectionId.value); return s ? `Grade ${s.level} - ${s.name}` : '' })

let pendingTeacher = props.initialTeacher   // deep-link from the Daily page, opened once after first load

async function load() {
  loading.value = true
  try {
    if (isAll.value) {
      const { data: d } = await axios.get(route('homeroom-attendance.compliance.overview'), { params: { quarter: quarter.value } })
      overview.value = d
      data.value = null
    } else {
      const { data: d } = await axios.get(route('homeroom-attendance.monitor.data'), { params: { section: sectionId.value, quarter: quarter.value } })
      data.value = d
      overview.value = null
    }
    matrixKey.value++
    if (pendingTeacher !== null && data.value) {
      drawerTeacher.value = teachers.value.find(t => t.teacher_id === pendingTeacher) ?? null
      pendingTeacher = null
    }
  } catch (err) {
    showError(err, { fallback: 'Failed to load subject attendance.' })
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch([sectionId, quarter], load)

const matrix = computed(() => data.value?.matrix ?? null)
const summary = computed(() => matrix.value?.summary ?? null)
const teachers = computed(() => data.value?.teachers ?? [])
const owing = computed(() => teachers.value.filter(t => t.missing > 0))
const upToDate = computed(() => teachers.value.filter(t => t.missing === 0))

const rate = computed(() => summary.value?.rate ?? null)
const ringTone = computed(() => rate.value === null ? '#cbd5e1' : rate.value >= 90 ? '#10b981' : rate.value >= 70 ? '#f59e0b' : '#ef4444')
const CIRC = 2 * Math.PI * 42
const ringOffset = computed(() => CIRC * (1 - (rate.value ?? 0) / 100))

const fmtDay = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
const fmtWhen = at => new Date(at).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })

const remindedToday = t => t.last_reminded && new Date(t.last_reminded).toDateString() === new Date().toDateString()

async function remind(t) {
  reminding.value = t.teacher_id
  try {
    await axios.post(route('homeroom-attendance.compliance.remind'), {
      teacher_id: t.teacher_id, section_id: isAll.value ? null : Number(sectionId.value), quarter: Number(quarter.value),
    })
    await load()
    await Swal.fire({ icon: 'success', title: 'Reminder sent', text: `${t.name ?? t.teacher_name} was notified by app, push and email.`, timer: 1600, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Failed to send the reminder.' })
  } finally {
    reminding.value = null
  }
}

async function remindAll() {
  const targets = owing.value.filter(t => !remindedToday(t))
  if (!targets.length) return
  const { isConfirmed } = await Swal.fire({
    icon: 'question', title: `Remind ${targets.length} teacher${targets.length === 1 ? '' : 's'}?`,
    text: 'Each gets one reminder listing their unlogged class meetings.', showCancelButton: true, confirmButtonText: 'Send reminders',
  })
  if (!isConfirmed) return
  remindingAll.value = true
  let sent = 0
  try {
    for (const t of targets) {
      await axios.post(route('homeroom-attendance.compliance.remind'), { teacher_id: t.teacher_id, section_id: Number(sectionId.value), quarter: Number(quarter.value) })
      sent++
    }
  } catch (err) {
    showError(err, { fallback: `Sent ${sent} of ${targets.length} reminders.` })
  } finally {
    remindingAll.value = false
    await load()
  }
}

async function onWaiverChanged() {
  const id = drawerTeacher.value?.teacher_id
  await load()
  drawerTeacher.value = id ? teachers.value.find(t => t.teacher_id === id) ?? null : null
}

const sourceLabel = s => ({ auto: 'Daily 5 PM', escalation: 'Escalation', manual: 'Manual' }[s] ?? s)
const rateTone = r => (r === null ? 'text-slate-300' : r >= 90 ? 'text-emerald-600' : r >= 70 ? 'text-amber-600' : 'text-red-600')
const barTone = r => (r >= 90 ? 'bg-emerald-500' : r >= 70 ? 'bg-amber-500' : 'bg-red-500')
</script>

<template>
  <Head title="Subject Attendance Monitor" />
  <AdminLayout title="Subject Attendance Monitor">
    <AppPageHeader hero title="Subject Attendance Monitor"
      :subtitle="`School Year ${schoolYear.name} — which subject teachers have not logged Class Record attendance for your homeroom`">
      <template #actions>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="!isAll" variant="secondary" :loading="remindingAll" :disabled="!owing.some(t => !remindedToday(t))" @click="remindAll">
            <BellAlertIcon class="h-4 w-4" /> Remind all
          </AppButton>
          <AppButton @click="showReport = true"><DocumentChartBarIcon class="h-4 w-4" /> Generate report</AppButton>
        </div>
      </template>
    </AppPageHeader>

    <!-- Controls -->
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
      <div class="flex items-center gap-2">
        <label class="text-xs font-medium text-slate-500">Section</label>
        <select v-model="sectionId" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option v-if="canOverview" value="all">All sections</option>
          <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
        </select>
      </div>
      <div class="min-w-0 flex-1 sm:max-w-sm"><AppTabs :tabs="quarterTabs" v-model="quarter" /></div>
    </div>

    <p class="mb-4 text-xs text-slate-500" v-if="reminderSettings?.enabled">
      <BellAlertIcon class="mr-1 inline h-3.5 w-3.5 text-slate-400" />
      Teachers with unlogged meetings are reminded automatically every school day at 5:00 PM (app, push and email). Today is never counted against anyone.
    </p>

    <div v-if="loading && !data && !overview" class="space-y-4">
      <div class="h-40 animate-pulse rounded-xl bg-slate-100"></div>
      <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><div v-for="n in 3" :key="n" class="h-32 animate-pulse rounded-xl bg-slate-100"></div></div>
    </div>

    <!-- ── All sections (coordinator / admin) ─────────────────────────────── -->
    <template v-else-if="isAll && overview">
      <div class="grid gap-4 xl:grid-cols-5">
        <section class="xl:col-span-3 overflow-hidden rounded-xl bg-white ring-1 ring-slate-200/70 shadow-sm">
          <header class="border-b border-slate-100 px-5 py-3.5"><h3 class="font-heading text-sm font-semibold text-slate-900">Sections</h3><p class="text-xs text-slate-500">Worst first. Open a section to see who owes attendance.</p></header>
          <button v-for="s in overview.sections" :key="s.section_id" type="button"
            class="flex w-full items-center gap-4 border-b border-slate-100 px-5 py-3 text-left last:border-0 hover:bg-slate-50" @click="sectionId = String(s.section_id)">
            <div class="min-w-0 flex-1">
              <div class="text-sm font-medium text-slate-800">Grade {{ s.level }} - {{ s.name }}</div>
              <div class="mt-1.5 h-1.5 w-full max-w-xs rounded-full bg-slate-100"><div v-if="s.rate !== null" class="h-1.5 rounded-full" :class="barTone(s.rate)" :style="{ width: s.rate + '%' }"></div></div>
            </div>
            <span class="w-12 text-right text-sm font-semibold tabular-nums" :class="rateTone(s.rate)">{{ s.rate !== null ? s.rate + '%' : '—' }}</span>
            <span class="w-24 text-right text-xs" :class="s.missing ? 'font-semibold text-red-600' : 'text-slate-400'">{{ s.missing }} not logged</span>
          </button>
          <p v-if="!overview.sections.length" class="py-10 text-center text-sm text-slate-400">No sections in your scope.</p>
        </section>
        <section class="xl:col-span-2 overflow-hidden rounded-xl bg-white ring-1 ring-slate-200/70 shadow-sm">
          <header class="border-b border-slate-100 px-5 py-3.5"><h3 class="font-heading text-sm font-semibold text-slate-900">Teachers with missing attendance</h3><p class="text-xs text-slate-500">Across every section in your scope.</p></header>
          <p v-if="!overview.teachers.length" class="py-10 text-center text-sm text-slate-400">No missing class attendance in this period.</p>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="t in overview.teachers" :key="t.teacher_id" class="flex items-center justify-between gap-3 px-5 py-3">
              <div class="min-w-0"><div class="truncate text-sm font-medium text-slate-800">{{ t.teacher_name }}</div>
                <div class="text-xs text-slate-500"><span class="font-semibold text-red-600">{{ t.missing }}</span> not logged · {{ t.rate !== null ? t.rate + '%' : '—' }}</div></div>
              <AppButton size="sm" variant="secondary" :disabled="reminding === t.teacher_id || remindedToday(t)" @click="remind(t)"><BellAlertIcon class="h-3.5 w-3.5" /> Remind</AppButton>
            </li>
          </ul>
        </section>
      </div>
    </template>

    <!-- ── One section ────────────────────────────────────────────────────── -->
    <template v-else-if="data && summary">
      <!-- Hero -->
      <section class="rounded-xl bg-white p-5 ring-1 ring-slate-200/70 shadow-sm">
        <div class="flex flex-wrap items-center gap-x-8 gap-y-5">
          <div class="relative h-28 w-28 shrink-0">
            <svg viewBox="0 0 100 100" class="h-28 w-28 -rotate-90">
              <circle cx="50" cy="50" r="42" fill="none" stroke="#eef1f6" stroke-width="9" />
              <circle cx="50" cy="50" r="42" fill="none" :stroke="ringTone" stroke-width="9" stroke-linecap="round" :stroke-dasharray="CIRC" :stroke-dashoffset="ringOffset" class="transition-all duration-700" />
            </svg>
            <div class="absolute inset-0 flex flex-col items-center justify-center">
              <span class="text-2xl font-semibold tabular-nums text-slate-800">{{ rate !== null ? rate + '%' : '—' }}</span>
              <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">logged</span>
            </div>
          </div>
          <div class="min-w-0 flex-1">
            <h2 class="font-heading text-lg font-semibold text-slate-900">{{ sectionName }}</h2>
            <p class="text-sm text-slate-500">{{ quarterLabel }} · {{ matrix.dates.length }} school day{{ matrix.dates.length === 1 ? '' : 's' }} checked</p>
            <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-5">
              <div><dt class="text-[11px] uppercase tracking-wide text-slate-400">Class meetings</dt><dd class="text-xl font-semibold tabular-nums text-slate-800">{{ summary.expected }}</dd></div>
              <div><dt class="text-[11px] uppercase tracking-wide text-slate-400">Logged</dt><dd class="text-xl font-semibold tabular-nums text-emerald-600">{{ summary.logged }}</dd></div>
              <div><dt class="text-[11px] uppercase tracking-wide text-slate-400">Not logged</dt><dd class="text-xl font-semibold tabular-nums" :class="summary.missing ? 'text-red-600' : 'text-slate-800'">{{ summary.missing }}</dd></div>
              <div><dt class="text-[11px] uppercase tracking-wide text-slate-400">Due today</dt><dd class="text-xl font-semibold tabular-nums text-slate-800">{{ summary.pending }}</dd></div>
              <div><dt class="text-[11px] uppercase tracking-wide text-slate-400">Excused</dt><dd class="text-xl font-semibold tabular-nums text-sky-600">{{ summary.waived || 0 }}</dd></div>
            </dl>
          </div>
        </div>
        <div v-if="matrix.noneLoggedDays.length" class="mt-4 flex items-start gap-2.5 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-100">
          <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
          <span><strong>{{ matrix.noneLoggedDays.length }} school day{{ matrix.noneLoggedDays.length === 1 ? '' : 's' }}</strong> had classes but no teacher logged attendance at all: {{ matrix.noneLoggedDays.slice(0, 8).map(fmtDay).join(', ') }}<template v-if="matrix.noneLoggedDays.length > 8"> and {{ matrix.noneLoggedDays.length - 8 }} more</template>.</span>
        </div>
      </section>

      <div class="mt-4 grid gap-4 xl:grid-cols-3">
        <!-- Who owes attendance -->
        <section class="xl:col-span-2">
          <div class="mb-2 flex items-center justify-between">
            <h3 class="font-heading text-sm font-semibold text-slate-900">Who owes attendance <span class="ml-1 rounded-full bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-600">{{ owing.length }}</span></h3>
          </div>
          <div v-if="!teachers.length" class="rounded-xl border border-dashed border-slate-200 py-12 text-center text-sm text-slate-400">No active class schedule found for this section, so there is nothing to check yet.</div>
          <div v-else-if="!owing.length" class="flex flex-col items-center gap-2 rounded-xl bg-emerald-50/60 py-12 text-center ring-1 ring-emerald-100">
            <CheckBadgeIcon class="h-9 w-9 text-emerald-500" />
            <p class="text-sm font-medium text-emerald-800">Every subject teacher is up to date.</p>
          </div>
          <div v-else class="grid gap-3 md:grid-cols-2">
            <TeacherCard v-for="t in owing" :key="t.teacher_id" :teacher="t" :reminding="reminding === t.teacher_id" @remind="remind" @open="drawerTeacher = $event" />
          </div>

          <template v-if="upToDate.length">
            <h3 class="font-heading mb-2 mt-6 text-sm font-semibold text-slate-900">Up to date <span class="ml-1 text-xs font-normal text-slate-400">{{ upToDate.length }}</span></h3>
            <div class="grid gap-3 md:grid-cols-2">
              <TeacherCard v-for="t in upToDate" :key="t.teacher_id" :teacher="t" @open="drawerTeacher = $event" />
            </div>
          </template>
        </section>

        <!-- Right rail -->
        <aside class="space-y-4">
          <section class="rounded-xl bg-white p-5 ring-1 ring-slate-200/70 shadow-sm">
            <h3 class="font-heading text-sm font-semibold text-slate-900">School days at a glance</h3>
            <p class="mb-3 text-xs text-slate-500">Hover a day to see how much was logged.</p>
            <HeatStrip :dates="matrix.dates" :by-date="matrix.byDate" :none-logged-days="matrix.noneLoggedDays" />
          </section>

          <section class="rounded-xl bg-white p-5 ring-1 ring-slate-200/70 shadow-sm">
            <h3 class="font-heading text-sm font-semibold text-slate-900">Reminders sent</h3>
            <p v-if="!data.reminders.length" class="mt-2 text-xs text-slate-400">None yet for this section.</p>
            <ol v-else class="relative mt-3 space-y-3 border-l border-slate-200 pl-4">
              <li v-for="r in data.reminders.slice(0, 8)" :key="r.id" class="relative text-xs">
                <span class="absolute -left-[21px] top-1 h-2.5 w-2.5 rounded-full ring-2 ring-white" :class="r.source === 'escalation' ? 'bg-red-400' : r.source === 'auto' ? 'bg-indigo-400' : 'bg-slate-400'"></span>
                <div class="font-medium text-slate-700">{{ r.teacher }}</div>
                <div class="text-slate-500">{{ sourceLabel(r.source) }}<template v-if="r.by"> · {{ r.by }}</template> · {{ fmtWhen(r.sent_at) }}</div>
              </li>
            </ol>
          </section>

          <section v-if="matrix.waivers?.length" class="rounded-xl bg-white p-5 ring-1 ring-slate-200/70 shadow-sm">
            <h3 class="font-heading text-sm font-semibold text-slate-900">Excused meetings</h3>
            <ul class="mt-2 space-y-2">
              <li v-for="w in matrix.waivers.slice(0, 6)" :key="w.id" class="text-xs"><span class="font-medium text-slate-700">{{ w.teacher }}</span> <span class="text-slate-400">· {{ fmtDay(w.date) }}</span><div class="text-slate-500">{{ w.reason }}</div></li>
            </ul>
          </section>
        </aside>
      </div>

      <!-- Day by day -->
      <section class="mt-4 overflow-hidden rounded-xl bg-white ring-1 ring-slate-200/70 shadow-sm">
        <button type="button" class="flex w-full items-center justify-between gap-3 px-5 py-3.5 text-left" @click="showMatrix = !showMatrix">
          <div><h3 class="font-heading text-sm font-semibold text-slate-900">Day-by-day matrix</h3><p class="text-xs text-slate-500">Every subject against every school day</p></div>
          <ChevronDownIcon class="h-4 w-4 text-slate-400 transition-transform" :class="showMatrix ? 'rotate-180' : ''" />
        </button>
        <div v-if="showMatrix" class="border-t border-slate-100 p-4">
          <SubjectComplianceMatrix :key="matrixKey" :section-id="sectionId" :quarter="quarter" />
        </div>
      </section>
    </template>

    <TeacherDrawer :teacher="drawerTeacher" :section-id="sectionId" :waivers="matrix?.waivers ?? []" @close="drawerTeacher = null" @changed="onWaiverChanged" />
    <ReportModal :show="showReport" :section-id="isAll ? (sections[0]?.id ?? '') : sectionId" :section-name="sectionName || 'This section'" :quarter="quarter" :quarter-label="quarterLabel"
      :can-see-all="sections.length > 1" @close="showReport = false" />
  </AdminLayout>
</template>
