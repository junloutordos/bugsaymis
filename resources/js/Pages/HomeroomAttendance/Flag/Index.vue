<script setup>
import { ref } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AttendanceQuarterGrid from '../components/AttendanceQuarterGrid.vue'

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String], required: true },
  eventType: { type: String, required: true },
  schoolYear: { type: Object, required: true },
})

const EVENT_TYPES = [
  { value: 'flag_ceremony', label: 'Flag Ceremony' },
  { value: 'flag_retreat', label: 'Flag Retreat' },
]

const sectionModel = ref(String(props.sectionId))
const eventTypeModel = ref(props.eventType)

function goto() {
  router.get(route('homeroom-attendance.flag.index'), {
    section: sectionModel.value,
    event_type: eventTypeModel.value,
  }, { preserveState: false })
}
</script>

<template>
  <Head title="Flag Ceremony / Retreat Attendance" />
  <AdminLayout title="Flag Ceremony / Retreat Attendance">
    <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="sex" /></div>
    <AppPageHeader
      title="Flag Ceremony / Retreat Attendance"
      :subtitle="`School Year ${schoolYear.name} — add each ceremony date and record attendance, by quarter`"
    />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-2xl">
        <AppSelect v-model="sectionModel" label="Section" :show-blank="false" @update:modelValue="goto">
          <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
        </AppSelect>
        <AppSelect v-model="eventTypeModel" label="Event" :show-blank="false" @update:modelValue="goto">
          <option v-for="e in EVENT_TYPES" :key="e.value" :value="e.value">{{ e.label }}</option>
        </AppSelect>
      </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4">
      <AttendanceQuarterGrid mode="flag" :section-id="sectionId" :event-type="eventType" />
    </div>
  </AdminLayout>
</template>
