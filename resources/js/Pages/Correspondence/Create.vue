<script setup>
import { ref, computed } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import StudentSearchInput from '@/Components/StudentSearchInput.vue'
import { DocumentArrowUpIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  correspondence: { type: Object, default: null }, // set when editing / resubmitting
})

const editing = computed(() => !!props.correspondence)
const changeStudent = ref(!editing.value)
const fileError = ref('')
const MAX_BYTES = 10 * 1024 * 1024

const form = useForm({
  student_id:  props.correspondence?.student_id ?? null,
  type:        props.correspondence?.type ?? 'academic',
  subject:     props.correspondence?.subject ?? '',
  remarks:     props.correspondence?.remarks ?? '',
  file_base64: '',
  file_name:   '',
})

const types = [
  { value: 'academic',   label: 'Academic status' },
  { value: 'behavioral', label: 'Behavioral status' },
  { value: 'both',       label: 'Academic and behavioral' },
]

// Cloudflare blocks multipart uploads: send the PDF as a base64 data URI in a JSON body.
function onFile(e) {
  fileError.value = ''
  const file = e.target.files?.[0]
  if (!file) return
  if (file.type !== 'application/pdf' && !file.name.toLowerCase().endsWith('.pdf')) {
    fileError.value = 'Please choose a PDF file.'
    e.target.value = ''
    return
  }
  if (file.size > MAX_BYTES) {
    fileError.value = 'The PDF must be 10 MB or smaller.'
    e.target.value = ''
    return
  }
  const reader = new FileReader()
  reader.onload = (ev) => { form.file_base64 = ev.target.result; form.file_name = file.name }
  reader.readAsDataURL(file)
}

const canSubmit = computed(() =>
  form.student_id && form.subject.trim() && (editing.value || form.file_base64) && !form.processing)

function submit() {
  if (editing.value) {
    form.put(route('correspondences.update', props.correspondence.id))
  } else {
    form.post(route('correspondences.store'))
  }
}
</script>

<template>
  <Head :title="editing ? 'Edit letter' : 'New letter'" />
  <AdminLayout :title="editing ? 'Edit letter' : 'New letter'">
    <div class="mx-auto max-w-2xl space-y-6">
      <AppPageHeader :title="editing ? `Edit ${correspondence.reference_no}` : 'New letter to parents/guardians'"
        subtitle="Attach the duly signed letter. The Records Management Unit will review it and release it to the parent/guardian." />

      <div v-if="correspondence?.return_reason" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
        <p class="font-semibold">Returned by RMU for correction</p>
        <p class="mt-1">{{ correspondence.return_reason }}</p>
        <p class="mt-2 text-xs text-amber-700">Attach the corrected letter and save to send it back to RMU.</p>
      </div>

      <AppCard>
        <form @submit.prevent="submit" class="space-y-5">

          <div v-if="editing && !changeStudent">
            <label class="app-label">Scholar <span class="text-rose-500">*</span></label>
            <div class="flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
              <span class="font-medium text-slate-800">{{ correspondence.student_name }}</span>
              <button type="button" class="text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="changeStudent = true; form.student_id = null">Change</button>
            </div>
          </div>
          <StudentSearchInput v-else v-model="form.student_id" search-route-name="correspondences.students.search"
            label="Scholar" :error="form.errors.student_id" />

          <div>
            <label class="app-label">Letter is about <span class="text-rose-500">*</span></label>
            <div class="flex flex-wrap gap-2">
              <label v-for="t in types" :key="t.value"
                :class="['cursor-pointer rounded-lg border px-3 py-2 text-sm', form.type === t.value ? 'border-indigo-500 bg-indigo-50 text-indigo-700 font-medium' : 'border-slate-200 text-slate-600 hover:bg-slate-50']">
                <input type="radio" v-model="form.type" :value="t.value" class="sr-only" /> {{ t.label }}
              </label>
            </div>
          </div>

          <div>
            <label class="app-label">Subject <span class="text-rose-500">*</span></label>
            <input v-model="form.subject" type="text" maxlength="255" placeholder="e.g. Notice on First Quarter academic standing"
              class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <p v-if="form.errors.subject" class="mt-1 text-xs text-red-500">{{ form.errors.subject }}</p>
          </div>

          <div>
            <label class="app-label">Note to RMU <span class="text-slate-400 font-normal">(optional)</span></label>
            <textarea v-model="form.remarks" rows="3" maxlength="2000"
              class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
          </div>

          <div>
            <label class="app-label">Signed letter (PDF, up to 10 MB) <span v-if="!editing" class="text-rose-500">*</span></label>
            <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-dashed border-slate-300 bg-slate-50 px-4 py-4 text-sm text-slate-600 hover:bg-slate-100">
              <DocumentArrowUpIcon class="h-6 w-6 shrink-0 text-slate-400" />
              <span class="min-w-0 truncate">
                {{ form.file_name || (editing ? `Current: ${correspondence.file_name} — choose a new PDF to replace it` : 'Choose the signed PDF') }}
              </span>
              <input type="file" accept="application/pdf,.pdf" class="sr-only" @change="onFile" />
            </label>
            <p v-if="fileError || form.errors.file_base64" class="mt-1 text-xs text-red-500">{{ fileError || form.errors.file_base64 }}</p>
          </div>

          <div class="flex gap-3 pt-2">
            <a :href="editing ? route('correspondences.show', correspondence.id) : route('correspondences.index')"
               class="flex-1 rounded-lg border border-slate-200 px-4 py-2 text-center text-sm text-slate-600 hover:bg-slate-50">Cancel</a>
            <button type="submit" :disabled="!canSubmit"
              class="flex-1 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
              {{ form.processing ? 'Submitting…' : (editing ? 'Save and send to RMU' : 'Submit to RMU') }}
            </button>
          </div>
        </form>
      </AppCard>
    </div>
  </AdminLayout>
</template>
