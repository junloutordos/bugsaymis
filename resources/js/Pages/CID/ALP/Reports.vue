<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  type: { type: String, required: true },
  title: { type: String, required: true },
  rows: { type: Array, default: () => [] },
  schoolYears: { type: Array, default: () => [] },
  selectedSchoolYearId: [Number, String],
})

const selectYear = (id) => router.get(route('alp.reports.index', props.type), { school_year_id: id }, { preserveState: true })
const label = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, c => c.toUpperCase())
const color = (status) => ({ approved: 'success', noted: 'success', returned: 'danger', draft: 'neutral' }[status] || 'warning')
</script>

<template>
  <Head :title="title" />
  <AdminLayout :title="title">
    <div class="space-y-6">
      <AppPageHeader hero :title="title" :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: title }]">
        <template #actions>
          <AppSelect :model-value="selectedSchoolYearId" :show-blank="false" aria-label="School year" class="min-w-40" @update:model-value="selectYear">
            <option v-for="year in schoolYears" :key="year.id" :value="year.id">{{ year.name }}</option>
          </AppSelect>
        </template>
      </AppPageHeader>

      <AppCard v-if="rows.length">
        <ul class="divide-y divide-slate-100">
          <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center gap-2 py-3 first:pt-0 last:pb-0">
            <div class="min-w-0 flex-1">
              <Link :href="route('alp.cycles.show', row.cycle_id)" class="text-sm font-medium text-slate-800 hover:text-indigo-700">{{ row.club }}</Link>
              <p class="text-xs text-slate-500"><span v-if="row.subject">{{ row.subject }} · </span>{{ row.period }}</p>
            </div>
            <AppBadge :color="color(row.status)">{{ label(row.status) }}</AppBadge>
            <AppButton as="a" :href="row.pdf_url" target="_blank" size="sm" variant="secondary">PDF</AppButton>
          </li>
        </ul>
      </AppCard>
      <EmptyState v-else title="No reports for this school year" subtitle="Reports are prepared from each club's page." />
    </div>
  </AdminLayout>
</template>
