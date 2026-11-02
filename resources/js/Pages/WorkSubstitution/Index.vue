<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppCard from '@/Components/AppCard.vue'
import AppTabs from '@/Components/AppTabs.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { PlusIcon, PencilSquareIcon, ClipboardDocumentListIcon } from '@heroicons/vue/24/outline'
import { planStatus, fmtDate } from './statusBadge'

const props = defineProps({
  mine:      { type: Array, default: () => [] },
  covering:  { type: Array, default: () => [] },
  toApprove: { type: Array, default: () => [] },
  all:       { type: Array, default: () => [] },
  canFile:   Boolean,
  showAll:   Boolean,
})

const tab = ref(props.toApprove.length ? 'approve' : 'mine')

const tabs = computed(() => [
  { key: 'mine', label: `My Plans (${props.mine.length})` },
  { key: 'covering', label: `Covering for Others (${props.covering.length})` },
  { key: 'approve', label: `To Approve (${props.toApprove.length})` },
  ...(props.showAll ? [{ key: 'all', label: `All Plans (${props.all.length})` }] : []),
])

const rows = computed(() => ({ mine: props.mine, covering: props.covering, approve: props.toApprove, all: props.all })[tab.value] ?? [])
</script>

<template>
  <Head title="Work Substitution Plans" />
  <AdminLayout title="Work Substitution Plans">
    <AppPageHeader title="Work Substitution Plans" subtitle="Arrange cover for classes you will miss while attending meetings or other official functions.">
      <template #actions>
        <AppButton v-if="canFile" as="link" :href="route('work-substitution-plans.create')">
          <PlusIcon class="h-4 w-4" /> New Plan
        </AppButton>
      </template>
    </AppPageHeader>

    <AppTabs v-model="tab" :tabs="tabs">
      <AppCard>
        <EmptyState v-if="!rows.length" title="No plans here yet." :icon="ClipboardDocumentListIcon" />
        <div v-else class="overflow-x-auto">
          <table v-stack-table class="w-full text-sm">
            <thead>
              <tr class="border-b border-slate-100 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th class="px-4 py-3">Plan</th>
                <th class="px-4 py-3">Teacher</th>
                <th class="px-4 py-3">Date(s)</th>
                <th class="px-4 py-3">Classes</th>
                <th class="px-4 py-3">Substitute(s)</th>
                <th class="px-4 py-3">Status</th>
                <th class="px-4 py-3 text-right">Action</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in rows" :key="p.id" class="border-b border-slate-50 hover:bg-slate-50">
                <td class="px-4 py-3">
                  <Link :href="route('work-substitution-plans.show', p.id)" class="font-medium text-indigo-600 hover:underline">#{{ p.id }}</Link>
                  <p class="max-w-xs truncate text-xs text-slate-500">{{ p.reason }}</p>
                </td>
                <td class="px-4 py-3 text-slate-700">{{ p.teacher }}</td>
                <td class="px-4 py-3 whitespace-nowrap text-slate-600">{{ p.dates.map(fmtDate).join(', ') }}</td>
                <td class="px-4 py-3 text-slate-600">{{ p.period_count }}</td>
                <td class="px-4 py-3 text-slate-600">{{ p.substitutes.join(', ') }}</td>
                <td class="px-4 py-3"><AppBadge :color="planStatus(p.status).color">{{ planStatus(p.status).label }}</AppBadge></td>
                <td class="px-4 py-3 text-right whitespace-nowrap">
                  <AppButton v-if="p.can_edit" as="link" size="sm" variant="secondary" :href="route('work-substitution-plans.edit', p.id)"><PencilSquareIcon class="h-4 w-4" /> Edit</AppButton>
                  <AppButton as="link" size="sm" variant="ghost" :href="route('work-substitution-plans.show', p.id)">{{ p.can_edit ? 'Open & submit' : 'Open' }}</AppButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </AppCard>
    </AppTabs>
  </AdminLayout>
</template>
