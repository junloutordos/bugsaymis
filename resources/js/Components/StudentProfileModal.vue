<script setup>
import { computed } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import { UserCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show: { type: Boolean, default: false },
  student: { type: Object, default: null },
})
defineEmits(['close'])

const detailSections = computed(() => {
  const s = props.student
  if (!s) return []

  const raw = [
    {
      title: 'Personal Information',
      fields: [
        ['Nickname', s.nickname],
        ['Sex', s.sex],
        ['Birthday', s.birthday],
        ['Birthplace', s.birthplace],
        ['Blood Type', s.blood_type],
        ['Religion', s.religion],
        ['Ethnic Group', s.ethnic_group],
        ['Nationality', s.nationality],
        ['Citizenship', s.citizenship],
        ['Status', s.status],
        ['Batch', s.batch],
        ['PSHS System ID', s.pshs_system_id],
        ['Dormer', s.dormer],
        ["Parents' Status", s.parents_status],
      ],
    },
    {
      title: 'Contact & Address',
      fields: [
        ['Student Contact No.', s.contact?.student_contact_no],
        ['Student Email', s.contact?.student_email],
        ['Address', s.address],
        ['District', s.contact?.district],
        ['Region', s.contact?.region],
        ['Zip Code', s.contact?.zipcode],
        ['Home Address Type', s.contact?.home_address_type],
      ],
    },
    {
      title: "Mother's Information",
      fields: [
        ['Name', s.mother?.name],
        ['Birthday', s.mother?.birthday],
        ['Citizenship', s.mother?.citizenship],
        ['Education', s.mother?.education],
        ['School', s.mother?.school],
        ['Occupation', s.mother?.occupation],
        ['Company', s.mother?.company],
        ['Company Address', s.mother?.company_address],
        ['Company Tel No.', s.mother?.company_tel_no],
        ['Contact No.', s.mother?.contact_no],
        ['Email', s.mother?.email],
        ['Home Address', s.mother?.address],
      ],
    },
    {
      title: "Father's Information",
      fields: [
        ['Name', s.father?.name],
        ['Birthday', s.father?.birthday],
        ['Citizenship', s.father?.citizenship],
        ['Education', s.father?.education],
        ['School', s.father?.school],
        ['Occupation', s.father?.occupation],
        ['Company', s.father?.company],
        ['Company Address', s.father?.company_address],
        ['Company Tel No.', s.father?.company_tel_no],
        ['Contact No.', s.father?.contact_no],
        ['Email', s.father?.email],
        ['Home Address', s.father?.address],
      ],
    },
    {
      title: 'Guardian / Emergency Contact 1',
      fields: [
        ['Name', s.guardians?.[0]?.name],
        ['Relation', s.guardians?.[0]?.relation],
        ['Contact No.', s.guardians?.[0]?.contact_no],
        ['Address', s.guardians?.[0]?.address],
        ['Office Address', s.guardians?.[0]?.office_address],
        ['Office Tel No.', s.guardians?.[0]?.office_tel_no],
      ],
    },
    {
      title: 'Guardian / Emergency Contact 2',
      fields: [
        ['Name', s.guardians?.[1]?.name],
        ['Relation', s.guardians?.[1]?.relation],
        ['Contact No.', s.guardians?.[1]?.contact_no],
        ['Address', s.guardians?.[1]?.address],
        ['Office Address', s.guardians?.[1]?.office_address],
        ['Office Tel No.', s.guardians?.[1]?.office_tel_no],
      ],
    },
    {
      title: 'Academic Background',
      fields: [
        ['Elementary School', s.academic_background?.elementary_school],
        ['School Type', s.academic_background?.school_type],
        ['School Address', s.academic_background?.school_address],
        ['Entrance Exam — Math', s.academic_background?.entrance_exam?.math],
        ['Entrance Exam — Verbal', s.academic_background?.entrance_exam?.verbal],
        ['Entrance Exam — Science', s.academic_background?.entrance_exam?.science],
        ['Entrance Exam — Abstract', s.academic_background?.entrance_exam?.abstract],
        ['Date of Graduation', s.academic_background?.date_of_graduation],
        ['Average', s.academic_background?.average],
        ['Honors', s.academic_background?.honors],
      ],
    },
  ]

  return raw.map(section => ({
    title: section.title,
    fields: section.fields.map(([label, value]) => ({ label, value: value ?? '—' })),
  }))
})
</script>

<template>
  <AppModal :show="show" title="Student Information" size="3xl" @close="$emit('close')">
    <div v-if="student" class="space-y-6">
      <div class="flex items-center gap-3">
        <img v-if="student.photo_url" :src="student.photo_url" class="h-16 w-16 rounded-full object-cover ring-1 ring-slate-200" />
        <UserCircleIcon v-else class="h-16 w-16 text-slate-300" />
        <div>
          <p class="font-semibold text-slate-900">{{ student.name }}</p>
          <p class="text-xs text-slate-500">LRN: {{ student.lrn ?? '—' }}</p>
        </div>
      </div>

      <div v-for="section in detailSections" :key="section.title">
        <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2 pb-1 border-b border-slate-100">
          {{ section.title }}
        </h3>
        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-3 text-sm">
          <div v-for="field in section.fields" :key="field.label">
            <dt class="text-xs font-medium text-slate-500">{{ field.label }}</dt>
            <dd class="text-slate-700">{{ field.value }}</dd>
          </div>
        </dl>
      </div>

      <div v-if="student.remarks">
        <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2 pb-1 border-b border-slate-100">Remarks</h3>
        <p class="text-sm text-slate-700">{{ student.remarks }}</p>
      </div>
    </div>
  </AppModal>
</template>
