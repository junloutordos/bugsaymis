<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTabs from '@/Components/AppTabs.vue'
import SubjectComplianceMatrix from '../components/SubjectComplianceMatrix.vue'
import { BellAlertIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

defineProps({
  schoolYear: { type: Object, required: true },
})

const loading = ref(true)
const data = ref(null)
const quarter = ref(null)
const openSection = ref(null)
const reminding = ref(null)

const tabs = computed(() => (data.value?.tabs ?? []).map(t => ({ key: String(t.quarter), label: t.label })))
const sections = computed(() => data.value?.sections ?? [])
const teachers = computed(() => data.value?.teachers ?? [])

async function load(q = null) {
  loading.value = true
  try {
    const params = {}
    if (q !== null) params.quarter = q
    const { data: payload } = await axios.get(route('homeroom-attendance.compliance.overview'), { params })
    data.value = payload
    quarter.value = String(payload.quarter)
    openSection.value = null
  } catch (err) {
    showError(err, { fallback: 'Failed to load subject attendance.' })
  } finally {
    loading.value = false
  }
}
onMounted(() => load())

const rateTone = r => (r === null ? 'text-slate-300' : r >= 90 ? 'text-emerald-600' : r >= 70 ? 'text-amber-600' : 'text-red-600')
const barTone = r => (r >= 90 ? 'bg-emerald-500' : r >= 70 ? 'bg-amber-500' : 'bg-red-500')

const remindedToday = t => t.last_reminded && new Date(t.last_reminded).toDateString() === new Date().toDateString()
const remindedText = t => {
  if (!t.last_reminded) return null
  const w = new Date(t.last_reminded)
  return remindedToday(t)
    ? `Reminded ${w.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })}`
    : `Last reminded ${w.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })}`
}

async function remind(t) {
  reminding.value = t.teacher_id
  try {
    const { data: res } = await axios.post(route('homeroom-attendance.compliance.remind'), {
      teacher_id: t.teacher_id, quarter: Number(quarter.value),
    })
    await load(quarter.value)
    await Swal.fire({
      icon: 'success', title: 'Reminder sent',
      text: `${t.teacher_name} was notified for ${res.sent_sections} section${res.sent_sections === 1 ? '' : 's'}.`,
      timer: 1800, showConfirmButton: false,
    })
  } catch (err) {
    showError(err, { fallback: 'Failed to send the reminder.' })
  } finally {
    reminding.value = null
  }
}
</script>

<template>
  <Head title="Subject Attendance Monitoring" />
  <AdminLayout title="Subject Attendance Monitoring">
    <AppPageHeader title="Subject Attendance Monitoring"
      :subtitle="`School Year ${schoolYear.name} — are subject teachers logging Class Record attendance on the days their classes meet?`" />

    <SkeletonRows v-if="loading && !data" :rows="5" />

    <template v-else-if="data">
      <div v-if="!data.hasCalendar" class="mb-4 rounded-xl bg-amber-50 ring-1 ring-amber-200 px-4 py-3 text-sm text-amber-800">
        No Quarter Calendar is set for this school year, so only dates teachers actually logged can be checked.
      </div>

      <AppTabs :tabs="tabs" :model-value="quarter" @update:model-value="load" />

      <!-- Sections -->
      <div class="mt-1 bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100">
          <h3 class="font-heading text-sm font-semibold text-slate-900">Sections</h3>
          <p class="text-xs text-slate-500">Share of class meetings so far that the subject teacher logged. Open a section for the day-by-day matrix.</p>
        </div>
        <div v-if="!sections.length" class="py-10 text-center text-sm text-slate-400">No sections in your scope.</div>
        <div v-for="s in sections" :key="s.section_id" class="border-b border-slate-100 last:border-0">
          <button type="button" class="flex w-full items-center gap-4 px-4 py-3 text-left hover:bg-slate-50"
            @click="openSection = openSection === s.section_id ? null : s.section_id">
            <div class="min-w-0 flex-1">
              <div class="text-sm font-medium text-slate-800">Grade {{ s.level }} - {{ s.name }}</div>
              <div class="mt-1 h-1.5 w-full max-w-xs rounded-full bg-slate-100">
                <div v-if="s.rate !== null" class="h-1.5 rounded-full" :class="barTone(s.rate)" :style="{ width: s.rate + '%' }"></div>
              </div>
            </div>
            <span class="w-14 text-right text-sm font-semibold" :class="rateTone(s.rate)">{{ s.rate !== null ? s.rate + '%' : '—' }}</span>
            <span class="w-24 text-right text-xs" :class="s.missing ? 'text-red-600 font-semibold' : 'text-slate-400'">{{ s.missing }} not logged</span>
            <span class="w-32 text-right text-xs" :class="s.none_logged_days ? 'text-red-600' : 'text-slate-300'">
              {{ s.none_logged_days ? `${s.none_logged_days} day${s.none_logged_days === 1 ? '' : 's'} nobody logged` : '—' }}
            </span>
            <ChevronDownIcon class="h-4 w-4 text-slate-400 transition-transform" :class="openSection === s.section_id ? 'rotate-180' : ''" />
          </button>
          <div v-if="openSection === s.section_id" class="border-t border-slate-100 bg-white p-4">
            <SubjectComplianceMatrix :section-id="s.section_id" :quarter="quarter" />
          </div>
        </div>
      </div>

      <!-- Teachers -->
      <div class="mt-4 bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-100">
          <h3 class="font-heading text-sm font-semibold text-slate-900">Teachers with missing attendance</h3>
          <p class="text-xs text-slate-500">Across the sections you can see, most missing class meetings first. “Remind” sends one notification per teacher listing what is missing.</p>
        </div>
        <div v-if="!teachers.length" class="py-10 text-center text-sm text-slate-400">No missing class attendance in this period.</div>
        <div v-else class="max-sm:overflow-x-auto"><table v-stack-table class="min-w-full text-sm">
          <thead class="bg-slate-50/80">
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Teacher</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Where it's missing</th>
              <th class="px-4 py-2.5 text-center text-xs font-semibold text-slate-500 uppercase tracking-wide w-24">Not logged</th>
              <th class="px-4 py-2.5 text-center text-xs font-semibold text-slate-500 uppercase tracking-wide w-20">Rate</th>
              <th class="px-4 py-2.5 w-44"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="t in teachers" :key="t.teacher_id">
              <td class="px-4 py-3 font-medium text-slate-700">{{ t.teacher_name }}</td>
              <td class="px-4 py-3 text-xs text-slate-500">
                <div v-for="(c, i) in t.classes" :key="i">{{ c.subject }} · {{ c.section }} <span class="text-red-600 font-semibold">({{ c.missing }})</span></div>
              </td>
              <td class="px-4 py-3 text-center font-mono font-semibold text-red-600">{{ t.missing }}</td>
              <td class="px-4 py-3 text-center font-mono font-semibold" :class="rateTone(t.rate)">{{ t.rate !== null ? t.rate + '%' : '—' }}</td>
              <td class="px-4 py-3 text-right">
                <AppButton size="sm" variant="secondary" :disabled="reminding === t.teacher_id || remindedToday(t)" @click="remind(t)">
                  <BellAlertIcon class="h-3.5 w-3.5" /> Remind
                </AppButton>
                <div v-if="remindedText(t)" class="mt-0.5 text-[11px] text-slate-400">{{ remindedText(t) }}</div>
              </td>
            </tr>
          </tbody>
        </table></div>
      </div>
    </template>
  </AdminLayout>
</template>
