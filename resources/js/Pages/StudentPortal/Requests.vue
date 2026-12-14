<script setup>
import { Head } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import StudentPageHeader from '@/Components/StudentPortal/StudentPageHeader.vue'
import SignedInRequests from '@/Pages/RequestCenter/Components/SignedInRequests.vue'

defineProps({ documents: Array, requests: Array, claimLocation: String })
</script>

<template>
  <Head title="Record Requests" />
  <StudentPortalLayout title="Record Requests">
    <StudentPageHeader title="Record requests" subtitle="Ask the Registrar for your school records" />
    <SignedInRequests :documents="documents" :requests="requests" :claim-location="claimLocation" routes="student-portal.requests" />
  </StudentPortalLayout>
</template>
