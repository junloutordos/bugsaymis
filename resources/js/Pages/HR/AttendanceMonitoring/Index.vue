<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  roster: { type: Array, default: () => [] },
  summary: { type: Object, default: () => ({}) },
  date: String,
  lens: Object,
  divisions: { type: Array, default: () => [] },
  canViewDtr: Boolean,
})

const STATUS_COLORS = {
  present: 'green',
  half_day: 'amber',
  absent: 'red',
  on_leave: 'blue',
  holiday: 'purple',
  wfh: 'indigo',
  on_official_business: 'orange',
  on_study_leave: 'indigo',
  not_yet_recorded: 'slate',
}

const PUNCH_SOURCE_COLORS = {
  biometric: 'green',
  online_punch: 'orange',
  wfh: 'red',
  manual: 'slate',
}

function statusColor(status) {
  return STATUS_COLORS[status] ?? 'slate'
}

function statusLabel(status) {
  return status.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
}

function punchColor(source) {
  return PUNCH_SOURCE_COLORS[source] ?? 'slate'
}

const selectedDate = ref(props.date)
const selectedDivisionId = ref(props.lens.divisionId ?? '')

function applyFilters() {
  router.get(route('hr.attendance-monitoring.index'), {
    date: selectedDate.value,
    division_id: selectedDivisionId.value || undefined,
  }, { preserveState: true, preserveScroll: true })
}

// ── Search (client-side, instant — name or badge ID) ────────────────────
const search = ref('')

const filteredRoster = computed(() => {
  const term = search.value.trim().toLowerCase()
  if (!term) return props.roster
  return props.roster.filter((row) =>
    row.name.toLowerCase().includes(term)
    || (row.badge_id ?? '').toLowerCase().includes(term)
  )
})

// ── Local pagination (project convention) ───────────────────────────────
const PER_PAGE = ref(15)
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(filteredRoster.value.length / PER_PAGE.value)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE.value
  return filteredRoster.value.slice(start, start + PER_PAGE.value)
})

watch(search, () => { currentPage.value = 1 })

// ── Live updates ─────────────────────────────────────────────────────────
// A punch event only tells us a user/time — not the freshly computed
// attendance_status — so we reload the two server-computed props instead
// of trying to duplicate DTRService's status logic in the browser.
// Debounced because a device backlog replay can fire many punch events in
// a burst.
let reloadTimer = null

function scheduleReload() {
  if (reloadTimer) clearTimeout(reloadTimer)
  reloadTimer = setTimeout(() => {
    router.reload({ only: ['roster', 'summary'], preserveScroll: true, preserveState: true })
  }, 800)
}

function subscribeToLiveUpdates() {
  if (!window.Echo) return
  window.Echo.private('biometric-feed')
    .listen('.biometric.punch.recorded', () => {
      scheduleReload()
    })
}

onMounted(() => {
  subscribeToLiveUpdates()
})

onUnmounted(() => {
  if (reloadTimer) clearTimeout(reloadTimer)
  window.Echo?.leaveChannel('private-biometric-feed')
})

function formatTime(t) {
  if (!t) return null
  return new Date(`2000-01-01T${t}`).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}

function dtrRoute(userId) {
  return route('hr.dtr.show', userId)
}
</script>

<template>
  <Head title="Attendance Monitoring" />
  <AdminLayout title="Attendance Monitoring">
    <div class="space-y-6">
      <AppFilterBar>
        <div>
          <label class="block text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Date</label>
          <input
            v-model="selectedDate"
            type="date"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            @change="applyFilters"
          />
        </div>
        <div v-if="lens.campus">
          <label class="block text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Division</label>
          <select
            v-model="selectedDivisionId"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            @change="applyFilters"
          >
            <option value="">All Divisions</option>
            <option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.division_name }}</option>
          </select>
        </div>
        <div class="flex-1 min-w-[200px]">
          <label class="block text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Search</label>
          <div class="relative">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-slate-400" />
            <input
              v-model="search"
              type="text"
              placeholder="Search by name or badge ID..."
              class="w-full rounded-lg border border-slate-200 bg-white pl-9 pr-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
          </div>
        </div>
      </AppFilterBar>

      <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        <div
          v-for="(count, status) in summary"
          :key="status"
          class="rounded-xl ring-1 ring-slate-200/70 bg-white p-3 shadow-sm"
        >
          <AppBadge :color="statusColor(status)">{{ statusLabel(status) }}</AppBadge>
          <div class="mt-2 text-xl font-semibold text-slate-800">{{ count }}</div>
        </div>
      </div>

      <AppTable :is-empty="displayed.length === 0" :skeleton-cols="6">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Name</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">AM In</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">AM Out</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">PM In</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">PM Out</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Late (min)</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
          </tr>
        </template>

        <tr v-for="row in displayed" :key="row.user_id">
          <td class="px-4 py-3 text-sm">
            <a v-if="canViewDtr" :href="dtrRoute(row.user_id)" class="text-indigo-600 hover:underline">{{ row.name }}</a>
            <span v-else>{{ row.name }}</span>
          </td>
          <td class="px-4 py-3 text-sm">
            <AppBadge v-if="formatTime(row.time_in_am)" :color="punchColor(row.punch_source)">
              {{ formatTime(row.time_in_am) }}<template v-if="row.punch_source === 'manual'"> (Manual)</template>
            </AppBadge>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-4 py-3 text-sm">
            <AppBadge v-if="formatTime(row.time_out_am)" :color="punchColor(row.punch_source)">
              {{ formatTime(row.time_out_am) }}<template v-if="row.punch_source === 'manual'"> (Manual)</template>
            </AppBadge>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-4 py-3 text-sm">
            <AppBadge v-if="formatTime(row.time_in_pm)" :color="punchColor(row.punch_source)">
              {{ formatTime(row.time_in_pm) }}<template v-if="row.punch_source === 'manual'"> (Manual)</template>
            </AppBadge>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-4 py-3 text-sm">
            <AppBadge v-if="formatTime(row.time_out_pm)" :color="punchColor(row.punch_source)">
              {{ formatTime(row.time_out_pm) }}<template v-if="row.punch_source === 'manual'"> (Manual)</template>
            </AppBadge>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-4 py-3 text-sm text-slate-600">{{ row.late_minutes ?? 0 }}</td>
          <td class="px-4 py-3 text-sm">
            <AppBadge :color="statusColor(row.status)">{{ row.status_label }}</AppBadge>
          </td>
        </tr>

        <template #footer>
          <PaginationControl
            :current-page="currentPage"
            :total-pages="totalPages"
            :total="filteredRoster.length"
            @prev="currentPage--"
            @next="currentPage++"
            @page="currentPage = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1"
          />
        </template>
      </AppTable>
    </div>
  </AdminLayout>
</template>
