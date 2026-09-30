<script setup>
import { ref, computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { MicrophoneIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ meetings: Array })

const query = ref('')
const statusFilter = ref('all')

const STATUS = {
  recording: { label: 'Recording', cls: 'bg-red-50 text-red-700' },
  processing: { label: 'Processing', cls: 'bg-amber-50 text-amber-700' },
  ready: { label: 'Ready', cls: 'bg-emerald-50 text-emerald-700' },
  failed: { label: 'Failed', cls: 'bg-slate-100 text-slate-700' },
}

const filtered = computed(() =>
  props.meetings.filter((m) =>
    (statusFilter.value === 'all' || m.status === statusFilter.value) &&
    m.title.toLowerCase().includes(query.value.trim().toLowerCase())))

const fmtDate = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const fmtTime = (d) => new Date(d).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
const fmtDur = (ms) => {
  const m = Math.max(1, Math.round(ms / 60000))
  return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`
}
</script>

<template>
  <Head title="Meetings" />
  <AdminLayout title="Meetings">
    <div class="mx-auto max-w-5xl space-y-4">
      <div class="flex flex-wrap items-center gap-3">
        <div class="relative min-w-[220px] flex-1">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="query" placeholder="Search meetings…" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
        <select v-model="statusFilter" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="all">All statuses</option>
          <option v-for="(s, k) in STATUS" :key="k" :value="k">{{ s.label }}</option>
        </select>
      </div>

      <div v-if="!filtered.length" class="rounded-2xl border border-dashed border-slate-300 bg-white p-12 text-center">
        <MicrophoneIcon class="mx-auto h-10 w-10 text-slate-300" />
        <p class="mt-3 text-sm font-medium text-slate-700">{{ meetings.length ? 'No meetings match your filters.' : 'No meetings yet.' }}</p>
        <p v-if="!meetings.length" class="mt-1 text-sm text-slate-500">Use the REC button on the right edge of any page, just below the SOS button, to record one.</p>
      </div>

      <ul v-else class="divide-y divide-slate-100 overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <li v-for="m in filtered" :key="m.id">
          <Link :href="route('meetings.show', m.id)" class="flex items-center gap-4 px-5 py-4 hover:bg-slate-50">
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-semibold text-slate-900">{{ m.title }}</p>
              <p class="mt-0.5 text-xs text-slate-500">
                {{ fmtDate(m.started_at) }} · {{ fmtTime(m.started_at) }}
                <template v-if="m.duration_ms"> · {{ fmtDur(m.duration_ms) }}</template>
                · {{ m.participants_count }} participant{{ m.participants_count === 1 ? '' : 's' }}
                <template v-if="!m.is_mine"> · by {{ m.organizer }}</template>
              </p>
            </div>
            <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-medium" :class="STATUS[m.status]?.cls">{{ STATUS[m.status]?.label }}</span>
          </Link>
        </li>
      </ul>
    </div>
  </AdminLayout>
</template>
