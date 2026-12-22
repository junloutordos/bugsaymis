<script setup>
import { ref, computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import { router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import AppTabs from '@/Components/AppTabs.vue'
import TaskBoard from '@/Components/Committee/TaskBoard.vue'
import StatCard from '@/Components/Committee/StatCard.vue'
import CommitteeHero from '@/Components/Committee/CommitteeHero.vue'
import CommitteeOverviewTab from '@/Components/Committee/CommitteeOverviewTab.vue'
import CommitteeMembersTab from '@/Components/Committee/CommitteeMembersTab.vue'
import CommitteeTimeline from '@/Components/Committee/CommitteeTimeline.vue'
import CommitteeMeetingsTab from '@/Components/Committee/CommitteeMeetingsTab.vue'
import CommitteeDocumentsTab from '@/Components/Committee/CommitteeDocumentsTab.vue'
import CommitteeIssuancesTab from '@/Components/Committee/CommitteeIssuancesTab.vue'
import {
  Squares2X2Icon, ClipboardDocumentListIcon, ClockIcon, StarIcon, UsersIcon,
  CalendarDaysIcon, DocumentTextIcon, DocumentCheckIcon, CheckCircleIcon,
} from '@heroicons/vue/24/outline'
import { ipcrAdjectivalRating } from '@/Composables/ipcrAdjectivalRating'
import { useSubmit } from '@/Composables/useSubmit'
import Swal from 'sweetalert2'
import axios from 'axios'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { roleBadge, roleLabel, relativeDay, formatDate } from '@/Composables/useCommitteeUi'

const { showError } = useErrorHandler()

const props = defineProps({
  committee:      Object,
  members:        Array,
  roster:          { type: Array, default: () => [] },
  canManageRoster: { type: Boolean, default: false },
  availableUsers:  { type: Array, default: () => [] },
  terms:          Array,
  selectedTermId: Number,
  authUser:       Object,
  isChairperson:  Boolean,
  canManage:      Boolean,
  tasks:            { type: Array, default: () => [] },
  boardMembers:     { type: Array, default: () => [] },
  ratingPeriods:    { type: Array, default: () => [] },
  selectedPeriodId: { type: Number, default: null },
  canManageBoard:   { type: Boolean, default: false },
  auditTrail:       { type: Array, default: () => [] },
  defaultSubmissionFrequency: { type: String, default: null },
  can:              { type: Object, default: () => ({}) },
  insights:         { type: Object, default: () => ({}) },
  signing:          { type: Object, default: () => ({ has_pin: false, signature_uri: null }) },
  meetings:         { type: Array, default: () => [] },
  documents:        { type: Array, default: () => [] },
  documentCategories: { type: Object, default: () => ({}) },
  issuances:        { type: Array, default: () => [] },
  issuanceTypes:    { type: Array, default: () => [] },
  issuanceCode:     { type: String, default: null },
  membershipLog:    { type: Array, default: () => [] },
  subCommittees:    { type: Array, default: () => [] },
  recorder:         { type: Object, default: () => ({ enabled: false }) },
})

const VALID_TABS = ['overview', 'members', 'board', 'meetings', 'documents', 'issuances', 'ratings', 'history']
const requestedTab = new URLSearchParams(window.location.search).get('tab')
const activeTab = ref(VALID_TABS.includes(requestedTab) ? requestedTab : 'overview')

const boardTabs = computed(() => {
  const i = props.insights ?? {}
  const overdue = i.tasks?.overdue ?? 0
  const pending = i.issuances?.pending ?? 0
  return [
    { key: 'overview',  label: 'Overview',                  icon: Squares2X2Icon },
    { key: 'members',   label: 'Members',                   icon: UsersIcon, count: props.roster?.length ?? 0 },
    { key: 'board',     label: 'Task Board',                icon: ClipboardDocumentListIcon, count: overdue > 0 ? overdue : undefined, countTone: 'amber' },
    { key: 'meetings',  label: 'Meetings',                  icon: CalendarDaysIcon, count: i.meetings?.scheduled > 0 ? i.meetings.scheduled : undefined, countTone: 'indigo' },
    { key: 'documents', label: 'Documents',                 icon: DocumentTextIcon, count: i.documents > 0 ? i.documents : undefined },
    { key: 'issuances', label: 'Issuances',                 icon: DocumentCheckIcon, count: pending > 0 ? pending : undefined, countTone: 'amber' },
    { key: 'ratings',   label: 'Accomplishments & Ratings', icon: StarIcon },
    { key: 'history',   label: 'History',                   icon: ClockIcon },
  ]
})

const boardPlans = computed(() => (props.members ?? [])
  .flatMap(m => m.items)
  .filter(i => i.success_indicator)
  .map(i => ({ id: i.id, success_indicator: i.success_indicator })))

const { isSubmitting, submit } = useSubmit()

// Statuses before which an IPCR V2 item cannot be rated yet — mirrors
// CommitteeIpcrRatingService::NOT_YET_RATABLE_STATUSES on the backend.
const NOT_YET_RATABLE_STATUSES = ['New Target', 'For Review', 'Returned for Revision']

// ── Stats strip ────────────────────────────────────────────────────────────
const stats = computed(() => {
  const i = props.insights ?? {}
  const t = i.tasks ?? {}
  const m = i.meetings ?? {}
  const iss = i.issuances ?? {}
  return {
    members: i.max_members ? `${i.members} / ${i.max_members}` : String(i.members ?? props.roster.length),
    membersHint: i.vacancies > 0 ? `${i.vacancies} vacanc${i.vacancies === 1 ? 'y' : 'ies'}` : (i.max_members ? 'Full' : null),
    tasks: t.completion_rate !== null && t.completion_rate !== undefined ? `${t.completion_rate}%` : '—',
    tasksHint: t.overdue > 0 ? `${t.overdue} overdue` : (t.total ? `${t.done} of ${t.total} done` : 'No tasks yet'),
    held: m.held ?? 0,
    heldHint: m.attendance_rate !== null && m.attendance_rate !== undefined ? `${m.attendance_rate}% attendance` : null,
    next: m.next ? relativeDay(m.next.scheduled_at) : '—',
    nextHint: m.next ? m.next.title : 'None scheduled',
    released: iss.released ?? 0,
    releasedHint: `${iss.pending ?? 0} pending · ${iss.drafts ?? 0} draft${iss.drafts === 1 ? '' : 's'}`,
  }
})

// ── Term switching ─────────────────────────────────────────────────────────
function switchTerm(termId) {
  router.get(
    route('pm-committees.show', props.committee.id),
    { term_id: termId, tab: activeTab.value },
    { preserveState: false }
  )
}

// ── Rate modal (chairperson / admin only — writes IPCR V2 directly) ───────
const showModal  = ref(false)
const modalEntry = ref(null) // { member, item }

// Row-rater IPCRs may have columns that are not applicable.
const scored = (item, key) => (item.off_columns?.includes(key) ? 'N/A' : item[`${key}_rating`] ?? '—')
const rateForm = ref({
  support_item_id: null,
  remarks: '',
  quality_rating: null,
  efficiency_rating: null,
  timeliness_rating: null,
})

// Evidence for the dialog: the member's own IPCR text/MOV, their board accomplishment posts and linked diary entries.
const evidence = ref(null)
const evidenceLoading = ref(false)

async function loadEvidence(member, item) {
  evidence.value = null
  evidenceLoading.value = true
  try {
    const { data } = await axios.get(route('pm-committees.assignments.evidence', member.assignment_id), { params: { support_item_id: item.id } })
    evidence.value = data
  } catch {
    evidence.value = null
  } finally {
    evidenceLoading.value = false
  }
}

function openRateModal(member, item) {
  modalEntry.value = { member, item }
  rateForm.value = {
    support_item_id: item.id,
    remarks: item.chair_remarks ?? '',
    quality_rating: item.quality_rating,
    efficiency_rating: item.efficiency_rating,
    timeliness_rating: item.timeliness_rating,
  }
  showModal.value = true
  loadEvidence(member, item)
}

function closeModal() { showModal.value = false; modalEntry.value = null; evidence.value = null }

function submitModal() {
  const entry = modalEntry.value
  if (!entry) return

  submit.post(
    route('pm-committees.rate', entry.member.assignment_id),
    rateForm.value,
    {
      onSuccess: () => { closeModal(); Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false }) },
      onError: (err) => showError({ errors: err }),
    }
  )
}

// ── Helpers ────────────────────────────────────────────────────────────────
const adjectival = ipcrAdjectivalRating

const liveAvg = computed(() => {
  const vals = [rateForm.value.quality_rating, rateForm.value.efficiency_rating, rateForm.value.timeliness_rating]
    .filter(v => v !== null && v !== '' && !isNaN(v))
    .map(Number)
  if (!vals.length) return null
  return (vals.reduce((a, b) => a + b, 0) / vals.length).toFixed(2)
})

// The chair rates while targets are approved or the IPCR awaits rating; the server enforces the same window and that
// nobody rates their own seat (member.can_rate).
const RATABLE_STATUSES = ['Targets Approved', 'Submitted for Rating']
function canRateItem(member, item) {
  return member.can_rate && RATABLE_STATUSES.includes(item.ipcr_status)
}
function rateHint(member, item) {
  if (!member.can_rate) return ''
  if (NOT_YET_RATABLE_STATUSES.includes(item.ipcr_status)) return 'Targets not yet approved'
  return 'Already rated by the supervisor'
}

// ── History / timeline ─────────────────────────────────────────────────────
const AUDIT_ACTION_LABELS = {
  created: 'Committee created',
  updated: 'Committee edited',
  committee_member_added: 'Member added',
  committee_member_removed: 'Member removed',
  committee_role_changed: 'Role changed',
  committee_revoked: 'Committee revoked',
  committee_amended: 'Committee amended',
  committee_meeting_scheduled: 'Meeting scheduled',
  committee_document_added: 'Document added',
  committee_issuance_drafted: 'Issuance drafted',
  committee_issuance_submitted: 'Issuance submitted to OCD',
  committee_issuance_approved: 'Issuance approved by OCD',
  committee_issuance_returned: 'Issuance returned by OCD',
  issuance_released: 'Issuance released',
}
function auditLabel(log) { return AUDIT_ACTION_LABELS[log.action] ?? log.action }

function auditTone(action = '') {
  if (/revoked|removed|returned/.test(action)) return 'red'
  if (/approved|released|added|created|drafted|scheduled/.test(action)) return 'green'
  if (/submitted|amended|changed/.test(action)) return 'amber'
  return 'indigo'
}

const membershipItems = computed(() => (props.membershipLog ?? []).map((l) => {
  const who = l.user ?? 'A member'
  let title
  let tone = 'indigo'
  let detail = null
  if (l.action === 'joined') {
    title = `${who} joined as ${roleLabel(l.role)}`
    tone = 'green'
  } else if (l.action === 'left') {
    title = `${who} left the committee`
    tone = 'red'
  } else if (l.action === 'role_changed') {
    title = `${who} role changed from ${roleLabel(l.from_role)} to ${roleLabel(l.role)}`
    tone = 'amber'
  } else if (l.action === 'term_updated') {
    title = `${who} term dates updated`
    detail = l.note || null
  } else {
    title = `${who}: ${l.action}`
  }
  if (l.action !== 'term_updated') detail = l.note || null
  return { id: `m-${l.id}`, title, subtitle: l.by ? `by ${l.by}` : null, at: l.created_at, tone, detail }
}))

const auditItems = computed(() => (props.auditTrail ?? []).map((log) => ({
  id: `a-${log.id}`,
  title: auditLabel(log),
  subtitle: log.user_name ?? null,
  at: log.created_at,
  tone: auditTone(log.action),
  detail: log.new_values && typeof log.new_values === 'object'
    ? Object.entries(log.new_values).map(([k, v]) => `${k}: ${v}`).join(' · ') || null
    : null,
})))

const byTimeDesc = (a, b) => new Date(b.at ?? 0) - new Date(a.at ?? 0)
const historyItems = computed(() => [...membershipItems.value, ...auditItems.value].sort(byTimeDesc))
const recentActivity = computed(() => historyItems.value.slice(0, 5))
</script>

<template>
  <Head :title="`${committee.name} — Committee`" />
  <AdminLayout :title="committee.name">
    <div class="space-y-6">

      <CommitteeHero :committee="committee" :can="can" />

      <!-- Stats strip -->
      <div class="grid grid-cols-2 gap-4 lg:grid-cols-5">
        <StatCard label="Members" :value="stats.members" :hint="stats.membersHint" :icon="UsersIcon" tone="indigo" />
        <StatCard label="Task completion" :value="stats.tasks" :hint="stats.tasksHint" :icon="CheckCircleIcon"
          :tone="insights?.tasks?.overdue > 0 ? 'red' : 'green'" />
        <StatCard label="Meetings held" :value="stats.held" :hint="stats.heldHint" :icon="CalendarDaysIcon" tone="slate" />
        <StatCard label="Next meeting" :value="stats.next" :hint="stats.nextHint" :icon="ClockIcon" tone="indigo" />
        <StatCard label="Issuances released" :value="stats.released" :hint="stats.releasedHint" :icon="DocumentCheckIcon" tone="amber" />
      </div>

      <!-- Term selector -->
      <div class="flex flex-wrap items-center justify-end gap-3">
        <span class="text-sm font-medium text-slate-600">Term:</span>
        <div class="w-64">
          <AppSelect :model-value="selectedTermId" :show-blank="false"
            @update:model-value="v => switchTerm(Number(v))">
            <option v-for="t in terms" :key="t.id" :value="t.id">
              {{ t.label }}{{ t.is_current ? ' (current)' : '' }}
            </option>
          </AppSelect>
        </div>
      </div>

      <AppTabs v-model="activeTab" :tabs="boardTabs">
        <template #tab-overview>
          <CommitteeOverviewTab
            :committee="committee"
            :insights="insights"
            :sub-committees="subCommittees"
            :recent-activity="recentActivity"
            @go-tab="activeTab = $event"
          />
        </template>

        <template #tab-members>
          <CommitteeMembersTab
            :committee="committee"
            :roster="roster"
            :can-manage-roster="canManageRoster"
            :available-users="availableUsers"
            :member-count="insights?.members ?? roster.length"
            :history-items="membershipItems"
          />
        </template>

        <template #tab-board>
          <TaskBoard
            :committee="committee"
            :tasks="tasks"
            :board-members="boardMembers"
            :rating-periods="ratingPeriods"
            :selected-period-id="selectedPeriodId"
            :can-manage-board="canManageBoard"
            :current-user-id="authUser.id"
            :plans="boardPlans"
            :default-submission-frequency="defaultSubmissionFrequency"
          />
        </template>

        <template #tab-meetings>
          <CommitteeMeetingsTab :committee="committee" :meetings="meetings" :roster="roster" :can-manage="can.manage_meetings" :recorder="recorder" />
        </template>

        <template #tab-documents>
          <CommitteeDocumentsTab :committee="committee" :documents="documents" :categories="documentCategories" :can-upload="can.upload_documents" :can-delete-any="can.delete_documents_any" :current-user-id="authUser.id" />
        </template>

        <template #tab-issuances>
          <CommitteeIssuancesTab :committee="committee" :issuances="issuances" :types="issuanceTypes" :issuance-code="issuanceCode" :can-draft="can.draft_issuance" :can-sign="can.sign_issuance" :can-manage-types="can.manage_types" :has-pin="signing?.has_pin ?? false" :signature-uri="signing?.signature_uri ?? null" />
        </template>

        <template #tab-ratings>
          <AppCard :padded="false" class="rounded-xl ring-1 ring-slate-200/70 shadow-sm">
            <AppTable :is-empty="!members?.length">
              <template #head>
                <tr>
                  <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Member</th>
                  <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Role</th>
                  <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider max-w-xs">Accomplishment / MOV</th>
                  <th class="px-3 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider w-10">Q</th>
                  <th class="px-3 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider w-10">E</th>
                  <th class="px-3 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider w-10">T</th>
                  <th class="px-3 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider w-14">Avg</th>
                  <th class="px-3 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider w-40">Action</th>
                </tr>
              </template>

              <template v-for="member in members" :key="member.assignment_id">
                <tr v-if="!member.items.length" class="hover:bg-indigo-50/40">
                  <td class="px-4 py-3">
                    <p class="font-medium text-slate-800">{{ member.user_name }}</p>
                    <p v-if="member.user_position" class="text-xs text-slate-400">{{ member.user_position }}</p>
                  </td>
                  <td class="px-4 py-3"><AppBadge :color="roleBadge(member.role)">{{ roleLabel(member.role) }}</AppBadge></td>
                  <td class="px-4 py-3 text-xs text-slate-400 italic" colspan="6">No IPCR V2 targets generated yet for this rating period.</td>
                </tr>
                <tr v-for="item in member.items" :key="item.id" class="hover:bg-indigo-50/40">
                  <td class="px-4 py-3">
                    <p class="font-medium text-slate-800">{{ member.user_name }}</p>
                    <p v-if="member.user_position" class="text-xs text-slate-400">{{ member.user_position }}</p>
                  </td>
                  <td class="px-4 py-3"><AppBadge :color="roleBadge(member.role)">{{ roleLabel(member.role) }}</AppBadge></td>
                  <td class="px-4 py-3 max-w-xs">
                    <p class="text-slate-700 text-xs truncate">{{ item.actual_accomplishment || '—' }}</p>
                    <a v-if="item.mov_link" :href="item.mov_link" target="_blank"
                      class="text-indigo-600 text-xs hover:underline">MOV Link ↗</a>
                    <p v-if="item.chair_remarks" class="mt-1 text-[11px] italic text-slate-500">Chair: {{ item.chair_remarks }}</p>
                  </td>
                  <td class="px-3 py-3 text-center text-sm text-slate-700">{{ scored(item, 'quality') }}</td>
                  <td class="px-3 py-3 text-center text-sm text-slate-700">{{ scored(item, 'efficiency') }}</td>
                  <td class="px-3 py-3 text-center text-sm text-slate-700">{{ scored(item, 'timeliness') }}</td>
                  <td class="px-3 py-3 text-center text-sm font-semibold text-slate-800">{{ item.row_average ?? '—' }}</td>
                  <td class="px-3 py-3 text-center">
                    <AppButton v-if="canRateItem(member, item)" size="sm" @click="openRateModal(member, item)">Rate</AppButton>
                    <span v-else-if="rateHint(member, item)" class="text-xs text-slate-400 italic">{{ rateHint(member, item) }}</span>
                  </td>
                </tr>
              </template>

              <template #mobileCard>
                <template v-for="member in members" :key="member.assignment_id">
                  <div v-for="item in (member.items.length ? member.items : [null])" :key="item?.id ?? 'none'" class="p-4 space-y-2">
                    <div class="flex items-start justify-between gap-2">
                      <div>
                        <p class="font-medium text-slate-800">{{ member.user_name }}</p>
                        <p v-if="member.user_position" class="text-xs text-slate-400">{{ member.user_position }}</p>
                      </div>
                      <AppBadge :color="roleBadge(member.role)">{{ roleLabel(member.role) }}</AppBadge>
                    </div>
                    <template v-if="item">
                      <p class="text-xs text-slate-700">{{ item.actual_accomplishment || '—' }}</p>
                      <a v-if="item.mov_link" :href="item.mov_link" target="_blank"
                        class="text-indigo-600 text-xs hover:underline">MOV Link ↗</a>
                      <div class="flex justify-between text-xs text-slate-500">
                        <span>Q {{ scored(item, 'quality') }} · E {{ scored(item, 'efficiency') }} · T {{ scored(item, 'timeliness') }}</span>
                        <span class="font-semibold text-slate-800">Avg {{ item.row_average ?? '—' }}</span>
                      </div>
                      <div class="pt-1">
                        <AppButton v-if="canRateItem(member, item)" size="sm" @click="openRateModal(member, item)">Rate</AppButton>
                        <span v-else-if="rateHint(member, item)" class="text-xs text-slate-400 italic">{{ rateHint(member, item) }}</span>
                      </div>
                    </template>
                    <p v-else class="text-xs text-slate-400 italic">No IPCR V2 targets generated yet for this rating period.</p>
                  </div>
                </template>
              </template>

              <template #empty>
                <EmptyState title="No active members for this committee this term." />
              </template>
            </AppTable>
          </AppCard>
        </template>

        <template #tab-history>
          <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <CommitteeTimeline :items="historyItems" empty-text="No history recorded for this committee yet." />
          </section>
        </template>
      </AppTabs>
    </div>

    <!-- Rate Modal -->
    <AppModal :show="showModal"
      :title="'Rate Member — ' + (modalEntry?.member?.user_name ?? '')"
      :subtitle="committee.name" size="lg" @close="closeModal">
      <form @submit.prevent="submitModal" class="space-y-4">
        <!-- What the member reported (read-only: the chair never edits the member's own text) -->
        <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3 space-y-2">
          <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Member's report on the IPCR</p>
          <p v-if="evidenceLoading" class="text-xs text-slate-400">Loading evidence…</p>
          <template v-else-if="evidence?.item">
            <p v-if="evidence.item.success_indicator" class="text-xs text-slate-500">{{ evidence.item.success_indicator }}</p>
            <p class="text-sm text-slate-800 whitespace-pre-wrap">{{ evidence.item.actual_accomplishment || 'The member has not written an accomplishment yet.' }}</p>
            <a v-if="evidence.item.mov_link" :href="evidence.item.mov_link" target="_blank" rel="noopener" class="text-xs text-indigo-600 hover:underline">MOV link ↗</a>
          </template>
          <p v-else class="text-xs text-slate-400">No details available.</p>
        </div>

        <div v-if="evidence && (evidence.board_updates?.length || evidence.diary?.length)" class="space-y-3">
          <div v-if="evidence.board_updates?.length">
            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 mb-1">Committee board accomplishments this period ({{ evidence.board_updates.length }})</p>
            <ul class="max-h-36 overflow-y-auto divide-y divide-slate-100 rounded-lg ring-1 ring-slate-200/70">
              <li v-for="u in evidence.board_updates" :key="u.id" class="px-3 py-2 text-xs">
                <p class="text-slate-500">{{ formatDate(u.at) }} · {{ u.task }}</p>
                <p class="text-slate-800 whitespace-pre-wrap">{{ u.body }}</p>
                <a v-if="u.mov_link" :href="u.mov_link" target="_blank" rel="noopener" class="text-indigo-600 hover:underline">MOV ↗</a>
              </li>
            </ul>
          </div>
          <div v-if="evidence.diary?.length">
            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 mb-1">Diary entries linked to this item ({{ evidence.diary.length }})</p>
            <ul class="max-h-36 overflow-y-auto divide-y divide-slate-100 rounded-lg ring-1 ring-slate-200/70">
              <li v-for="d in evidence.diary" :key="d.id" class="px-3 py-2 text-xs">
                <p class="text-slate-500">{{ formatDate(d.date) }}</p>
                <p class="text-slate-800 whitespace-pre-wrap">{{ d.description }}</p>
                <a v-for="(pr, i) in d.proofs" :key="i" :href="pr.url" target="_blank" rel="noopener" class="mr-2 text-indigo-600 hover:underline">{{ pr.name || 'Proof' }} ↗</a>
              </li>
            </ul>
          </div>
        </div>

        <AppTextarea v-model="rateForm.remarks" label="Chair's remarks (optional)" :rows="2" placeholder="Your comment on this member's work — shown to the member and their supervisor." />

        <div class="text-xs text-slate-500 bg-slate-50 rounded-lg p-3">
          <p class="font-semibold text-slate-700 mb-1">Rating Scale:</p>
          <p>5 — Outstanding &nbsp; 4 — Very Satisfactory &nbsp; 3 — Satisfactory &nbsp; 2 — Unsatisfactory &nbsp; 1 — Poor</p>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <AppInput v-model.number="rateForm.quality_rating" type="number" min="1" max="5" label="Quality (1–5)" />
          <AppInput v-model.number="rateForm.efficiency_rating" type="number" min="1" max="5" label="Efficiency (1–5)" />
          <AppInput v-model.number="rateForm.timeliness_rating" type="number" min="1" max="5" label="Timeliness (1–5)" />
        </div>
        <div class="text-sm text-slate-700">
          Live Average: <strong class="text-indigo-700">{{ liveAvg ?? '—' }}</strong>
          <span v-if="liveAvg" class="ml-2 text-slate-500">— {{ adjectival(liveAvg) }}</span>
        </div>

        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <AppButton type="button" variant="secondary" @click="closeModal">Cancel</AppButton>
          <AppButton type="submit" :loading="isSubmitting" :disabled="isSubmitting">{{ isSubmitting ? 'Saving…' : 'Save' }}</AppButton>
        </div>
      </form>
    </AppModal>

  </AdminLayout>
</template>
