<template>
  <Head title="My Committees" />
  <AdminLayout title="My Committees">
    <div class="space-y-6">
      <AppPageHeader
        title="My Committees"
        :subtitle="currentTerm?.label
          ? `Your committee seats, tasks and meetings — ${currentTerm.label}.`
          : 'Your committee seats, tasks and meetings.'" />

      <!-- Stats strip -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <StatCard label="Active seats" :value="stats.active_seats ?? 0" :icon="UserGroupIcon" tone="indigo" />
        <StatCard label="Chair seats" :value="stats.chair_seats ?? 0" :icon="StarIcon" tone="amber" />
        <StatCard label="Open tasks" :value="stats.open_tasks ?? 0"
          :hint="(stats.overdue_tasks ?? 0) > 0 ? `${stats.overdue_tasks} overdue` : 'None overdue'"
          :icon="ClipboardDocumentListIcon" :tone="(stats.overdue_tasks ?? 0) > 0 ? 'red' : 'green'" />
        <StatCard label="Total load" :value="stats.total_load ?? 0" hint="Units this term" :icon="ScaleIcon" tone="slate" />
        <StatCard label="Upcoming meetings" :value="stats.upcoming_meetings ?? 0" :icon="CalendarDaysIcon" tone="indigo" />
      </div>

      <AppTabs v-model="tab" :tabs="tabs">
        <!-- ── Current ───────────────────────────────────────────────── -->
        <template #tab-current>
          <div class="space-y-4">
            <AppFilterBar>
              <AppInput v-model="search" placeholder="Search my committees..." class="w-full sm:w-72" />
              <span class="text-xs text-slate-500 sm:ml-auto">{{ filteredCurrent.length }} {{ filteredCurrent.length === 1 ? 'committee' : 'committees' }}</span>
            </AppFilterBar>

            <div v-if="filteredCurrent.length" class="grid grid-cols-1 gap-4 lg:grid-cols-2 2xl:grid-cols-3">
              <div v-for="c in filteredCurrent" :key="c.committee_id"
                :class="['flex flex-col rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70 transition-shadow hover:shadow-md',
                  c.is_revoked ? 'opacity-60' : '']">
                <div class="flex-1 space-y-3 p-5">
                  <!-- Title -->
                  <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                      <p v-if="c.parent_name" class="text-xs font-medium text-indigo-500">Sub-committee of {{ c.parent_name }}</p>
                      <Link :href="route('pm-committees.show', c.committee_id)"
                        class="block font-heading text-base font-semibold text-slate-900 hover:text-indigo-600">{{ c.name }}</Link>
                      <p v-if="c.head_name" class="mt-0.5 text-xs text-slate-500">Chair: {{ c.head_name }}</p>
                    </div>
                    <AppBadge :color="roleBadge(c.role)" class="shrink-0">
                      <StarIcon v-if="c.is_chair" class="h-3 w-3" />
                      {{ roleLabel(c.role) }}
                    </AppBadge>
                  </div>

                  <!-- Badges -->
                  <div class="flex flex-wrap items-center gap-1.5">
                    <AppBadge v-if="c.is_revoked" color="red">Revoked</AppBadge>
                    <AppBadge :color="scopeBadge(c.scope_type)">{{ scopeLabel(c.scope_type) }}</AppBadge>
                    <AppBadge color="slate">{{ c.load_units }} unit(s)</AppBadge>
                    <AppBadge v-if="c.scope_type === 'seasonal' && c.season_ends_at" color="slate">Ends {{ formatDate(c.season_ends_at) }}</AppBadge>
                    <template v-if="c.term_ends_at">
                      <AppBadge v-if="expiringSoon(c.term_ends_at)" color="amber">
                        <ExclamationTriangleIcon class="h-3 w-3" /> Term ends {{ formatDate(c.term_ends_at) }}
                      </AppBadge>
                      <AppBadge v-else color="slate">Term ends {{ formatDate(c.term_ends_at) }}</AppBadge>
                    </template>
                  </div>

                  <!-- Mini stats -->
                  <div class="grid grid-cols-1 gap-2 rounded-lg bg-slate-50 p-3 text-sm sm:grid-cols-2">
                    <div>
                      <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Open tasks</p>
                      <p class="mt-0.5 flex items-center gap-2">
                        <span class="font-heading text-lg font-semibold tabular-nums text-slate-900">{{ c.open_tasks ?? 0 }}</span>
                        <span v-if="c.overdue_tasks > 0" class="rounded-full bg-danger-50 px-2 py-0.5 text-[11px] font-semibold text-danger-600">{{ c.overdue_tasks }} overdue</span>
                      </p>
                      <p v-if="c.next_due" class="mt-1 truncate text-xs text-slate-500" :title="c.next_due.title">
                        Next due: {{ c.next_due.title }} · {{ formatDate(c.next_due.due_date) }}
                      </p>
                      <p v-else class="mt-1 text-xs text-slate-400">No upcoming deadlines</p>
                    </div>
                    <div>
                      <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Next meeting</p>
                      <template v-if="c.next_meeting">
                        <p class="mt-0.5 truncate text-sm font-medium text-slate-800" :title="c.next_meeting.title">{{ c.next_meeting.title }}</p>
                        <p class="text-xs text-slate-500">{{ formatDateTime(c.next_meeting.scheduled_at) }} · {{ relativeDay(c.next_meeting.scheduled_at) }}</p>
                      </template>
                      <p v-else class="mt-0.5 text-xs text-slate-400">None scheduled</p>
                    </div>
                  </div>
                </div>

                <!-- Footer -->
                <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-5 py-3">
                  <AppButton as="link" size="sm" :href="route('pm-committees.show', c.committee_id)">
                    Open committee <ArrowRightIcon class="h-4 w-4" />
                  </AppButton>
                  <AppButton as="link" size="sm" variant="secondary" :href="route('pm-committees.show', { committee: c.committee_id, tab: 'meetings' })">
                    <CalendarDaysIcon class="h-4 w-4" /> Meetings
                  </AppButton>
                  <AppButton v-if="c.can_issue && !c.is_revoked" as="link" size="sm" variant="ghost" :href="route('pm-committees.issuances.create', c.committee_id)">
                    <DocumentPlusIcon class="h-4 w-4" /> New issuance
                  </AppButton>
                </div>
              </div>
            </div>

            <div v-else class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
              <EmptyState
                :title="current.length ? 'No committees match your search' : 'You don\'t hold a committee seat yet.'"
                :subtitle="current.length ? 'Try a different keyword.' : 'When you are assigned to a committee for this term, it will show up here.'"
                :icon="UserGroupIcon" />
            </div>
          </div>
        </template>

        <!-- ── Past terms ────────────────────────────────────────────── -->
        <template #tab-past>
          <AppTable :is-empty="past.length === 0" :skeleton-cols="6">
            <template #head>
              <tr>
                <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">Committee</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">Term</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">Role</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">Load Units</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">Status</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold uppercase tracking-wider text-slate-500">Rating</th>
                <th class="px-4 py-3"></th>
              </tr>
            </template>

            <tr v-for="a in past" :key="a.assignment_id" class="hover:bg-slate-50/50">
              <td class="px-4 py-3">
                <p class="font-medium text-slate-800">{{ a.committee_name }}</p>
                <AppBadge v-if="a.is_revoked" color="red" class="mt-1">Revoked</AppBadge>
              </td>
              <td class="px-4 py-3 text-slate-700">{{ a.term?.label ?? '—' }}</td>
              <td class="px-4 py-3 text-center">
                <AppBadge :color="roleBadge(a.role)">{{ roleLabel(a.role) }}</AppBadge>
              </td>
              <td class="px-4 py-3 text-center font-semibold text-slate-700">{{ a.load_units }}</td>
              <td class="px-4 py-3 text-center">
                <AppBadge :color="statusBadge(a.status)">{{ a.status }}</AppBadge>
              </td>
              <td class="px-4 py-3 text-center">
                <span v-if="hasAverage(a)" class="font-semibold text-slate-800">{{ a.rating_status.row_average }}</span>
                <span v-else-if="a.rating_status?.ipcr_status" class="text-xs italic text-slate-400">{{ a.rating_status.ipcr_status }}</span>
                <span v-else class="text-xs text-slate-400">—</span>
              </td>
              <td class="px-4 py-3 text-right">
                <AppActionCell>
                  <AppIconButton intent="go" v-if="a.committee_id" as="link" :href="route('pm-committees.show', a.committee_id)" />
                </AppActionCell>
              </td>
            </tr>

            <template #mobileCard>
              <div v-for="a in past" :key="a.assignment_id" class="space-y-2 p-4">
                <div class="flex items-start justify-between gap-2">
                  <div>
                    <p class="font-medium text-slate-800">{{ a.committee_name }}</p>
                    <p class="text-xs text-slate-400">{{ a.term?.label ?? '—' }}</p>
                  </div>
                  <AppBadge :color="statusBadge(a.status)">{{ a.status }}</AppBadge>
                </div>
                <div class="flex items-center gap-2">
                  <AppBadge :color="roleBadge(a.role)">{{ roleLabel(a.role) }}</AppBadge>
                  <span class="text-xs text-slate-500">{{ a.load_units }} unit(s)</span>
                  <span v-if="hasAverage(a)" class="text-xs font-semibold text-slate-700">Rating {{ a.rating_status.row_average }}</span>
                </div>
                <div v-if="a.committee_id" class="pt-1">
                  <AppButton as="link" size="sm" :href="route('pm-committees.show', a.committee_id)">View</AppButton>
                </div>
              </div>
            </template>

            <template #empty>
              <EmptyState title="No past committee terms" subtitle="Your earlier committee seats will be listed here." :icon="UserGroupIcon" />
            </template>
          </AppTable>
        </template>
      </AppTabs>
    </div>
  </AdminLayout>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppInput from '@/Components/AppInput.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StatCard from '@/Components/Committee/StatCard.vue'
import {
  roleLabel, roleBadge, scopeLabel, scopeBadge, formatDate, formatDateTime, relativeDay,
} from '@/Composables/useCommitteeUi.js'
import {
  ArrowRightIcon, CalendarDaysIcon, ClipboardDocumentListIcon, DocumentPlusIcon,
  ExclamationTriangleIcon, ScaleIcon, StarIcon, UserGroupIcon,
} from '@heroicons/vue/24/outline'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  current:     { type: Array,  default: () => [] },
  past:        { type: Array,  default: () => [] },
  stats:       { type: Object, default: () => ({}) },
  currentTerm: { type: Object, default: null },
})

const tab = ref('current')
const search = ref('')

const tabs = computed(() => [
  { key: 'current', label: 'Current', icon: UserGroupIcon, count: props.current.filter(c => !c.is_revoked).length, countTone: 'indigo' },
  { key: 'past', label: 'Past terms', count: props.past.length },
])

const filteredCurrent = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.current
  return props.current.filter(c =>
    c.name?.toLowerCase().includes(q) ||
    c.parent_name?.toLowerCase().includes(q) ||
    c.head_name?.toLowerCase().includes(q)
  )
})

// Term ends within the next 30 days (or already passed today).
function expiringSoon(ymd) {
  if (!ymd) return false
  const end = new Date(ymd + 'T23:59:59')
  const diffDays = (end - new Date()) / 86400000
  return diffDays >= 0 && diffDays <= 30
}

function hasAverage(a) {
  const v = a.rating_status?.row_average
  return v !== null && v !== undefined
}

function statusBadge(status) { return { active: 'green', inactive: 'slate' }[status] ?? 'slate' }
</script>
