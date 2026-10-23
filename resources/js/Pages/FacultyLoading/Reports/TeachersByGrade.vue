<template>
  <Head title="Teachers by Grade Level" />
  <AdminLayout title="Teachers by Grade Level">
    <div class="space-y-6">

      <AppPageHeader title="Teachers by Grade Level" subtitle="Teachers and the subjects they handle, grouped by grade level">
        <template #actions>
          <AppButton as="a" :href="exportUrl('pdf')" target="_blank" variant="secondary">
            <DocumentTextIcon class="h-4 w-4" /> PDF
          </AppButton>
          <AppButton as="a" :href="exportUrl('excel')" variant="secondary">
            <ArrowDownTrayIcon class="h-4 w-4" /> Excel
          </AppButton>
        </template>
      </AppPageHeader>

      <AppFilterBar>
        <div class="flex-1 min-w-[180px]">
          <AppSelect v-model="filters.term_id" label="Academic Term" :show-blank="false" @change="applyFilters">
            <option v-for="t in terms" :key="t.id" :value="t.id">
              {{ t.label }}{{ t.is_current ? ' (current)' : '' }}
            </option>
          </AppSelect>
        </div>
        <div class="w-40">
          <AppSelect v-model="filters.grade" label="Grade Level" placeholder="All Grades" @change="applyFilters">
            <option v-for="g in [7, 8, 9, 10, 11, 12]" :key="g" :value="g">Grade {{ g }}</option>
          </AppSelect>
        </div>
        <div class="flex-1 min-w-[180px]">
          <AppInput v-model="filters.search" label="Search Teacher" placeholder="Name..." @input="debouncedApply" />
        </div>
      </AppFilterBar>

      <EmptyState v-if="!groups.length" title="No teaching assignments found" subtitle="Try another term or grade level." :icon="TableCellsIcon" />

      <AppCard v-for="g in groups" :key="g.grade" :padded="false">
        <div class="px-4 py-2.5 border-b border-slate-100 flex items-center justify-between">
          <h3 class="font-heading text-sm font-semibold text-slate-900">Grade {{ g.grade }}</h3>
          <span class="text-xs text-slate-500">{{ g.teachers.length }} teacher{{ g.teachers.length === 1 ? '' : 's' }}</span>
        </div>
        <div class="divide-y divide-slate-100">
          <div v-for="(t, i) in g.teachers" :key="t.id" class="px-4 py-2.5 flex flex-col sm:flex-row sm:gap-4">
            <p class="sm:w-64 shrink-0 text-sm font-medium text-slate-800">
              <span class="text-xs text-slate-400 mr-1.5">{{ i + 1 }}.</span>{{ t.name }}
            </p>
            <ul class="text-sm text-slate-600 space-y-0.5">
              <li v-for="s in t.subjects" :key="s.name">
                {{ s.name }} <span class="text-xs text-slate-400">({{ s.sections.join(', ') }})</span>
              </li>
            </ul>
          </div>
        </div>
      </AppCard>

    </div>
  </AdminLayout>
</template>

<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppInput from '@/Components/AppInput.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppCard from '@/Components/AppCard.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { ArrowDownTrayIcon, DocumentTextIcon, TableCellsIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  groups:      { type: Array,  default: () => [] },
  terms:       { type: Array,  default: () => [] },
  currentTerm: { type: Object, default: null },
  filters:     { type: Object, default: () => ({}) },
})

const filters = ref({
  term_id: props.filters.term_id ?? props.currentTerm?.id ?? '',
  grade:   props.filters.grade ?? '',
  search:  props.filters.search ?? '',
})

function query() {
  return {
    term_id: filters.value.term_id || undefined,
    grade:   filters.value.grade   || undefined,
    search:  filters.value.search  || undefined,
  }
}

function exportUrl(kind) {
  return route(`faculty-loading.reports.teachers-by-grade.${kind}`, query())
}

function applyFilters() {
  router.get(route('faculty-loading.reports.teachers-by-grade'), query(), { preserveState: true, replace: true })
}

let debounceTimer = null
function debouncedApply() {
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(applyFilters, 400)
}
</script>
