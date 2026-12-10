<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import ChoicesPanel from '@/Components/Policies/ChoicesPanel.vue'

defineProps({ choices: Object, history: Array, readOnly: Boolean, minor: Boolean })
</script>

<template>
  <Head title="My privacy choices" />
  <AdminLayout title="My privacy choices">
    <div class="mx-auto max-w-3xl space-y-6">
      <AppPageHeader hero title="My privacy choices" subtitle="What you allow the campus to do, and what you have accepted." />
      <ChoicesPanel :choices="choices" :history="history" :read-only="readOnly" :minor="minor" save-route="policies.choices.save" />
    </div>
  </AdminLayout>
</template>
