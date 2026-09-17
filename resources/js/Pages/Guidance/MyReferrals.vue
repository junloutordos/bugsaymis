<template>
  <Head title="My Referrals" />
  <AdminLayout title="My Referrals">
    <div class="max-w-5xl mx-auto space-y-5">
      <AppPageHeader
        title="My Referrals"
        subtitle="Track the referrals you've submitted to the Guidance and Counseling Unit."
      />

      <AppTable :is-empty="referrals.length === 0" :skeleton-cols="5">
          <template #head>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Reference No.</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Student</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Category</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Submitted</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Received by GCU</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Status</th>
            </tr>
          </template>

          <tr v-for="r in referrals" :key="r.id" class="hover:bg-indigo-50/40">
            <td class="px-4 py-3 text-sm font-medium text-slate-800 whitespace-nowrap">{{ r.reference_no || '—' }}</td>
            <td class="px-4 py-3 text-sm text-slate-700">{{ r.requestor_name || r.requestor_id || '—' }}</td>
            <td class="px-4 py-3 text-sm text-slate-700">
              <div class="max-w-[16rem] truncate">{{ r.referral_category || '—' }}</div>
            </td>
            <td class="px-4 py-3 text-sm text-slate-700 whitespace-nowrap">{{ formatDate(r.created_at) }}</td>
            <td class="px-4 py-3 text-sm">
              <span v-if="r.received_at" class="text-success-600">
                Received {{ formatDate(r.received_at) }}<span v-if="r.received_by_name"> by {{ r.received_by_name }}</span>
              </span>
              <span v-else class="text-amber-600">Awaiting acknowledgment</span>
            </td>
            <td class="px-4 py-3 text-sm">
              <AppBadge :color="statusBadgeColor(r.status)">{{ r.status }}</AppBadge>
            </td>
          </tr>

          <template #mobileCard>
            <div v-for="r in referrals" :key="r.id" class="p-4 space-y-1.5">
              <div class="flex items-start justify-between gap-2">
                <div>
                  <p class="font-medium text-slate-800">{{ r.reference_no || '—' }}</p>
                  <p class="text-xs text-slate-500">{{ r.requestor_name || r.requestor_id || '—' }}</p>
                </div>
                <AppBadge :color="statusBadgeColor(r.status)">{{ r.status }}</AppBadge>
              </div>
              <p class="text-xs text-slate-500">Submitted {{ formatDate(r.created_at) }}</p>
              <p class="text-xs" :class="r.received_at ? 'text-success-600' : 'text-amber-600'">
                {{ r.received_at ? ('Received ' + formatDate(r.received_at) + (r.received_by_name ? ' by ' + r.received_by_name : '')) : 'Awaiting acknowledgment' }}
              </p>
            </div>
          </template>

          <template #empty>
            <EmptyState title="You haven't submitted any referrals yet." />
          </template>
        </AppTable>
    </div>
  </AdminLayout>
</template>

<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'

defineProps({ referrals: { type: Array, default: () => [] } })

function statusBadgeColor(status) {
  const s = String(status).toLowerCase()
  if (s === 'pending') return 'amber'
  if (['done intervention', 'for monitoring'].includes(s)) return 'green'
  if (s === 'scheduled' || s === 'for follow-up') return 'blue'
  return 'slate'
}

function formatDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}
</script>
