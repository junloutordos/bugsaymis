<script setup>
import { Head, router } from "@inertiajs/vue3"
import { ref, computed } from "vue"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppCard from "@/Components/AppCard.vue"
import AppButton from "@/Components/AppButton.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({ records: Array, offices: { type: Array, default: () => [] } })

const search = ref("")
const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.records
  return props.records.filter((r) =>
    [r.user?.formatted_name, r.period?.label, r.status].some((v) => v?.toLowerCase().includes(q))
  )
})
const subtitle = computed(() => props.offices.map((o) => o.name).join(", ") || "Your unit")
</script>

<template>
  <Head title="My Unit" />
  <AdminLayout title="My Unit">
    <AppPageHeader title="My Unit" :subtitle="`IPCR V2 — ${subtitle}`" />
    <AppCard>
      <div class="px-4 pt-4">
        <input
          v-model="search"
          type="text"
          placeholder="Search employee, period or status..."
          class="app-input sm:max-w-sm"
        />
      </div>
      <div class="overflow-x-auto">
        <table v-stack-table class="w-full">
          <thead>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Employee</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Period</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="record in filtered" :key="record.id">
              <td class="px-4 py-3 text-sm">{{ record.user?.formatted_name }}</td>
              <td class="px-4 py-3 text-sm">{{ record.period?.label }}</td>
              <td class="px-4 py-3"><span class="text-xs px-2 py-1 rounded-full" :class="ipcrStatusClass(record.status)">{{ record.status }}</span></td>
              <td class="px-4 py-3 text-right">
                <AppActionCell>
                  <AppIconButton intent="view" @click="router.get(route('my-unit-ipcr-v2.show', record.id))" />
                </AppActionCell>
              </td>
            </tr>
            <tr v-if="!filtered.length">
              <td class="px-4 py-3 text-sm text-slate-500" colspan="4">No IPCRs available for your unit yet.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </AppCard>
  </AdminLayout>
</template>
