<script setup>
import { Head, useForm, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import ActivityForm from './components/ActivityForm.vue'
import { TrashIcon } from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
  log: { type: Object, required: true },
  students: { type: Array, required: true },
})

const form = useForm({
  title: props.log.title,
  activity_date: props.log.activity_date,
  is_off_campus: props.log.is_off_campus,
  session: props.log.session,
  rows: props.students.map(s => ({
    student_id: s.student_id,
    included: s.included,
    am_status: s.am_status,
    pm_status: s.pm_status,
    remarks: s.remarks,
  })),
})

function submit() {
  form.put(route('homeroom-attendance.activities.update', props.log.id), { preserveScroll: true })
}

async function remove() {
  if (!await confirmDelete(`"${props.log.title}" and all its attendance records will be removed.`)) return
  router.delete(route('homeroom-attendance.activities.destroy', props.log.id))
}
</script>

<template>
  <Head title="Edit Activity Attendance" />
  <AdminLayout title="Edit Activity Attendance">
    <AppPageHeader title="Edit Activity Attendance" subtitle="Attendance During Activities Sheet">
      <template #actions>
        <AppButton variant="secondary" size="sm" @click="remove">
          <TrashIcon class="h-4 w-4" /> Delete Activity
        </AppButton>
      </template>
    </AppPageHeader>
    <p class="mb-3 text-xs text-slate-500">Tick a student to include them. Students enrolled after the activity can be added here.</p>
    <ActivityForm :form="form" :students="students" submit-label="Save Changes" @submit="submit" />
  </AdminLayout>
</template>
