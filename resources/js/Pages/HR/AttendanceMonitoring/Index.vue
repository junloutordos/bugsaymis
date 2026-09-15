<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'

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
  not_yet_recorded: 'slate',
}

function statusColor(status) {
  return STATUS_COLORS[status] ?? 'slate'
}

function statusLabel(status) {
  return status.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
}

const selectedDate = ref(props.date)
const selectedDivisionId = ref(props.lens.divisionId ?? '')

function applyFilters() {
  router.get(route('hr.attendance-monitoring.index'), {
    date: selectedDate.value,
    division_id: selectedDivisionId.value || undefined,
  }, { preserveState: true, preserveScroll: true })
}

// ── Local pagination (project convention) ───────────────────────────────
const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(props.roster.length / PER_PAGE)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return props.roster.slice(start, start + PER_PAGE)
})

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
  if (!t) return '—'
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
      <div class="flex flex-wrap items-end gap-4">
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
      </div>

      <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        <div
          v-for="(count, status) in summary"
          :key="status"
          class="rounded-lg border border-slate-200 bg-white p-3"
        >
          <AppBadge :color="statusColor(status)">{{ statusLabel(status) }}</AppBadge>
          <div class="mt-2 text-xl font-semibold text-slate-800">{{ count }}</div>
        </div>
      </div>

      <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-200">
          <thead>
            <tr>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Name</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Division</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Office</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">AM</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">PM</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Late (min)</th>
              <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="row in displayed" :key="row.user_id">
              <td class="px-4 py-2 text-sm">
                <a v-if="canViewDtr" :href="dtrRoute(row.user_id)" class="text-indigo-600 hover:underline">{{ row.name }}</a>
                <span v-else>{{ row.name }}</span>
              </td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ row.division ?? '—' }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ row.office ?? '—' }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ formatTime(row.time_in_am) }} – {{ formatTime(row.time_out_am) }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ formatTime(row.time_in_pm) }} – {{ formatTime(row.time_out_pm) }}</td>
              <td class="px-4 py-2 text-sm text-slate-600">{{ row.late_minutes ?? 0 }}</td>
              <td class="px-4 py-2 text-sm">
                <AppBadge :color="statusColor(row.status)">{{ row.status_label }}</AppBadge>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="totalPages > 1" class="flex items-center justify-between text-sm text-slate-600">
        <button
          class="px-3 py-1 rounded-lg border border-slate-200 disabled:opacity-40"
          :disabled="currentPage === 1"
          @click="currentPage--"
        >Previous</button>
        <span>Page {{ currentPage }} of {{ totalPages }}</span>
        <button
          class="px-3 py-1 rounded-lg border border-slate-200 disabled:opacity-40"
          :disabled="currentPage === totalPages"
          @click="currentPage++"
        >Next</button>
      </div>
    </div>
  </AdminLayout>
</template>
