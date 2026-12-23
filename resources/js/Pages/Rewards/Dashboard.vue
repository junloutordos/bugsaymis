<template>
  <AdminLayout title="Rewards & Recognition Dashboard">
    <div class="space-y-6">
      <AppPageHeader hero class="dash-section" style="--stagger: 0" title="Rewards & Recognition (PRAISE)">
        <template #actions>
          <AppButton as="link" :href="route('rewards.nominations.create')">+ Nominate Employee</AppButton>
        </template>
      </AppPageHeader>

      <!-- Stats Grid -->
      <div class="dash-section grid grid-cols-2 gap-4 sm:grid-cols-4 lg:grid-cols-7" style="--stagger: 1">
        <div v-for="(card, i) in statCards" :key="card.label" class="app-card p-4 text-center">
          <p class="text-2xl font-bold tabular-nums" :class="card.color">{{ kpiValues[i] ?? card.value }}</p>
          <p class="mt-1 text-xs text-slate-500">{{ card.label }}</p>
        </div>
      </div>

      <div class="dash-section grid grid-cols-1 gap-6 lg:grid-cols-2" style="--stagger: 2">
        <!-- Nominations by Type -->
        <AppCard title="Nominations by Type" :padded="false">
          <div class="p-5">
            <div v-if="byType.length" class="space-y-2">
              <div v-for="row in byType" :key="row.award_type_id"
                class="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2 text-sm">
                <span class="text-slate-700">{{ row.award_type?.name ?? '—' }}</span>
                <span class="font-semibold text-indigo-700">{{ row.total }}</span>
              </div>
            </div>
            <p v-else class="text-sm text-slate-400">No data yet.</p>
          </div>
        </AppCard>

        <!-- Recent Awards -->
        <AppCard title="Recent Awards" :padded="false">
          <div class="p-5">
            <div v-if="recentAwards.length" class="space-y-2">
              <div v-for="award in recentAwards" :key="award.id"
                class="flex items-start justify-between rounded-lg bg-slate-50 px-3 py-2 text-sm">
                <div>
                  <p class="font-medium text-slate-800">{{ award.nomination?.nominee?.name }}</p>
                  <p class="text-xs text-slate-500">{{ award.nomination?.award_type?.name }}</p>
                </div>
                <div class="text-right">
                  <AppBadge color="green">{{ award.incentive_type.replace('_', ' ') }}</AppBadge>
                  <p class="mt-0.5 text-xs text-slate-400">{{ formatDate(award.award_date) }}</p>
                </div>
              </div>
            </div>
            <p v-else class="text-sm text-slate-400">No awards recorded yet.</p>
          </div>
        </AppCard>
      </div>

      <!-- Quick Links -->
      <div class="dash-section grid grid-cols-2 gap-4 sm:grid-cols-4" style="--stagger: 3">
        <Link v-for="link in quickLinks" :key="link.route" :href="route(link.route)"
          class="app-card flex items-center gap-3 p-4 transition-colors hover:bg-slate-50">
          <span class="text-2xl" aria-hidden="true">{{ link.icon }}</span>
          <span class="text-sm font-medium text-slate-700">{{ link.label }}</span>
        </Link>
      </div>
    </div>
  </AdminLayout>
</template>

<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { useCountUp } from '@/Composables/useCountUp.js'

const props = defineProps({
  stats: Object,
  byType: Array,
  recentAwards: Array,
})

// Whole class names, so Tailwind builds them
const statCards = computed(() => [
  { label: 'Total Nominations', value: props.stats.total_nominations, color: 'text-indigo-600' },
  { label: 'Submitted', value: props.stats.submitted, color: 'text-amber-600' },
  { label: 'Under Evaluation', value: props.stats.under_evaluation, color: 'text-blue-600' },
  { label: 'Evaluated', value: props.stats.evaluated, color: 'text-blue-600' },
  { label: 'Approved', value: props.stats.approved, color: 'text-success-600' },
  { label: 'Rejected', value: props.stats.rejected, color: 'text-red-600' },
  { label: 'Awarded', value: props.stats.awarded, color: 'text-success-600' },
])

const quickLinks = [
  { route: 'rewards.nominations.index', label: 'All Nominations', icon: '📋' },
  { route: 'rewards.evaluations.panel', label: 'Evaluation Panel', icon: '📊' },
  { route: 'rewards.approvals.index', label: 'Approvals', icon: '✅' },
  { route: 'rewards.reports', label: 'Reports', icon: '📈' },
]

const { values: kpiValues } = useCountUp(() => statCards.value.map(card => card.value))

function formatDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}
</script>
