<script setup>
import { useForm } from '@inertiajs/vue3'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppInput from '@/Components/AppInput.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  deductionPoints: { type: Object, required: true },
  defaults: { type: Object, required: true },
  complianceReminders: { type: Object, required: true },
})

const form = useForm({
  tardy: props.deductionPoints.tardy,
  cutting: props.deductionPoints.cutting,
  absence: props.deductionPoints.absence,
})

const reminderForm = useForm({
  enabled: !!props.complianceReminders.enabled,
  min_missing: props.complianceReminders.min_missing,
  escalation_days: props.complianceReminders.escalation_days,
})
function saveReminders() {
  reminderForm.patch(route('homeroom-attendance.settings.compliance-reminders'), { preserveScroll: true })
}

function submit() {
  form.patch(route('homeroom-attendance.settings.update'), { preserveScroll: true })
}

function resetToDefaults() {
  form.tardy = props.defaults.tardy
  form.cutting = props.defaults.cutting
  form.absence = props.defaults.absence
}
</script>

<template>
  <Head title="Homeroom Attendance Settings" />
  <AdminLayout title="Homeroom Attendance Settings">
    <AppPageHeader title="Deduction Points" subtitle="Used to compute Days Present on the monthly Record on Attendance and Punctuality (CIM 7.0 defaults shown)" />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-6 max-w-md">
      <div class="space-y-4">
        <AppInput v-model.number="form.tardy" type="number" step="0.05" label="Tardy" :error="form.errors.tardy" />
        <AppInput v-model.number="form.cutting" type="number" step="0.05" label="Cutting Class" :error="form.errors.cutting" />
        <AppInput v-model.number="form.absence" type="number" step="0.05" label="Absence (Unexcused)" :error="form.errors.absence" />
      </div>
      <p class="text-xs text-slate-400 mt-3">
        CIM 7.0 defaults: Tardy {{ defaults.tardy }}, Cutting {{ defaults.cutting }}, Absence {{ defaults.absence }}.
        Excused absences never reduce Days Present.
      </p>
      <div class="mt-5 flex gap-2">
        <AppButton variant="secondary" size="sm" @click="resetToDefaults">Reset to Defaults</AppButton>
        <AppButton size="sm" :loading="form.processing" @click="submit">Save</AppButton>
      </div>
    </div>

    <AppPageHeader class="mt-8" title="Subject Teacher Reminders" subtitle="Every school day at 5:00 PM, teachers with unlogged Class Record attendance get one reminder (in-app, push and email)" />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-6 max-w-md">
      <div class="space-y-4">
        <label class="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" v-model="reminderForm.enabled" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          Send the daily 5:00 PM reminder
        </label>
        <AppInput v-model.number="reminderForm.min_missing" type="number" min="1" label="Remind once a teacher has at least this many unlogged class meetings" :error="reminderForm.errors.min_missing" />
        <AppInput v-model.number="reminderForm.escalation_days" type="number" min="2" label="Alert the adviser and coordinator after this many missed meetings in a row" :error="reminderForm.errors.escalation_days" />
      </div>
      <p class="text-xs text-slate-400 mt-3">Today is never counted; teachers excused on a date are skipped for that date.</p>
      <div class="mt-5 flex gap-2">
        <AppButton size="sm" :loading="reminderForm.processing" @click="saveReminders">Save</AppButton>
      </div>
    </div>
  </AdminLayout>
</template>
