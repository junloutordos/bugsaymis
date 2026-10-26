<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object, scale: Array, task: Number })

const form = useForm({ agree: false, task: props.task ?? null })

function start() {
  form.post(route('student-portal.teacher-evaluations.accept'))
}
</script>

<template>
  <Head title="Before you begin" />
  <StudentPortalLayout title="Teacher Evaluation">
    <div class="mx-auto max-w-2xl space-y-6 px-4 py-6">
      <header>
        <p class="text-xs font-semibold uppercase tracking-wide text-indigo-600">Teacher Evaluation</p>
        <h1 class="mt-1 font-heading text-2xl font-semibold text-indigo-900">Before you begin</h1>
        <p class="mt-1 text-sm text-slate-500">{{ period.name }}</p>
      </header>

      <section class="flex items-start gap-3 rounded-xl border border-indigo-100 bg-indigo-50 p-4">
        <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
        <div class="text-sm text-slate-700">
          <p class="font-medium text-indigo-900">Your evaluation is anonymous</p>
          <p class="mt-1">
            Your ratings and comments are saved without your name. Your teachers and the CID will never see who gave which rating or comment,
            and reports cannot be traced back to you. The system only records that you finished, so you are not asked again.
          </p>
        </div>
      </section>

      <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-500">How to evaluate</h2>
        <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-slate-700">
          <li>You will evaluate each of your teachers, one at a time. Do each evaluation yourself, on your own.</li>
          <li>Rate every item using the scale below. Think of your own experience in that class, not what others say.</li>
          <li>Comments are optional. If you write one, be specific, fair and respectful.</li>
          <li>Your progress is saved as you go, so you can stop and continue later.</li>
          <li>Once you submit an evaluation it is final and cannot be changed.</li>
          <li>Evaluations can only be done while connected to the campus Wi-Fi or a computer lab PC. Your other student portal features are not affected.</li>
        </ol>

        <dl class="mt-5 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
          <div v-for="s in scale" :key="s.score" class="flex items-start gap-3 px-3 py-2.5">
            <dt class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-xs font-semibold text-white">{{ s.score }}</dt>
            <dd>
              <span class="font-medium text-slate-800">{{ s.label }}</span>
              <span class="block text-slate-500">{{ s.hint }}</span>
            </dd>
          </div>
        </dl>
      </section>

      <form class="space-y-4" @submit.prevent="start">
        <label class="flex items-start gap-3 text-sm text-slate-700">
          <input v-model="form.agree" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          <span>I have read the instructions. I understand that my evaluation is anonymous, and that I am answering it myself.</span>
        </label>
        <p v-if="form.errors.agree" class="text-sm text-rose-600">Please tick the box to continue.</p>

        <div class="flex items-center justify-end gap-3">
          <Link :href="route('student-portal.teacher-evaluations.index')" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Back</Link>
          <button
            type="submit"
            :disabled="!form.agree || form.processing"
            class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50"
          >
            Start evaluation
          </button>
        </div>
      </form>
    </div>
  </StudentPortalLayout>
</template>
