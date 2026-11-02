<script setup>
import { ref, computed, watch } from 'vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { TH, TH_END, TD, TR } from '@/Composables/useTableClasses'
import { formatReportValue, NUMERIC_FORMATS } from '@/Utils/reportFormat'

const props = defineProps({
  columns: { type: Array, required: true },
  rows: { type: Array, required: true },
})

const PER_PAGE = ref(15)
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(props.rows.length / PER_PAGE.value)))
const displayed = computed(() => props.rows.slice((currentPage.value - 1) * PER_PAGE.value, currentPage.value * PER_PAGE.value))

watch(() => props.rows, () => { currentPage.value = 1 })

const isNumeric = (col) => (col.align ? col.align === 'right' : NUMERIC_FORMATS.includes(col.format))
</script>

<template>
  <AppTable :is-empty="!rows.length" :skeleton-cols="columns.length">
    <template #head>
      <th v-for="col in columns" :key="col.key" :class="isNumeric(col) ? TH_END : TH">{{ col.label }}</th>
    </template>
    <tr v-for="(row, i) in displayed" :key="i" :class="TR">
      <td v-for="col in columns" :key="col.key" :class="[TD, isNumeric(col) ? 'text-right tabular-nums' : '']">
        {{ formatReportValue(row[col.key], col.format) }}
      </td>
    </tr>
    <template #empty>
      <EmptyState title="No records for the selected filters" subtitle="Try widening the date range or clearing a filter." />
    </template>
    <template #footer>
      <div class="flex items-center justify-between px-4 py-3">
        <span class="text-xs text-slate-500">{{ rows.length.toLocaleString('en-PH') }} record{{ rows.length === 1 ? '' : 's' }}</span>
        <PaginationControl :current-page="currentPage" :total-pages="totalPages" @prev="currentPage--" @next="currentPage++" :per-page="PER_PAGE" :total="rows.length" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1" />
      </div>
    </template>
  </AppTable>
</template>
