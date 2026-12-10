<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { ChevronRightIcon, ExclamationTriangleIcon, InformationCircleIcon, UserGroupIcon } from '@heroicons/vue/24/outline'

defineProps({
  documents: { type: Array, required: true },
  progress: { type: Array, default: () => [] },
})

const page = usePage()
const AUDIENCE = { employee: 'Employees', student: 'Enrolled students' }
const pct = (p) => (p.total ? Math.round((p.done / p.total) * 100) : 0)
const fmt = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
</script>

<template>
  <Head title="Privacy & Terms" />
  <AdminLayout title="Privacy & Terms">
    <div class="space-y-6">
      <AppPageHeader hero title="Privacy & Terms" subtitle="Write, publish and follow up the documents people are asked to accept.">
        <template #actions>
          <AppButton as="link" variant="secondary" :href="route('admin.policies.compliance')"><UserGroupIcon class="h-4 w-4" /> Who has agreed</AppButton>
        </template>
      </AppPageHeader>

      <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error" />

      <div v-if="!progress.length" class="flex gap-3 rounded-xl bg-indigo-50 px-4 py-3.5 text-sm text-indigo-900 ring-1 ring-indigo-100">
        <InformationCircleIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
        <p><strong class="font-semibold">The agreement screen is off.</strong> Nobody is asked anything until you publish a document. Saving a draft changes nothing for users.</p>
      </div>

      <div v-else class="grid gap-4 sm:grid-cols-2">
        <Link v-for="p in progress" :key="p.audience" :href="route('admin.policies.compliance', { audience: p.audience, status: 'pending' })"
          class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 transition-shadow hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ AUDIENCE[p.audience] }}</p>
          <p class="mt-2 font-heading text-3xl font-semibold tabular-nums text-slate-900">{{ pct(p) }}%</p>
          <div class="mt-2 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: pct(p) + '%' }" /></div>
          <p class="mt-2 text-xs text-slate-500">{{ p.done }} of {{ p.total }} have accepted</p>
        </Link>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <Link v-for="d in documents" :key="d.key" :href="route('admin.policies.edit', d.key)"
          class="group flex flex-col rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 transition-shadow hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <h2 class="font-heading text-sm font-semibold text-slate-900">{{ d.title }}</h2>
              <p class="mt-0.5 text-xs text-slate-500">{{ d.summary }}</p>
            </div>
            <ChevronRightIcon class="h-4 w-4 shrink-0 text-slate-300 transition-colors group-hover:text-indigo-600" />
          </div>
          <div class="mt-4 flex flex-wrap items-center gap-2">
            <AppBadge :color="d.version ? 'green' : 'slate'">{{ d.version ? `Version ${d.version} published` : d.withdrawn ? 'Withdrawn' : 'Not published' }}</AppBadge>
            <AppBadge v-if="d.version && d.unpublished_changes" color="indigo">Draft has changes</AppBadge>
            <AppBadge v-if="d.blanks" color="amber"><ExclamationTriangleIcon class="mr-1 h-3 w-3" />{{ d.blanks }} blank(s) to fill</AppBadge>
          </div>
          <p v-if="d.published_at" class="mt-3 text-xs text-slate-500">
            Published {{ fmt(d.published_at) }}<span v-if="d.required_from"> · required from {{ fmt(d.required_from) }}</span>
          </p>
        </Link>
      </div>
    </div>
  </AdminLayout>
</template>
