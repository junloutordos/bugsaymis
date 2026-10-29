<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({ roster: Object, questions: Array })

const form = useForm({
  item_scores: props.questions.map(() => null),
  remarks: '',
})

async function submit() {
  if (!(await confirmAction({ title: 'Submit your responses?', text: 'You will not be able to change them after submitting.', confirmText: 'Submit' }))) return
  form.post(route('student-portal.praise-surveys.submit', props.roster.id))
}
</script>

<template>
  <Head title="Complete Survey" />
  <StudentPortalLayout title="Complete Survey">
    <div class="max-w-lg mx-auto py-6 px-4">
      <h1 class="text-lg font-semibold text-slate-800 mb-1">{{ roster.criterion.label }}</h1>
      <p class="text-sm text-slate-500 mb-6">Rate each statement from 1 (strongly disagree) to 5 (strongly agree). Your answers are confidential.</p>

      <form @submit.prevent="submit" class="space-y-5 bg-white rounded-lg border border-slate-200 p-6">
        <div v-for="(q, i) in questions" :key="q.id">
          <p class="text-sm font-medium text-slate-700 mb-2">{{ q.label }}</p>
          <div class="flex gap-2">
            <button
              v-for="value in [1, 2, 3, 4, 5]"
              :key="value"
              type="button"
              @click="form.item_scores[i] = value"
              :class="['w-10 h-10 rounded-lg border text-sm font-medium', form.item_scores[i] === value ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-slate-200 text-slate-600']"
            >
              {{ value }}
            </button>
          </div>
        </div>

        <div>
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Comments (optional)</label>
          <textarea v-model="form.remarks" rows="3" class="app-input mt-1"></textarea>
        </div>

        <div v-if="Object.keys(form.errors).length" class="text-sm text-red-600 space-y-1">
          <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
        </div>

        <button
          type="submit"
          :disabled="form.processing || form.item_scores.includes(null)"
          class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50"
        >
          Submit
        </button>
      </form>
    </div>
  </StudentPortalLayout>
</template>
