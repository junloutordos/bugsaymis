<script setup>
import { ref } from "vue"
import { Head, router } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppCard from "@/Components/AppCard.vue"
import AppButton from "@/Components/AppButton.vue"
import AppSelect from "@/Components/AppSelect.vue"
import SearchInput from "@/Components/SearchInput.vue"
import EmptyState from "@/Components/EmptyState.vue"
import PaginationControl from "@/Components/PaginationControl.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  records: Object,
  filters: Object,
  periods: { type: Array, default: () => [] },
  statuses: { type: Array, default: () => [] },
})

const search = ref(props.filters.search ?? "")

const go = (patch = {}) => {
  const next = { ...props.filters, search: search.value || null, ...patch }
  Object.keys(next).forEach((k) => (next[k] === null || next[k] === "" || next[k] === undefined) && delete next[k])
  router.get(route("admin-ipcr-v2.index"), next, { preserveState: true, preserveScroll: true, replace: true })
}
</script>

<template>
  <Head title="IPCR Records (All)" />
  <AdminLayout title="IPCR Records (All)">
    <AppPageHeader title="IPCR Records (All)" subtitle="Every employee, every status">
      <template #actions>
        <AppButton variant="secondary" @click="router.get(route('ipcr-v2-monitoring.index'))">Progress monitoring</AppButton>
      </template>
    </AppPageHeader>

    <AppCard :padded="false">
      <div class="flex flex-col lg:flex-row lg:items-end gap-3 p-4 border-b border-slate-100">
        <div class="flex-1 min-w-0">
          <SearchInput v-model="search" placeholder="Search employee…" @search="go({ page: undefined })" />
        </div>
        <AppSelect class="lg:w-56" label="Rating period" placeholder="All periods" :model-value="filters.period_id ?? ''" @update:model-value="go({ period_id: $event || null, page: undefined })">
          <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }}</option>
        </AppSelect>
        <AppSelect class="lg:w-56" label="Status" placeholder="All statuses" :model-value="filters.status ?? ''" @update:model-value="go({ status: $event || null, page: undefined })">
          <option v-for="s in statuses" :key="s" :value="s">{{ s }}</option>
        </AppSelect>
      </div>

      <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full">
        <thead>
          <tr>
            <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Employee</th>
            <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Period</th>
            <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Status</th>
            <th></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="record in records.data" :key="record.id">
            <td class="px-4 py-3 text-sm font-medium text-indigo-900">{{ record.user?.formatted_name }}</td>
            <td class="px-4 py-3 text-sm text-slate-700">{{ record.period?.label }}</td>
            <td class="px-4 py-3"><span class="text-xs px-2 py-1 rounded-full" :class="ipcrStatusClass(record.status)">{{ record.status }}</span></td>
            <td class="px-4 py-3 text-right">
              <AppActionCell>
                <AppIconButton intent="view" @click="router.get(route('admin-ipcr-v2.show', record.id))" />
              </AppActionCell>
            </td>
          </tr>
          <tr v-if="!records.data.length">
            <td colspan="4"><EmptyState title="No IPCR records match" /></td>
          </tr>
        </tbody>
      </table></div>

      <div v-if="records.last_page > 1" class="px-5 py-3 border-t border-slate-100">
        <PaginationControl
          :links="records.links"
          :current-page="records.current_page"
          :total-pages="records.last_page"
          :total="records.total"
          :per-page="records.per_page"
          :from="records.from"
          :to="records.to"
        />
      </div>
    </AppCard>
  </AdminLayout>
</template>
