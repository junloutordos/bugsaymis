<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  report: { type: Object, required: true },
  links: { type: Array, default: () => [] },
  schoolYears: { type: Array, default: () => [] },
  selectedSchoolYearId: [Number, String],
})

const query = () => ({ school_year_id: props.selectedSchoolYearId })
const selectYear = (id) => router.get(route('alp.reports.consolidated.show', props.report.key), { school_year_id: id }, { preserveState: true })

const format = (col, value) => {
  if (!col.numeric || value === '' || value === null || value === undefined) return value
  const decimals = col.label.includes('₱') ? 2 : col.label.includes('%') ? 1 : 0
  return Number(value).toLocaleString('en-PH', { minimumFractionDigits: decimals, maximumFractionDigits: decimals })
}
</script>

<template>
  <Head :title="report.title" />
  <AdminLayout :title="report.title">
    <div class="space-y-6">
      <AppPageHeader hero :title="report.title" :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: report.title }]">
        <template #actions>
          <AppSelect :model-value="selectedSchoolYearId" :show-blank="false" aria-label="School year" class="min-w-40" @update:model-value="selectYear">
            <option v-for="year in schoolYears" :key="year.id" :value="year.id">{{ year.name }}</option>
          </AppSelect>
          <AppButton as="a" :href="route('alp.reports.consolidated.pdf', { report: report.key, ...query() })" target="_blank" variant="secondary">PDF</AppButton>
          <AppButton as="a" :href="route('alp.reports.consolidated.xlsx', { report: report.key, ...query() })" variant="secondary">Excel</AppButton>
        </template>
      </AppPageHeader>

      <nav class="flex flex-wrap gap-2" aria-label="Consolidated reports">
        <Link v-for="link in links" :key="link.key" :href="route('alp.reports.consolidated.show', { report: link.key, ...query() })"
          class="rounded-lg border px-3 py-1.5 text-xs font-medium"
          :class="link.key === report.key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'">
          {{ link.title }}
        </Link>
      </nav>

      <AppCard v-if="report.rows.length">
        <div class="-mx-4 overflow-x-auto sm:mx-0">
          <table class="min-w-full text-sm">
            <thead>
              <tr class="border-b border-slate-200">
                <th v-for="col in report.columns" :key="col.key" class="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500" :class="col.numeric ? 'text-right' : 'text-left'">{{ col.label }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="(row, i) in report.rows" :key="i">
                <td v-for="col in report.columns" :key="col.key" class="px-3 py-2 text-slate-700" :class="col.numeric ? 'text-right tabular-nums' : ''">{{ format(col, row[col.key]) }}</td>
              </tr>
            </tbody>
            <tfoot v-if="report.totals">
              <tr class="border-t-2 border-slate-200 font-semibold text-slate-800">
                <td v-for="col in report.columns" :key="col.key" class="px-3 py-2" :class="col.numeric ? 'text-right tabular-nums' : ''">{{ format(col, report.totals[col.key] ?? '') }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </AppCard>
      <EmptyState v-else :title="report.empty || 'No clubs for this school year'" :subtitle="report.key === 'awards' ? 'Awards appear here once advisers add them on the club page.' : 'Clubs appear here once an ALP cycle exists for the school year.'" />
    </div>
  </AdminLayout>
</template>
