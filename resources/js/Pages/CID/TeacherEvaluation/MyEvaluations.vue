<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ periods: Array })
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
</script>

<template>
  <Head title="My Evaluations" />
  <AdminLayout title="My Evaluations">
    <div class="mx-auto max-w-3xl space-y-6">
      <div>
        <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">My Teaching Performance Evaluations</h1>
        <p class="mt-1 text-sm text-slate-500">Results released by the CID from student evaluations. Student responses are anonymous.</p>
      </div>
      <div class="divide-y divide-slate-100 overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
        <Link v-for="p in periods" :key="p.id" :href="route('my-evaluations.show', p.id)" class="flex items-center gap-4 p-4 hover:bg-slate-50">
          <div class="min-w-0 flex-1">
            <p class="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium text-slate-900">{{ p.name }}
              <span v-if="p.is_new" class="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">New</span>
              <span v-if="p.version > 1" class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600">Updated · v{{ p.version }}</span>
            </p>
            <p class="text-xs text-slate-500">{{ p.range }} · {{ p.subjects }} subject{{ p.subjects === 1 ? '' : 's' }}</p>
          </div>
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">Overall mean</div><div class="text-xl font-semibold text-slate-900">{{ fmt(p.overall) }}</div></div>
        </Link>
        <p v-if="!periods.length" class="p-8 text-center text-sm text-slate-500">No evaluation results have been released to you yet.</p>
      </div>
    </div>
  </AdminLayout>
</template>
