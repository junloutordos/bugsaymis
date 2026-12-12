<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import {
  ChartPieIcon,
  ChevronRightIcon,
  ClipboardDocumentListIcon,
  DocumentChartBarIcon,
  DocumentTextIcon,
  ExclamationTriangleIcon,
  PresentationChartBarIcon,
  ChatBubbleBottomCenterTextIcon,
  CalendarDaysIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  registers: { type: Array, default: () => [] },
  consolidated: { type: Array, default: () => [] },
  schoolYears: { type: Array, default: () => [] },
  selectedSchoolYearId: [Number, String],
})

// One icon per register so the page scans at a glance.
const REGISTER_ICONS = {
  accomplishment: PresentationChartBarIcon,
  activity_proposal: DocumentTextIcon,
  activity_report: ClipboardDocumentListIcon,
  attendance_summary: CalendarDaysIcon,
  attendance_infractions: ExclamationTriangleIcon,
  anecdotal: ChatBubbleBottomCenterTextIcon,
}

const selectYear = (id) => router.get(route('alp.reports.hub'), { school_year_id: id }, { preserveState: true })
const tile = 'group flex items-center gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70 transition hover:shadow-md hover:ring-indigo-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500'
</script>

<template>
  <Head title="ALP Reports" />
  <AdminLayout title="ALP Reports">
    <div class="space-y-8">
      <AppPageHeader
        title="Reports"
        subtitle="Every ALP report in one place."
        :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: 'Reports' }]"
      >
        <template #actions>
          <AppSelect data-help="alp-reports-year" :model-value="selectedSchoolYearId" :show-blank="false" aria-label="School year" class="min-w-40" @update:model-value="selectYear">
            <option v-for="year in schoolYears" :key="year.id" :value="year.id">{{ year.name }}</option>
          </AppSelect>
        </template>
      </AppPageHeader>

      <section aria-labelledby="registers-h" data-help="alp-reports-registers">
        <div class="mb-3">
          <h2 id="registers-h" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Club reports</h2>
          <p class="mt-1 text-sm text-slate-500">One report type across the clubs you can see, with status and PDF.</p>
        </div>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <Link v-for="item in registers" :key="item.type" :href="route('alp.reports.index', { type: item.type, school_year_id: selectedSchoolYearId })" :class="tile">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600 transition group-hover:bg-indigo-100">
              <component :is="REGISTER_ICONS[item.type] || DocumentTextIcon" class="h-5 w-5" />
            </span>
            <span class="min-w-0 flex-1 text-sm font-medium text-slate-800">{{ item.name }}</span>
            <ChevronRightIcon class="h-4 w-4 shrink-0 text-slate-300 transition group-hover:translate-x-0.5 group-hover:text-indigo-500" />
          </Link>
        </div>
      </section>

      <section aria-labelledby="consolidated-h" data-help="alp-reports-consolidated">
        <div class="mb-3">
          <h2 id="consolidated-h" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Consolidated reports</h2>
          <p class="mt-1 text-sm text-slate-500">All clubs combined for the selected school year, with PDF and Excel export.</p>
        </div>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          <Link v-for="item in consolidated" :key="item.key" :href="route('alp.reports.consolidated.show', { report: item.key, school_year_id: selectedSchoolYearId })" :class="tile">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600 transition group-hover:bg-indigo-50 group-hover:text-indigo-600">
              <component :is="item.key === 'summary' ? ChartPieIcon : DocumentChartBarIcon" class="h-5 w-5" />
            </span>
            <span class="min-w-0 flex-1 text-sm font-medium text-slate-800">{{ item.name }}</span>
            <ChevronRightIcon class="h-4 w-4 shrink-0 text-slate-300 transition group-hover:translate-x-0.5 group-hover:text-indigo-500" />
          </Link>
        </div>
      </section>
    </div>
  </AdminLayout>
</template>
