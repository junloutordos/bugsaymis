<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ surveys: Array })
</script>

<template>
  <Head title="My PRAISE Surveys" />
  <AdminLayout title="My PRAISE Surveys">
    <div class="max-w-lg mx-auto space-y-6">
      <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Pending Surveys</h1>

      <Link
        v-for="s in surveys"
        :key="s.id"
        :href="route('rewards.my-surveys.show', s.id)"
        class="block bg-white rounded-lg border border-slate-200 p-4 hover:border-indigo-300"
      >
        <div class="font-medium text-slate-800">{{ s.criterion.label }}</div>
        <div class="text-xs text-slate-500">{{ s.criterion.award_type.name }}</div>
      </Link>

      <p v-if="!surveys.length" class="text-sm text-slate-500">No pending surveys right now.</p>
    </div>
  </AdminLayout>
</template>
