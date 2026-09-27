<script setup>
import { Head, Link } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'

defineProps({ surveys: Array })
</script>

<template>
  <Head title="PRAISE Surveys" />
  <StudentPortalLayout title="PRAISE Surveys">
    <div class="max-w-lg mx-auto py-6 px-4 space-y-4">
      <h1 class="text-lg font-semibold text-slate-800">Pending Surveys</h1>
      <p class="text-sm text-slate-500">Your responses are confidential -- only the overall average is ever shown to reviewers, never your individual answers.</p>

      <Link
        v-for="s in surveys"
        :key="s.id"
        :href="route('student-portal.praise-surveys.show', s.id)"
        class="block bg-white rounded-lg border border-slate-200 p-4 hover:border-indigo-300"
      >
        <div class="font-medium text-slate-800">{{ s.criterion.label }}</div>
        <div class="text-xs text-slate-500">{{ s.criterion.award_type.name }}</div>
      </Link>

      <p v-if="!surveys.length" class="text-sm text-slate-500">No pending surveys right now.</p>
    </div>
  </StudentPortalLayout>
</template>
