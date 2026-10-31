<script setup>
import { reactive } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { useSubmit } from '@/Composables/useSubmit'

const props = defineProps({ types: Array })
const { isSubmitting, submit } = useSubmit()

const forms = reactive({})
for (const t of props.types) {
  forms[t.id] = { name: t.name, requires_subject: !!t.requires_subject, is_active: !!t.is_active, sort_order: t.sort_order, rubric_quality: t.rubric_quality ?? '', rubric_efficiency: t.rubric_efficiency ?? '', rubric_timeliness: t.rubric_timeliness ?? '' }
}
const fresh = reactive({ code: '', name: '', requires_subject: false, is_active: true, sort_order: props.types.length + 1, rubric_quality: '', rubric_efficiency: '', rubric_timeliness: '' })

const save = (id) => submit((opts) => router.put(route('submission-rating.types.update', id), forms[id], opts), { preserveScroll: true, resetOnSuccess: true })
const add = () => submit((opts) => router.post(route('submission-rating.types.store'), fresh, opts), { preserveScroll: true, resetOnSuccess: true })
</script>

<template>
  <Head title="Document types & rubrics" />
  <AdminLayout title="Document types & rubrics">
    <AppPageHeader title="Document types & rubrics" subtitle="The text unit heads and members see when rating. Ratings are on a 1 to 5 scale." />

    <div v-for="t in types" :key="t.id" class="mb-5 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
      <div class="grid gap-3 md:grid-cols-4">
        <AppInput v-model="forms[t.id].name" label="Name" class="md:col-span-2" />
        <AppInput v-model="forms[t.id].sort_order" label="Order" type="number" />
        <div class="flex items-end gap-4 pb-2 text-sm text-slate-700">
          <label class="flex items-center gap-1.5"><input v-model="forms[t.id].requires_subject" type="checkbox" class="rounded border-slate-300 text-indigo-600"> Needs subject</label>
          <label class="flex items-center gap-1.5"><input v-model="forms[t.id].is_active" type="checkbox" class="rounded border-slate-300 text-indigo-600"> Active</label>
        </div>
      </div>
      <div class="mt-3 grid gap-3 md:grid-cols-3">
        <AppTextarea v-model="forms[t.id].rubric_quality" label="Quality (Q) rubric" :rows="5" />
        <AppTextarea v-model="forms[t.id].rubric_efficiency" label="Efficiency (E) rubric" :rows="5" />
        <AppTextarea v-model="forms[t.id].rubric_timeliness" label="Timeliness (T) rubric" :rows="5" />
      </div>
      <div class="mt-3 flex justify-end"><AppButton :disabled="isSubmitting" @click="save(t.id)">Save</AppButton></div>
    </div>

    <div class="rounded-xl border border-dashed border-slate-300 bg-white p-5">
      <h2 class="mb-3 text-sm font-semibold text-slate-800">Add a document type</h2>
      <div class="grid gap-3 md:grid-cols-4">
        <AppInput v-model="fresh.code" label="Code" placeholder="e.g. LESSON_PLAN" />
        <AppInput v-model="fresh.name" label="Name" class="md:col-span-2" />
        <label class="flex items-end gap-1.5 pb-2 text-sm text-slate-700"><input v-model="fresh.requires_subject" type="checkbox" class="rounded border-slate-300 text-indigo-600"> Needs subject</label>
      </div>
      <div class="mt-3 flex justify-end"><AppButton :disabled="isSubmitting || !fresh.code || !fresh.name" @click="add">Add</AppButton></div>
    </div>
  </AdminLayout>
</template>
