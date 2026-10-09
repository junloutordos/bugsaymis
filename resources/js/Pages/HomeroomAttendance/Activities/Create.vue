<script setup>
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
  rows: props.students.map(s => ({
    student_id: s.student_id,
    am_status: 'present',
    pm_status: 'present',
    remarks: '',
  })),
})

function submit() {
  form.post(route('homeroom-attendance.activities.store'), { preserveScroll: true })
}
</script>

<template>
  <Head title="Log Activity Attendance" />
  <AdminLayout title="Log Activity Attendance">
    <AppPageHeader title="Log Activity Attendance" subtitle="Attendance During Activities Sheet" />
    <ActivityForm :form="form" :students="students" @submit="submit" />
  </AdminLayout>
</template>
