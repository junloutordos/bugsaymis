<script setup>
import { Head, router } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppCard from "@/Components/AppCard.vue"
import AppButton from "@/Components/AppButton.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

defineProps({ records: Array })
</script>

<template>
  <Head title="My Division — IPCR V2" />
  <AdminLayout title="My Division — IPCR V2">
    <AppPageHeader title="My Division" subtitle="IPCR V2" />
    <AppCard>
      <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full">
        <thead>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Employee</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Period</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="record in records" :key="record.id">
            <td class="px-4 py-3 text-sm">{{ record.user?.formatted_name }}</td>
            <td class="px-4 py-3 text-sm">{{ record.period?.label }}</td>
            <td class="px-4 py-3"><span class="text-xs px-2 py-1 rounded-full" :class="ipcrStatusClass(record.status)">{{ record.status }}</span></td>
            <td class="px-4 py-3 text-right">
              <AppActionCell>
                <AppIconButton intent="review" @click="router.get(route('division-chief-ipcr-v2.show', record.id))" />
              </AppActionCell>
            </td>
          </tr>
          <tr v-if="!records.length">
            <td class="px-4 py-3 text-sm text-slate-500" colspan="4">No IPCR V2 records in your division yet.</td>
          </tr>
        </tbody>
      </table></div>
    </AppCard>
  </AdminLayout>
</template>
