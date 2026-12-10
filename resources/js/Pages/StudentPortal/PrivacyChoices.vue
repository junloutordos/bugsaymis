<script setup>
import { Head, Link } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import ChoicesPanel from '@/Components/Policies/ChoicesPanel.vue'

defineProps({ choices: Object, history: Array, readOnly: Boolean, minor: Boolean })
</script>

<template>
  <Head title="My privacy choices" />
  <StudentPortalLayout title="My privacy choices">
    <div class="mx-auto max-w-3xl space-y-6">
      <AppPageHeader hero title="My privacy choices" subtitle="What you allow the campus to do, and what you have accepted." />
      <ChoicesPanel :choices="choices" :history="history" :read-only="readOnly" :minor="minor" save-route="student-portal.policies.choices.save" />
      <p class="text-center text-xs text-slate-500">
        <Link :href="route('privacy.public')" class="font-medium text-indigo-600 hover:underline">Read the full privacy notice</Link>
      </p>
    </div>
  </StudentPortalLayout>
</template>
