<script setup>
// Placeholder so the controller's Inertia component exists; replaced by the full page in the frontend task.
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ report: Object })
</script>

<template>
  <Head :title="report.title" />
  <AdminLayout :title="report.title" />
</template>
