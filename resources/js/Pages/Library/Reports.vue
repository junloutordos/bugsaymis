<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  filters: Object,
  categories: Object,
  mostBorrowed: Array,
  frequent: Array,
})

const from = ref(props.filters.from)
const to = ref(props.filters.to)
const category = ref(props.filters.category || '')
const tab = ref('borrowed')

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
const th = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap'

function apply() {
  router.get(route('library.reports.index'), { from: from.value, to: to.value, category: category.value || undefined }, { preserveState: true, replace: true })
}
function exportUrl(type) {
  return route('library.reports.export', { type, from: from.value, to: to.value, category: category.value || undefined })
}
const groupColor = { student: 'indigo', faculty: 'green', staff: 'amber' }
</script>

<template>
  <Head title="Library Reports" />
  <AdminLayout title="Library Reports">
    <div class="space-y-6">
      <AppPageHeader title="Library Reports" subtitle="Most borrowed books and most frequent library users.">
        <template #actions>
          <a :href="exportUrl(tab === 'borrowed' ? 'most-borrowed' : 'frequent-users')">
            <AppButton variant="secondary"><ArrowDownTrayIcon class="h-4 w-4" /> Export Excel</AppButton>
          </a>
        </template>
      </AppPageHeader>

      <div class="flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
        <label class="text-xs font-medium text-slate-500">From<input v-model="from" type="date" :class="[input, 'mt-1 block']" /></label>
        <label class="text-xs font-medium text-slate-500">To<input v-model="to" type="date" :class="[input, 'mt-1 block']" /></label>
        <label class="text-xs font-medium text-slate-500">Borrower category
          <select v-model="category" :class="[input, 'mt-1 block min-w-[10rem]']">
            <option value="">All borrowers</option>
            <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
          </select>
        </label>
        <AppButton @click="apply">Apply</AppButton>
      </div>

      <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-sm" role="tablist">
        <button role="tab" :aria-selected="tab === 'borrowed'" class="rounded-md px-3 py-1.5 font-medium" :class="tab === 'borrowed' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'" @click="tab = 'borrowed'">Most borrowed books</button>
        <button role="tab" :aria-selected="tab === 'frequent'" class="rounded-md px-3 py-1.5 font-medium" :class="tab === 'frequent' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'" @click="tab = 'frequent'">Most frequent users</button>
      </div>

      <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <table v-stack-table v-if="tab === 'borrowed'" class="min-w-full divide-y divide-slate-100">
          <thead class="bg-slate-50/60"><tr>
            <th :class="th">#</th><th :class="th">Accession No.</th><th :class="th">Call No.</th><th :class="th">Title</th><th :class="th">Author</th><th :class="th">Category</th><th :class="[th, 'text-right']">Times borrowed</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100 text-sm text-slate-700">
            <tr v-for="r in mostBorrowed" :key="r.accession" class="hover:bg-indigo-50/40">
              <td class="px-4 py-3 tabular-nums text-slate-400">{{ r.rank }}</td>
              <td class="px-4 py-3 tabular-nums">{{ r.accession }}</td>
              <td class="px-4 py-3">{{ r.call_no || '—' }}</td>
              <td class="px-4 py-3 font-medium text-slate-800">{{ r.title }}</td>
              <td class="px-4 py-3">{{ r.author || '—' }}</td>
              <td class="px-4 py-3">{{ r.category || '—' }}</td>
              <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ r.borrowings }}</td>
            </tr>
          </tbody>
        </table>
        <table v-stack-table v-else class="min-w-full divide-y divide-slate-100">
          <thead class="bg-slate-50/60"><tr>
            <th :class="th">#</th><th :class="th">Name</th><th :class="th">Category</th><th :class="th">Section</th><th :class="[th, 'text-right']">Visits</th><th :class="[th, 'text-right']">Borrowings</th><th :class="[th, 'text-right']">Total</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100 text-sm text-slate-700">
            <tr v-for="r in frequent" :key="r.rank + r.name" class="hover:bg-indigo-50/40">
              <td class="px-4 py-3 tabular-nums text-slate-400">{{ r.rank }}</td>
              <td class="px-4 py-3 font-medium text-slate-800">{{ r.name || '—' }}</td>
              <td class="px-4 py-3"><AppBadge :color="groupColor[r.group] || 'slate'">{{ r.group_label }}</AppBadge></td>
              <td class="px-4 py-3">{{ r.section || '—' }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ r.visits }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ r.borrowings }}</td>
              <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ r.total }}</td>
            </tr>
          </tbody>
        </table>
        <EmptyState v-if="(tab === 'borrowed' ? mostBorrowed : frequent).length === 0" title="No records for this period" />
      </div>
    </div>
  </AdminLayout>
</template>
