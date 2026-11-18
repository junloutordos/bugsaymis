<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { ChevronLeftIcon, ChevronRightIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'

const props = defineProps({
  boards: { type: Array, required: true },
  date: { type: String, required: true },
  schoolYear: { type: Object, required: true },
})

const activeSectionId = ref(String(props.boards[0]?.section.id ?? ''))
const board = computed(() => props.boards.find((b) => String(b.section.id) === activeSectionId.value) ?? props.boards[0])
const students = computed(() => board.value?.students ?? [])
const open = ref({})
const toggle = (id) => { open.value[id] = !open.value[id] }

const today = new Date().toLocaleDateString('en-CA')
const isToday = computed(() => props.date === today)

function go(date) {
  router.get(route('homeroom-attendance.my-advisory.whereabouts'), { date }, { preserveScroll: true, preserveState: true })
}
function shift(days) {
  const d = new Date(`${props.date}T00:00:00`)
  d.setDate(d.getDate() + days)
  const next = d.toLocaleDateString('en-CA')
  if (next <= today) go(next)
}
const dateLabel = computed(() => new Date(`${props.date}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' }))

const tone = {
  present: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  tardy: 'bg-amber-50 text-amber-700 ring-amber-200',
  absent: 'bg-red-50 text-red-700 ring-red-200',
  cut_class: 'bg-red-50 text-red-700 ring-red-200',
}
const chip = (status) => tone[status] ?? 'bg-slate-50 text-slate-600 ring-slate-200'
const label = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1).replace('_', ' ') : '—')
const span = (p) => (p.start ? `${p.start}–${p.end}` : '')

const counts = computed(() => {
  const list = students.value
  return {
    total: list.length,
    onCampus: list.filter((s) => s.gate.in && !s.gate.out).length,
    noScan: list.filter((s) => !s.gate.in).length,
    alerts: list.filter((s) => s.alerts.length).length,
  }
})
</script>

<template>
  <Head title="Student Whereabouts" />
  <AdminLayout title="Student Whereabouts">
    <AppPageHeader
      title="Student Whereabouts"
      :subtitle="`School Year ${schoolYear.name} — gate, homeroom, each subject period, clinic and guidance for your advisory (read-only)`"
    />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4 flex flex-wrap items-end gap-4">
      <AppSelect v-if="boards.length > 1" v-model="activeSectionId" label="Section" :show-blank="false">
        <option v-for="b in boards" :key="b.section.id" :value="String(b.section.id)">Grade {{ b.section.level }} - {{ b.section.name }}</option>
      </AppSelect>
      <div class="flex items-center gap-2">
        <button class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50" aria-label="Previous day" @click="shift(-1)"><ChevronLeftIcon class="h-4 w-4" /></button>
        <input type="date" :value="date" :max="today" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" @change="go($event.target.value)" />
        <button class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 hover:bg-slate-50 disabled:opacity-40" :disabled="isToday" aria-label="Next day" @click="shift(1)"><ChevronRightIcon class="h-4 w-4" /></button>
        <button v-if="!isToday" class="text-sm text-indigo-600 hover:underline" @click="go(today)">Today</button>
      </div>
      <p class="text-sm text-slate-500 sm:ml-auto">{{ dateLabel }}</p>
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 mb-4">
      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 p-3"><p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Students</p><p class="text-xl font-semibold text-slate-800">{{ counts.total }}</p></div>
      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 p-3"><p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Inside campus</p><p class="text-xl font-semibold text-slate-800">{{ counts.onCampus }}</p></div>
      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 p-3"><p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">No gate scan</p><p class="text-xl font-semibold text-slate-800">{{ counts.noScan }}</p></div>
      <div class="bg-white rounded-xl ring-1 ring-slate-200/70 p-3"><p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Need attention</p><p class="text-xl font-semibold" :class="counts.alerts ? 'text-red-600' : 'text-slate-800'">{{ counts.alerts }}</p></div>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-x-auto">
      <table v-stack-table class="min-w-full text-sm">
        <thead>
          <tr class="text-left text-xs font-semibold text-slate-500 uppercase tracking-wide border-b border-slate-200">
            <th class="px-4 py-3">Student</th>
            <th class="px-4 py-3">Arrived / Left</th>
            <th class="px-4 py-3">Homeroom</th>
            <th class="px-4 py-3">Subject periods</th>
            <th class="px-4 py-3">Elsewhere</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="s in students" :key="s.student_id">
            <tr class="border-b border-slate-100 align-top cursor-pointer hover:bg-slate-50" @click="toggle(s.student_id)">
              <td class="px-4 py-3">
                <p class="font-medium text-slate-800">{{ s.name }}</p>
                <p v-if="s.alerts.length" class="mt-1 flex items-start gap-1 text-xs text-red-600"><ExclamationTriangleIcon class="h-4 w-4 shrink-0" />{{ s.alerts[0] }}<span v-if="s.alerts.length > 1"> (+{{ s.alerts.length - 1 }})</span></p>
              </td>
              <td class="px-4 py-3 whitespace-nowrap text-slate-700">
                <template v-if="s.gate.in || s.gate.out">
                  <span>{{ s.gate.in ?? '—' }}</span> <span class="text-slate-400">→</span> <span>{{ s.gate.out ?? 'still inside' }}</span>
                </template>
                <span v-else class="text-slate-400">No scan</span>
              </td>
              <td class="px-4 py-3">
                <span v-if="s.homeroom" class="inline-flex rounded-full px-2 py-0.5 text-xs ring-1" :class="chip(s.homeroom.status)">{{ label(s.homeroom.status) }}</span>
                <span v-else class="text-slate-400">Not logged</span>
                <div v-if="s.events?.length" class="mt-1 flex flex-wrap gap-1">
                  <span v-for="(e, i) in s.events" :key="i" class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] ring-1" :class="chip(e.status)">
                    {{ e.label }} · {{ label(e.status) }}<span v-if="e.detail" class="opacity-70">&nbsp;({{ e.detail }})</span>
                  </span>
                </div>
              </td>
              <td class="px-4 py-3">
                <div class="flex flex-wrap gap-1.5">
                  <span v-for="(p, i) in s.periods" :key="i" class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs ring-1" :class="chip(p.status)">
                    {{ p.subject }}<span v-if="span(p)" class="opacity-70">· {{ span(p) }}</span> · {{ p.status_label }}<span v-if="p.excused === 'excused'"> (excused)</span>
                  </span>
                  <span v-if="!s.periods.length" class="text-slate-400">No subject attendance yet</span>
                </div>
              </td>
              <td class="px-4 py-3 text-xs text-slate-600 space-y-1">
                <p v-for="(c, i) in s.clinic" :key="`c${i}`">Clinic {{ c.time ?? '' }}</p>
                <p v-for="(g, i) in s.guidance" :key="`g${i}`">Guidance {{ g.time ?? '' }}</p>
                <p v-for="(sl, i) in s.slips" :key="`s${i}`">Slip: {{ label(sl.type) }}</p>
                <span v-if="!s.clinic.length && !s.guidance.length && !s.slips.length" class="text-slate-400">—</span>
              </td>
            </tr>
            <tr v-if="open[s.student_id]" class="border-b border-slate-100 bg-slate-50/60">
              <td colspan="5" class="px-4 py-3 text-sm text-slate-700 space-y-3">
                <div v-if="s.gate.scans.length">
                  <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Gate scans</p>
                  <p>{{ s.gate.scans.map((x) => `${x.type === 'in' ? 'In' : 'Out'} ${x.time}${x.gate ? ' (' + x.gate + ')' : ''}`).join(' · ') }}</p>
                </div>
                <div v-for="(p, i) in s.periods" :key="`p${i}`">
                  <p><span class="font-medium">{{ p.subject }}</span> <span v-if="span(p)">{{ span(p) }}</span> — {{ p.status_label }}<span v-if="p.teacher"> · recorded under {{ p.teacher }}</span><span v-if="p.via_clinic"> · cleared by a clinic visit</span><span v-if="p.via_slip"> · covered by an admission slip</span><span v-if="p.remarks"> · {{ p.remarks }}</span></p>
                </div>
                <div v-for="(c, i) in s.clinic" :key="`cd${i}`">
                  <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Clinic visit {{ c.time }}</p>
                  <p>{{ [c.reason && `Reason: ${c.reason}`, c.disposition && `Disposition: ${c.disposition}`, c.action_taken && `Action: ${c.action_taken}`, c.medicine_given && `Medicine: ${c.medicine_given}`, c.notes && `Notes: ${c.notes}`].filter(Boolean).join(' · ') || 'No details recorded' }}</p>
                  <p v-if="Object.keys(c.vitals).length" class="text-slate-500">{{ Object.entries(c.vitals).map(([k, v]) => `${k} ${v}`).join(' · ') }}<span v-if="c.nurse"> · {{ c.nurse }}</span></p>
                </div>
                <div v-for="(g, i) in s.guidance" :key="`gd${i}`">
                  <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Guidance {{ g.time }} · {{ label(g.status) }}</p>
                  <p>{{ [g.concern, g.referral_category && `Category: ${g.referral_category}`, g.behavior_spotted && `Behavior: ${g.behavior_spotted}`, g.brief_description, g.intervention && `Intervention: ${g.intervention}`].filter(Boolean).join(' · ') }}</p>
                </div>
                <p v-if="!s.gate.scans.length && !s.periods.length && !s.clinic.length && !s.guidance.length" class="text-slate-400">Nothing recorded for this day.</p>
              </td>
            </tr>
          </template>
          <tr v-if="!students.length"><td colspan="5" class="px-4 py-6 text-center text-slate-400">No students enrolled in this section yet.</td></tr>
        </tbody>
      </table>
    </div>

    <p class="mt-3 text-xs text-slate-400">Read-only. Click a row for gate scans and clinic / guidance details. Excused or unexcused is still decided by the Registrar's Class Admission Slip.</p>
  </AdminLayout>
</template>
