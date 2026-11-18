<script setup>
import { ref, watch, onMounted } from 'vue'
import axios from 'axios'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import ActivityForm from './components/ActivityForm.vue'

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String], required: true },
  students: { type: Array, required: true },
})

const form = useForm({
  section_id: props.sectionId,
  title: '',
  activity_date: new Date().toISOString().slice(0, 10),
  is_off_campus: false,
  session: 'whole',
  ams_activity_id: null,
  rows: props.students.map(s => ({
    student_id: s.student_id,
    am_status: 'present',
    pm_status: 'present',
    remarks: '',
  })),
})

// Start from an AMS activity (Special Order) or a published day adjustment instead of typing it twice.
const sources = ref({ ams: [], adjustments: [] })
const prefillNote = ref('')
const loadingSources = ref(false)

async function loadSources() {
  if (!form.activity_date) return
  loadingSources.value = true
  try {
    const { data } = await axios.get(route('homeroom-attendance.activities.sources'), {
      params: { section: form.section_id, date: form.activity_date },
    })
    sources.value = data
  } catch {
    sources.value = { ams: [], adjustments: [] }
  } finally {
    loadingSources.value = false
  }
}
onMounted(loadSources)
watch(() => form.activity_date, loadSources)

async function useAms(a) {
  try {
    const { data } = await axios.get(route('homeroom-attendance.activities.prefill'), {
      params: { section: form.section_id, date: form.activity_date, ams_activity_id: a.id },
    })
    const byId = new Map(data.rows.map(r => [r.student_id, r]))
    form.title = data.title
    form.ams_activity_id = a.id
    // A student not on the Special Order was in class: unticked, so no record (and no slip) is made for them.
    form.rows = props.students.map(s => {
      const r = byId.get(s.student_id)
      return { student_id: s.student_id, included: !!r, am_status: r?.am_status ?? 'present', pm_status: r?.pm_status ?? 'present', remarks: '' }
    })
    prefillNote.value = data.attendance_recorded
      ? `Filled from the AMS attendance sheet for "${a.title}". Check it before saving.`
      : `AMS attendance has not been taken for "${a.title}" yet, so everyone is shown Present. Mark who was absent.`
  } catch {
    prefillNote.value = 'Could not load that AMS activity.'
  }
}

function useAdjustment(a) {
  form.title = a.title
  form.ams_activity_id = null
  prefillNote.value = ''
}

function submit() {
  form.post(route('homeroom-attendance.activities.store'), { preserveScroll: true })
}
</script>

<template>
  <Head title="Log Activity Attendance" />
  <AdminLayout title="Log Activity Attendance">
    <AppPageHeader title="Log Activity Attendance" subtitle="Attendance During Activities Sheet" />
    <div v-if="sources.ams.length || sources.adjustments.length" class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Start from an existing activity</p>
      <ul class="divide-y divide-slate-100">
        <li v-for="a in sources.ams" :key="`ams${a.id}`" class="flex items-center justify-between gap-3 py-2">
          <div class="min-w-0">
            <p class="truncate text-sm font-medium text-slate-800">{{ a.title }}</p>
            <p class="text-xs text-slate-500">AMS activity<span v-if="a.venue"> · {{ a.venue }}</span></p>
          </div>
          <button v-if="!a.logged" type="button" class="shrink-0 rounded-lg px-3 py-1.5 text-sm font-medium text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50" @click="useAms(a)">Use</button>
          <span v-else class="shrink-0 text-xs text-slate-400">Already logged</span>
        </li>
        <li v-for="a in sources.adjustments" :key="`adj${a.id}`" class="flex items-center justify-between gap-3 py-2">
          <div class="min-w-0">
            <p class="truncate text-sm font-medium text-slate-800">{{ a.title }}</p>
            <p class="text-xs text-slate-500">Class schedule adjustment</p>
          </div>
          <button type="button" class="shrink-0 rounded-lg px-3 py-1.5 text-sm font-medium text-indigo-600 ring-1 ring-indigo-200 hover:bg-indigo-50" @click="useAdjustment(a)">Use title</button>
        </li>
      </ul>
      <p v-if="prefillNote" class="mt-2 text-xs text-amber-700">{{ prefillNote }}</p>
    </div>
    <ActivityForm :form="form" :students="students" @submit="submit" />
  </AdminLayout>
</template>
