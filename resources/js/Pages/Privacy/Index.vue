<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import PolicyProse from '@/Components/Policies/PolicyProse.vue'
import PrivacyPolicyContent from '@/Components/PrivacyPolicyContent.vue'

// `policy` is the published notice; until one exists the built-in page is shown.
defineProps({ policy: { type: Object, default: null } })

const fmt = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
</script>

<template>
  <Head title="Data Privacy Policy" />
  <AdminLayout title="Data Privacy Policy">
    <div v-if="policy" class="mx-auto max-w-4xl space-y-6">
      <AppPageHeader hero :title="policy.title" :subtitle="`Version ${policy.version} · ${fmt(policy.published_at)}`" />
      <AppCard padding="lg"><PolicyProse :html="policy.html" /></AppCard>
    </div>
    <PrivacyPolicyContent v-else />
  </AdminLayout>
</template>
