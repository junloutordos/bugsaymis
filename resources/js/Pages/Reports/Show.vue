<script setup>
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import ReportFilterBar from '@/Components/Reports/ReportFilterBar.vue'
import ReportKpiRow from '@/Components/Reports/ReportKpiRow.vue'
import ReportChart from '@/Components/Reports/ReportChart.vue'
import ReportTable from '@/Components/Reports/ReportTable.vue'
import ExportMenu from '@/Components/Reports/ExportMenu.vue'
import { StarIcon } from '@heroicons/vue/24/outline'
import { StarIcon as StarSolid } from '@heroicons/vue/24/solid'

const props = defineProps({
  report: Object, filters: Object, filterErrors: { type: [Object, Array], default: () => ({}) },
  result: Object, divisions: Array, isFavorite: Boolean, canExport: Boolean,
})

function apply(f) {
  const params = {}
  Object.entries(f).forEach(([k, v]) => { if (v !== null && v !== '') params[k] = v })
  router.get(route('reports.show', props.report.key), params, {
    preserveState: true, preserveScroll: true, only: ['filters', 'result', 'filterErrors'],
  })
}

const toggleFavorite = () => router.post(route('reports.favorite', props.report.key), {}, { preserveScroll: true, only: ['isFavorite'] })
</script>

<template>
  <Head :title="report.title" />
  <AdminLayout :title="report.title">
    <div>
      <AppPageHeader
        :title="report.title"
        :subtitle="report.description"
        :breadcrumb="[{ label: 'Report Center', href: route('reports.index') }, { label: report.category_label }]"
      >
        <template #actions>
          <button type="button" class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-amber-500" :title="isFavorite ? 'Remove from favorites' : 'Add to favorites'" @click="toggleFavorite">
            <component :is="isFavorite ? StarSolid : StarIcon" class="h-5 w-5" :class="isFavorite ? 'text-amber-500' : ''" />
          </button>
          <ExportMenu :report-key="report.key" :filters="filters" :disabled="!canExport || !result.rows.length" />
        </template>
      </AppPageHeader>

      <ReportFilterBar :report="report" :filters="filters" :divisions="divisions" :errors="filterErrors" @apply="apply" />
      <ReportKpiRow :items="result.summary" />
      <ReportChart v-if="result.chart && result.rows.length" :chart="result.chart" />
      <ReportTable :columns="result.columns" :rows="result.rows" />
    </div>
  </AdminLayout>
</template>
