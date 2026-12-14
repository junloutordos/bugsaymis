<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import SignedInRequests from '../Components/SignedInRequests.vue'

defineProps({ documents: Array, requests: Array, claimLocation: String })
</script>

<template>
  <Head title="My Record Requests" />
  <AdminLayout title="My Record Requests">
    <AppPageHeader title="My record requests" subtitle="Internal requests to the Registrar and other offices" />
    <SignedInRequests :documents="documents" :requests="requests" :claim-location="claimLocation" routes="request-center.my" :needs-files="false" />
  </AdminLayout>
</template>
