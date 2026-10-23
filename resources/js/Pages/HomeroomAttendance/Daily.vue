<script setup>
import { ref } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AttendanceQuarterGrid from './components/AttendanceQuarterGrid.vue'
import SubjectComplianceMatrix from './components/SubjectComplianceMatrix.vue'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String], required: true },
  schoolYear: { type: Object, required: true },
})

const sectionModel = ref(String(props.sectionId))
const quarter = ref(null)
const showCompliance = ref(false)

function goto() {
  router.get(route('homeroom-attendance.index'), { section: sectionModel.value }, { preserveState: false })
}
</script>

<template>
  <Head title="Homeroom Attendance" />
  <AdminLayout title="Homeroom Attendance">
    <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="sex" /></div>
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
      <AttendanceQuarterGrid mode="daily" :section-id="sectionId" @loaded="quarter = $event.quarter" />
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 mt-4">
      <button type="button" class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left" @click="showCompliance = !showCompliance">
        <div>
          <h3 class="font-heading text-sm font-semibold text-slate-900">Subject Attendance</h3>
          <p class="text-xs text-slate-500">Which subject teachers logged their class attendance on each school day of this quarter.</p>
        </div>
        <ChevronDownIcon class="h-4 w-4 text-slate-400 transition-transform" :class="showCompliance ? 'rotate-180' : ''" />
      </button>
      <div class="border-t border-slate-100 px-4 py-2 text-right">
        <Link :href="route('homeroom-attendance.monitor', { section: sectionId, ...(quarter !== null ? { quarter } : {}) })" class="text-xs font-medium text-indigo-600 hover:underline">Open Subject Attendance Monitor →</Link>
      </div>
      <div v-if="showCompliance && quarter !== null" class="border-t border-slate-100 p-4">
        <SubjectComplianceMatrix :section-id="sectionId" :quarter="quarter" />
      </div>
    </div>
  </AdminLayout>
</template>
