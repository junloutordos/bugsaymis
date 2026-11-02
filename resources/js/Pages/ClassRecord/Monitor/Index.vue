<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import {
  UserGroupIcon,
  CheckCircleIcon,
  ExclamationTriangleIcon,
  ClipboardDocumentCheckIcon,
  EyeIcon,
} from '@heroicons/vue/24/outline'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  schoolYear: { type: Object, default: null },
  stats: { type: Object, required: true },
  rows: { type: Array, default: () => [] },
  isCidChief: { type: Boolean, default: false },
  remindersLastRun: { type: String, default: null },
})

const STATUS_LABEL = {
  not_created: 'Not Created',
  draft: 'Draft',
  submitted: 'Submitted',
  checked: 'Checked',
}
const STATUS_COLOR = {
  not_created: 'red',
  draft: 'slate',
  submitted: 'amber',
  checked: 'green',
}

const QUARTER_DOT = {
  draft:           ['bg-slate-100 text-slate-500', 'Draft'],
  awaiting_auh:    ['bg-warning-500 text-white', 'In review (Academic Unit Head)'],
  awaiting_acidaa: ['bg-warning-500 text-white', 'In review (Assistant CID Chief)'],
  awaiting_cid:    ['bg-warning-500 text-white', 'In review (CID Chief)'],
  approved:        ['bg-success-500 text-white', 'Approved and locked'],
  returned:        ['bg-danger-500 text-white', 'Returned for correction'],
  unlock_pending:  ['bg-warning-500 text-white ring-2 ring-warning-200', 'Unlock requested'],
  reopened:        ['bg-indigo-100 text-indigo-700', 'Reopened'],
}
const dotClass = (state) => (QUARTER_DOT[state] ?? QUARTER_DOT.draft)[0]
const CHARACTER_LABEL = { complete: 'complete', in_progress: 'in progress', none: 'not started' }
const CHARACTER_CLASS = {
  complete: 'bg-emerald-100 text-emerald-700',
  in_progress: 'bg-amber-100 text-amber-700',
  none: 'bg-slate-100 text-slate-400',
}
const dotTitle = (q, state) => `Quarter ${q}: ${(QUARTER_DOT[state] ?? QUARTER_DOT.draft)[1]}`

const overdueCount = computed(() => props.rows.filter(r => r.overdue).length)
const strandedCount = computed(() => props.rows.filter(r => r.stranded).length)

// The reminder command runs daily; more than ~36 hours of silence means it has stopped.
const remindersState = computed(() => {
  if (!props.remindersLastRun) return { ok: false, text: 'Approval reminders have not run yet.' }
  const last = new Date(props.remindersLastRun)
  const hours = (Date.now() - last.getTime()) / 36e5
  const when = last.toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
  return hours > 36
    ? { ok: false, text: `Approval reminders last ran ${when} — they may have stopped.` }
    : { ok: true, text: `Approval reminders last ran ${when}.` }
})

const completionPct = computed(() => {
  if (!props.stats.total_assignments) return 0
  return Math.round((props.stats.created / props.stats.total_assignments) * 100)
})

const statusFilter = ref('all')
const search = ref('')

const filtered = computed(() => {
  let rows = props.rows
  if (statusFilter.value === 'overdue') {
    rows = rows.filter(r => r.overdue)
  } else if (statusFilter.value === 'stranded') {
    rows = rows.filter(r => r.stranded)
  } else if (statusFilter.value !== 'all') {
    rows = rows.filter(r => r.status === statusFilter.value)
  }
  const q = search.value.trim().toLowerCase()
  if (q) {
    rows = rows.filter(r =>
      (r.teacher_name ?? '').toLowerCase().includes(q) ||
      (r.subject_name ?? '').toLowerCase().includes(q) ||
      (r.section_label ?? '').toLowerCase().includes(q)
    )
  }
  return rows
})

function viewRecord(row) {
  if (!row.class_record_id) return
  router.visit(route('class-records.page.show', row.class_record_id))
}
</script>

<template>
  <Head title="Class Record Monitoring" />
  <AdminLayout title="Class Record Monitoring">
    <AppPageHeader
      title="Class Record Monitoring"
      :subtitle="schoolYear
        ? `S.Y. ${schoolYear.name} — read-only oversight of every teaching assignment's class record status${isCidChief ? '' : ' for your unit'}`
        : 'No active school year configured.'"
    />

    <div v-if="!schoolYear">
      <EmptyState title="No active school year" subtitle="Set a current school year to see class record coverage." />
    </div>

    <div v-else class="space-y-5">
      <!-- Reminder health + approvals that need attention -->
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <span :class="['rounded-full px-2.5 py-1 font-medium', remindersState.ok ? 'bg-slate-100 text-slate-600' : 'bg-danger-50 text-danger-600']">
          {{ remindersState.text }}
        </span>
        <button v-if="overdueCount" type="button" class="rounded-full bg-danger-50 px-2.5 py-1 font-medium text-danger-600 hover:bg-danger-100" @click="statusFilter = 'overdue'">
          {{ overdueCount }} overdue approval{{ overdueCount === 1 ? '' : 's' }}
        </button>
        <button v-if="strandedCount" type="button" class="rounded-full bg-warning-50 px-2.5 py-1 font-medium text-warning-700 hover:bg-warning-100" @click="statusFilter = 'stranded'">
          {{ strandedCount }} with no one to approve
        </button>
      </div>

      <!-- Stat cards -->
      <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <AppCard class="p-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-xs font-semibold uppercase text-slate-500">Teaching Assignments</p>
              <p class="mt-2 text-3xl font-bold text-slate-900 tabular-nums">{{ stats.total_assignments }}</p>
              <p class="mt-1 text-xs text-slate-500">this school year</p>
            </div>
            <div class="rounded-lg bg-indigo-100 p-2 text-indigo-700"><UserGroupIcon class="h-5 w-5" /></div>
          </div>
        </AppCard>
        <AppCard class="p-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-xs font-semibold uppercase text-slate-500">Created</p>
              <p class="mt-2 text-3xl font-bold text-emerald-600 tabular-nums">{{ stats.created }}</p>
              <p class="mt-1 text-xs text-slate-500">{{ completionPct }}% completion</p>
            </div>
            <div class="rounded-lg bg-emerald-100 p-2 text-emerald-700"><CheckCircleIcon class="h-5 w-5" /></div>
          </div>
        </AppCard>
        <AppCard class="p-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-xs font-semibold uppercase text-slate-500">Not Created Yet</p>
              <p class="mt-2 text-3xl font-bold text-red-600 tabular-nums">{{ stats.missing }}</p>
              <p class="mt-1 text-xs text-slate-500">needs follow-up</p>
            </div>
            <div class="rounded-lg bg-red-100 p-2 text-red-700"><ExclamationTriangleIcon class="h-5 w-5" /></div>
          </div>
        </AppCard>
        <AppCard class="p-4">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-xs font-semibold uppercase text-slate-500">Checked</p>
              <p class="mt-2 text-3xl font-bold text-slate-900 tabular-nums">{{ stats.checked }}</p>
              <p class="mt-1 text-xs text-slate-500">{{ stats.submitted }} submitted · {{ stats.draft }} draft</p>
            </div>
            <div class="rounded-lg bg-indigo-100 p-2 text-indigo-700"><ClipboardDocumentCheckIcon class="h-5 w-5" /></div>
          </div>
        </AppCard>
      </section>

      <!-- Drill-down table -->
      <div class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <div class="flex flex-col gap-3 border-b border-slate-100 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 class="font-heading text-sm font-semibold text-slate-900">Coverage by Teaching Assignment</h2>
          <div class="flex flex-wrap items-center gap-2">
            <input v-model="search" type="text" placeholder="Search teacher, subject, section…"
              class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-56" />
            <select v-model="statusFilter"
              class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              <option value="all">All statuses</option>
              <option value="not_created">Not Created</option>
              <option value="draft">Draft</option>
              <option value="submitted">Submitted</option>
              <option value="checked">Checked</option>
              <option value="overdue">Overdue approvals</option>
              <option value="stranded">No approver available</option>
            </select>
          </div>
        </div>

        <AppTable :is-empty="!filtered.length" :skeleton-cols="6">
          <template #head>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Teacher</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Subject</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Section</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Quarters</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider" title="CIM 4.6 Character Rating completed by the teacher">Character</th>
              <th class="px-4 py-3"></th>
            </tr>
          </template>
          <tr v-for="(r, idx) in filtered" :key="idx" class="hover:bg-slate-50/60">
            <td class="px-4 py-3 font-medium text-slate-700">{{ r.teacher_name ?? '—' }}</td>
            <td class="px-4 py-3 text-slate-600">{{ r.subject_name ?? '—' }}</td>
            <td class="px-4 py-3 text-slate-600">{{ r.section_label ?? '—' }}</td>
            <td class="px-4 py-3">
              <AppBadge :color="STATUS_COLOR[r.status]">{{ STATUS_LABEL[r.status] }}</AppBadge>
              <AppBadge v-if="r.overdue" color="red" class="ml-1">Overdue</AppBadge>
              <AppBadge v-if="r.stranded" color="amber" class="ml-1">No approver</AppBadge>
            </td>
            <td class="px-4 py-3">
              <div v-if="r.quarters" class="flex items-center gap-1">
                <span v-for="q in [1,2,3,4]" :key="q" :title="dotTitle(q, r.quarters[q])"
                  :class="['inline-flex h-5 w-5 items-center justify-center rounded-full text-[9px] font-bold', dotClass(r.quarters[q])]">Q{{ q }}</span>
              </div>
            </td>
            <td class="px-4 py-3">
              <div v-if="r.character" class="flex items-center gap-1">
                <span v-for="q in [1,2,3,4]" :key="q" :title="`Quarter ${q} character rating: ${CHARACTER_LABEL[r.character[q]]}`"
                  :class="['inline-flex h-5 w-5 items-center justify-center rounded-full text-[9px] font-bold', CHARACTER_CLASS[r.character[q]]]">{{ q }}</span>
              </div>
            </td>
            <td class="px-4 py-3 text-right">
              <AppActionCell>
                <AppIconButton intent="view" v-if="r.class_record_id" @click="viewRecord(r)" />
              </AppActionCell>
            </td>
          </tr>
        </AppTable>
      </div>
    </div>
  </AdminLayout>
</template>
