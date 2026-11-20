<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SearchInput from '@/Components/SearchInput.vue'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import { PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  correspondences: Object,
  filters:         { type: Object, default: () => ({}) },
  canViewAll:      Boolean,
  canCreate:       Boolean,
})

const search = ref(props.filters.search ?? '')
const status = ref(props.filters.status ?? '')

function applyFilters() {
  router.get(route('correspondences.index'), {
    search: search.value || undefined,
    status: status.value || undefined,
  }, { preserveState: true, replace: true })
}

const trackingColor = (s) => ({
  Pending: 'amber', Returned: 'orange', Withdrawn: 'slate', Released: 'blue',
  'Notification Sent': 'indigo', Accessed: 'green', Acknowledged: 'green', 'Delivery Failed': 'red',
}[s] ?? 'slate')

const typeLabel = (t) => ({ academic: 'Academic', behavioral: 'Behavioral', both: 'Academic & Behavioral' }[t] ?? t)

const fmtDate = (d) => d
  ? new Date(d).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
  : '—'
</script>

<template>
  <Head title="Letters to Parents/Guardians" />
  <AdminLayout title="Letters to Parents/Guardians">
    <div class="space-y-6">

      <AppPageHeader title="Letters to Parents/Guardians"
        :subtitle="canViewAll ? 'Signed letters filed for release to parents and guardians' : 'Your letters filed with the Records Management Unit'">
        <template #actions>
          <AppButton v-if="canCreate" as="link" :href="route('correspondences.create')">
            <PlusIcon class="h-4 w-4" /> New letter
          </AppButton>
        </template>
      </AppPageHeader>

      <AppFilterBar>
        <SearchInput v-model="search" placeholder="Reference, subject or scholar…" @search="applyFilters" />
        <select v-model="status" @change="applyFilters"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="">All statuses</option>
          <option value="pending">Pending</option>
          <option value="returned">Returned</option>
          <option value="released">Released</option>
          <option value="withdrawn">Withdrawn</option>
        </select>
        <template #actions>
          <AppButton size="sm" @click="applyFilters">Apply</AppButton>
        </template>
      </AppFilterBar>

      <AppTable :is-empty="!correspondences.data?.length" :skeleton-cols="7">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Reference</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Scholar</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Subject</th>
            <th v-if="canViewAll" class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Requested by</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Filed</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
            <th class="px-4 py-3"></th>
          </tr>
        </template>

        <tr v-for="c in correspondences.data" :key="c.id" class="hover:bg-indigo-50/40">
          <td class="px-4 py-3 font-medium text-slate-800 whitespace-nowrap">{{ c.reference_no }}</td>
          <td class="px-4 py-3 text-slate-700">
            {{ c.student?.name ?? '—' }}
            <p v-if="c.student?.pisay" class="text-xs text-slate-400">{{ c.student.pisay }}</p>
          </td>
          <td class="px-4 py-3 text-slate-600">
            {{ c.subject }}
            <p class="text-xs text-slate-400">{{ typeLabel(c.type) }}</p>
          </td>
          <td v-if="canViewAll" class="px-4 py-3 text-slate-600 text-xs">{{ c.requester ?? '—' }}</td>
          <td class="px-4 py-3 text-slate-600 text-xs whitespace-nowrap">{{ fmtDate(c.created_at) }}</td>
          <td class="px-4 py-3"><AppBadge :color="trackingColor(c.tracking_status)">{{ c.tracking_status }}</AppBadge></td>
          <td class="px-4 py-3">
            <AppActionCell>
              <AppIconButton intent="view" :href="route('correspondences.show', c.id)" />
            </AppActionCell>
          </td>
        </tr>

        <template #mobileCard>
          <a v-for="c in correspondences.data" :key="c.id" :href="route('correspondences.show', c.id)" class="block p-4 space-y-1.5">
            <div class="flex items-start justify-between gap-2">
              <p class="font-medium text-slate-800">{{ c.reference_no }}</p>
              <AppBadge :color="trackingColor(c.tracking_status)">{{ c.tracking_status }}</AppBadge>
            </div>
            <p class="text-sm text-slate-700">{{ c.student?.name ?? '—' }}</p>
            <p class="text-xs text-slate-500">{{ c.subject }} · {{ typeLabel(c.type) }}</p>
            <p class="text-xs text-slate-400">Filed {{ fmtDate(c.created_at) }}<template v-if="canViewAll"> · {{ c.requester }}</template></p>
          </a>
        </template>

        <template #empty>
          <EmptyState title="No letters yet" description="Letters filed with the Records Management Unit will appear here." />
        </template>

        <template #footer>
          <PaginationControl
            :links="correspondences.links"
            :current-page="correspondences.current_page"
            :total-pages="correspondences.last_page"
            :total="correspondences.total" :per-page="correspondences.per_page" :from="correspondences.from" :to="correspondences.to" :page-sizes="[10, 15, 25, 50, 100]"
          />
        </template>
      </AppTable>

    </div>
  </AdminLayout>
</template>
