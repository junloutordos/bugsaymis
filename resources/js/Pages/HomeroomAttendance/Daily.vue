<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AttendanceQuarterGrid from './components/AttendanceQuarterGrid.vue'

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String], required: true },
  schoolYear: { type: Object, required: true },
})

const sectionModel = ref(String(props.sectionId))

function goto() {
  router.get(route('homeroom-attendance.index'), { section: sectionModel.value }, { preserveState: false })
}
</script>

<template>
  <Head title="Homeroom Attendance" />
  <AdminLayout title="Homeroom Attendance">
    <AppPageHeader
      title="Homeroom Attendance"
      :subtitle="`School Year ${schoolYear.name} — whole-day attendance for your advisory, by quarter`"
    />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <div class="max-w-sm">
        <AppSelect v-model="sectionModel" label="Section" :show-blank="false" @update:modelValue="goto">
          <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
        </AppSelect>
      </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4">
      <AttendanceQuarterGrid mode="daily" :section-id="sectionId" />
    </div>
  </AdminLayout>
</template>
