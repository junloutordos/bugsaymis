<script setup>
import { ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'

defineProps({ files: { type: Array, default: () => [] }, canUpload: Boolean })

const form = useForm({ title: '', description: '', file_name: '', file_base64: '' })
const picker = ref(null)
// Files travel as base64 in the JSON body: Cloudflare blocks multipart uploads.
const pick = (event) => {
  const file = event.target.files?.[0]
  form.file_name = file?.name || ''
  form.file_base64 = ''
  if (!file) return
  const reader = new FileReader()
  reader.onload = () => { form.file_base64 = reader.result }
  reader.readAsDataURL(file)
}
const upload = () => form.post(route('alp.downloadables.store'), { preserveScroll: true, onSuccess: () => { form.reset(); if (picker.value) picker.value.value = '' } })
const remove = async (file) => (await confirmDelete(`Remove "${file.title}"? Advisers will no longer see it.`, { title: 'Remove file?', confirmText: 'Remove' })) && router.delete(route('alp.downloadables.destroy', file.id), { preserveScroll: true })
const size = (bytes) => bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
const date = (value) => new Date(value).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
</script>

<template>
  <Head title="ALP Downloadables" />
  <AdminLayout title="ALP Downloadables">
    <div class="space-y-6">
      <AppPageHeader hero title="Downloadables" :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: 'Downloadables' }]" />

      <AppCard v-if="canUpload" title="Upload a file for advisers">
        <form class="space-y-3" @submit.prevent="upload">
          <AppInput v-model="form.title" label="Title" maxlength="150" required />
          <AppInput v-model="form.description" label="Description (optional)" maxlength="500" />
          <div>
            <label for="downloadable-file" class="mb-1.5 block text-sm font-medium text-slate-700">File (PDF, Word, Excel, PowerPoint or image, up to 10 MB)</label>
            <input id="downloadable-file" ref="picker" type="file" accept=".pdf,.docx,.xlsx,.pptx,.jpg,.jpeg,.png" class="block w-full text-sm text-slate-600" @change="pick" />
          </div>
          <p v-for="(message, field) in form.errors" :key="field" class="text-xs text-danger-600">{{ message }}</p>
          <AppButton type="submit" :disabled="!form.title || !form.file_base64 || form.processing">{{ form.processing ? 'Uploading…' : 'Upload' }}</AppButton>
        </form>
      </AppCard>

      <AppCard v-if="files.length">
        <ul class="divide-y divide-slate-100">
          <li v-for="file in files" :key="file.id" class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1">
              <p class="text-sm font-medium text-slate-800">{{ file.title }}</p>
              <p v-if="file.description" class="text-sm text-slate-600">{{ file.description }}</p>
              <p class="break-all text-xs text-slate-500">{{ file.file_name }} · {{ size(file.size_bytes) }} · {{ date(file.created_at) }} · {{ file.uploader?.name }}</p>
            </div>
            <div class="flex shrink-0 items-center gap-2">
              <a :href="route('alp.downloadables.download', file.id)" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700">Download</a>
              <AppButton v-if="canUpload" size="sm" variant="ghost" @click="remove(file)">Remove</AppButton>
            </div>
          </li>
        </ul>
      </AppCard>
      <EmptyState v-else title="No files yet" />
    </div>
  </AdminLayout>
</template>
