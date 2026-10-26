<script setup>
import { ref, computed } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { ArrowDownTrayIcon, ArchiveBoxArrowDownIcon, ArrowUturnLeftIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ view: String, q: String, records: Object, counts: Object })

const q = ref(props.q || '')
const selected = ref([])
const th = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap'

const allOnPage = computed({
  get: () => props.records.data.length > 0 && props.records.data.every((r) => selected.value.includes(r.id)),
  set: (v) => { selected.value = v ? props.records.data.map((r) => r.id) : [] },
})

function go(view = props.view) {
  selected.value = []
  router.get(route('library.records.index'), { view, q: q.value || undefined }, { preserveState: true, replace: true })
}
function page(url) { if (url) router.get(url, {}, { preserveState: true }) }

async function archiveBefore() {
  const { value, isConfirmed } = await Swal.fire({
    title: 'Archive closed transactions',
    html: 'Archive every <b>returned</b> transaction up to this return date. Archived records leave Circulation Services but stay here, searchable and exportable.',
    input: 'date',
    inputValue: new Date().toISOString().slice(0, 10),
    inputAttributes: { max: new Date().toISOString().slice(0, 10) },
    showCancelButton: true,
    confirmButtonText: 'Archive',
  })
  if (!isConfirmed || !value) return
  router.post(route('library.records.archive'), { before: value }, { preserveScroll: true })
}
function restore() {
  router.post(route('library.records.restore'), { ids: selected.value }, { preserveScroll: true, onSuccess: () => { selected.value = [] } })
}
const exportUrl = computed(() => route('library.records.export', { view: props.view, q: q.value || undefined }))
</script>

<template>
  <Head title="Records Management" />
  <AdminLayout title="Records Management">
    <div class="space-y-6">
      <AppPageHeader title="Records Management" subtitle="Archive official library transactions and keep the records on file.">
        <template #actions>
          <a :href="exportUrl"><AppButton variant="secondary"><ArrowDownTrayIcon class="h-4 w-4" /> Export Excel</AppButton></a>
          <AppButton v-if="view === 'closed'" @click="archiveBefore"><ArchiveBoxArrowDownIcon class="h-4 w-4" /> Archive returned…</AppButton>
          <AppButton v-else variant="secondary" :disabled="!selected.length" @click="restore"><ArrowUturnLeftIcon class="h-4 w-4" /> Restore ({{ selected.length }})</AppButton>
        </template>
      </AppPageHeader>

      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-sm" role="tablist">
          <button role="tab" :aria-selected="view === 'closed'" class="rounded-md px-3 py-1.5 font-medium" :class="view === 'closed' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'" @click="go('closed')">Ready to archive <span class="ml-1 text-xs text-slate-400">{{ counts.closed }}</span></button>
          <button role="tab" :aria-selected="view === 'archived'" class="rounded-md px-3 py-1.5 font-medium" :class="view === 'archived' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-600'" @click="go('archived')">Archived <span class="ml-1 text-xs text-slate-400">{{ counts.archived }}</span></button>
        </div>
        <div class="relative w-full sm:w-72">
          <MagnifyingGlassIcon class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="q" type="text" placeholder="Search by accession #, title, call #" @keydown.enter="go()"
                 class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
      </div>

      <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <table class="min-w-full divide-y divide-slate-100">
          <thead class="bg-slate-50/60"><tr>
            <th v-if="view === 'archived'" :class="th"><input type="checkbox" v-model="allOnPage" aria-label="Select all" /></th>
            <th :class="th">Accession No.</th><th :class="th">Title</th><th :class="th">Borrower</th><th :class="th">Borrowed</th><th :class="th">Due</th><th :class="th">Returned</th>
            <th v-if="view === 'archived'" :class="th">Archived</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100 text-sm text-slate-700">
            <tr v-for="r in records.data" :key="r.id" class="hover:bg-indigo-50/40">
              <td v-if="view === 'archived'" class="px-4 py-3"><input type="checkbox" :value="r.id" v-model="selected" :aria-label="'Select transaction ' + r.id" /></td>
              <td class="px-4 py-3 tabular-nums">{{ r.collection_id }}</td>
              <td class="px-4 py-3 font-medium text-slate-800">{{ r.collection?.title || '—' }}</td>
              <td class="px-4 py-3">{{ r.borrower_name }} <AppBadge color="slate" class="ml-1">{{ r.borrower_type }}</AppBadge></td>
              <td class="px-4 py-3">{{ r.borrow_date?.slice(0, 10) }}</td>
              <td class="px-4 py-3">{{ r.due_date?.slice(0, 10) }}</td>
              <td class="px-4 py-3">{{ r.return_date?.slice(0, 10) }}</td>
              <td v-if="view === 'archived'" class="px-4 py-3">{{ r.archived_at?.slice(0, 10) }}</td>
            </tr>
          </tbody>
        </table>
        <EmptyState v-if="!records.data.length" :title="view === 'closed' ? 'No returned transactions waiting to be archived' : 'No archived transactions yet'" />
        <div class="border-t border-slate-100 p-3">
          <PaginationControl :current-page="records.current_page" :total-pages="records.last_page" @prev="page(records.prev_page_url)" @next="page(records.next_page_url)" />
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
