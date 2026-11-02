<script setup>
import SearchInput from '@/Components/SearchInput.vue'
import { ref, computed, watch } from 'vue'
import { Head, router, usePage, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import IssuanceSettingsModal from './IssuanceSettingsModal.vue'
import {
  PlusIcon, MagnifyingGlassIcon, DocumentTextIcon,
  CheckCircleIcon, ClockIcon, ExclamationTriangleIcon,
  Cog6ToothIcon, UserGroupIcon,
} from '@heroicons/vue/24/outline'

const page = usePage()
const flash = computed(() => page.props.flash ?? {})

const props = defineProps({
  issuances:  Array,
  isAdmin:    Boolean,
  typeLabels: Object,
  filters:    Object,
  myCommittees: { type: Array, default: () => [] },
})

// ── Filters ────────────────────────────────────────────────────────────────
const search      = ref(props.filters?.search ?? '')
const filterType  = ref('')
const filterYear  = ref('')
const activeTab   = ref('all') // all | pending | released | draft | archived | approval
const onlyFailedEmail = ref(false)
const currentPage = ref(1)
const PER_PAGE = ref(15)

watch([filterType, filterYear, activeTab, onlyFailedEmail], () => { currentPage.value = 1 })

// Text search is server-side (searches content_text too) — runs on Enter / Search click
const doSearch = () => {
  currentPage.value = 1
  router.get(
    route('issuances.index'),
    search.value ? { search: search.value } : {},
    { preserveState: true, preserveScroll: true, replace: true }
  )
}

const pendingCount = computed(() =>
  (props.issuances ?? []).filter(i => !i.archived_at && !i.my_acknowledged_at && i.status === 'released').length
)

const awaitingApprovalCount = computed(() =>
  (props.issuances ?? []).filter(i => !i.archived_at && i.status === 'pending_approval').length
)
const failedEmailCount = computed(() =>
  (props.issuances ?? []).filter(i => !i.archived_at && i.email_counts?.failed > 0).length
)
const showCommitteeMenu = ref(false)

// Text search is handled server-side; only type/year/tab filter client-side here
const filtered = computed(() => {
  return (props.issuances ?? []).filter(i => {
    if (activeTab.value === 'archived' && !i.archived_at) return false
    if (activeTab.value !== 'archived' && i.archived_at) return false
    if (activeTab.value === 'pending' && (i.my_acknowledged_at || i.status !== 'released')) return false
    if (activeTab.value === 'released' && i.status !== 'released') return false
    if (activeTab.value === 'draft' && i.status !== 'draft') return false
    if (activeTab.value === 'approval' && i.status !== 'pending_approval') return false
    if (onlyFailedEmail.value && !(i.email_counts?.failed > 0)) return false
    if (filterType.value && i.type !== filterType.value) return false
    if (filterYear.value && !i.control_number.includes(filterYear.value)) return false
    return true
  })
})

const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed  = computed(() => {
  const s = (currentPage.value - 1) * PER_PAGE.value
  return filtered.value.slice(s, s + PER_PAGE.value)
})

// ── Helpers — local badge colour mapping (mirrors useStatusBadge.js categories) ──

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

function statusColor(status) {
  const s = (status ?? '').toString().toLowerCase().trim()
  if (s === 'in progress') return 'orange'
  if (['approved', 'active', 'completed', 'released', 'forwarded', 'published'].includes(s)) return 'green'
  if (['submitted', 'for review', 'under review', 'scheduled'].includes(s)) return 'blue'
  if (['pending', 'pending_approval', 'draft', 'filed', 'queued'].includes(s)) return 'amber'
  if (['rejected', 'declined', 'cancelled', 'returned'].includes(s)) return 'red'
  return 'slate'
}

function statusLabel(status) {
  if (status === 'pending_approval') return 'Pending approval'
  return status
}

function typeColor(type) {
  if (typeof type === 'string' && type.includes('.')) return 'indigo'
  const map = {
    SO:     'indigo',
    TO:     'blue',
    MEMO:   'purple',
    OO:     'blue',
    AO:     'amber',
    CIRC:   'green',
    NOTICE: 'red',
  }
  return map[type] ?? 'slate'
}

const years = computed(() => {
  const y = new Set((props.issuances ?? []).map(i => i.control_number.split('-')[1]).filter(Boolean))
  return [...y].sort().reverse()
})

const showSettings = ref(false)
</script>

<template>
  <Head title="Issuances" />
  <AdminLayout title="Issuances">
    <div class="space-y-6">

      <FlashMessage :success="flash.success" :error="flash.error" />

      <AppPageHeader
        title="Official Issuances"
        :subtitle="isAdmin ? 'Create and manage official issuances released to staff' : 'Official issuances from OCD addressed to you or your office'"
      >
        <template #actions>
          <template v-if="isAdmin">
            <AppIconButton label="Issuance Settings" variant="secondary" @click="showSettings = true">
              <Cog6ToothIcon class="h-4 w-4" />
            </AppIconButton>
            <AppButton as="link" :href="route('issuances.create')">
              <PlusIcon class="h-4 w-4" /> New Issuance
            </AppButton>
          </template>
          <div v-else-if="myCommittees.length" class="relative">
            <AppButton variant="secondary" @click="showCommitteeMenu = !showCommitteeMenu">
              <UserGroupIcon class="h-4 w-4" /> New committee issuance
            </AppButton>
            <div v-if="showCommitteeMenu"
              class="absolute right-0 z-20 mt-1 w-64 rounded-lg border border-slate-200 bg-white py-1 shadow-lg">
              <Link v-for="c in myCommittees" :key="c.id" :href="route('pm-committees.issuances.create', c.id)"
                class="block px-3 py-2 text-sm text-slate-700 hover:bg-indigo-50 hover:text-indigo-700">
                {{ c.name }}
              </Link>
            </div>
          </div>
        </template>
      </AppPageHeader>

      <!-- Tabs -->
      <div class="flex gap-0 border-b border-slate-200 overflow-x-auto">
        <button v-for="tab in isAdmin ? [
          { key:'all',      label:'All' },
          { key:'released', label:'Released' },
          { key:'draft',    label:'Drafts' },
          { key:'archived', label:'Archived' },
        ] : [
          { key:'all',     label:'My Issuances' },
          { key:'pending', label:'For My Acknowledgment' },
          { key:'archived', label:'Archived' },
        ]" :key="tab.key"
          @click="activeTab = tab.key"
          class="px-4 py-2.5 text-sm font-medium whitespace-nowrap transition-colors border-b-2"
          :class="activeTab === tab.key ? 'text-indigo-600 border-indigo-600' : 'text-slate-500 border-transparent hover:text-slate-700'">
          {{ tab.label }}
          <span v-if="tab.key === 'pending' && pendingCount > 0"
            class="ml-1.5 inline-flex h-4 w-4 items-center justify-center rounded-full bg-danger-600 text-[10px] font-bold text-white">
            {{ pendingCount > 9 ? '9+' : pendingCount }}
          </span>
        </button>
      </div>

      <!-- Admin quick filters -->
      <div v-if="isAdmin && (awaitingApprovalCount > 0 || failedEmailCount > 0 || onlyFailedEmail)" class="flex flex-wrap gap-2">
        <button v-if="failedEmailCount > 0 || onlyFailedEmail" type="button" @click="onlyFailedEmail = !onlyFailedEmail"
          class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition-colors"
          :class="onlyFailedEmail
            ? 'border-danger-600 bg-danger-600 text-white'
            : 'border-danger-100 bg-danger-50 text-danger-700 hover:bg-danger-100'">
          <ExclamationTriangleIcon class="h-3.5 w-3.5" /> Has failed emails ({{ failedEmailCount }})
        </button>
        <button v-if="awaitingApprovalCount > 0"  type="button" @click="activeTab = activeTab === 'approval' ? 'all' : 'approval'"
          class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition-colors"
          :class="activeTab === 'approval'
            ? 'border-warning-500 bg-warning-500 text-white'
            : 'border-warning-100 bg-warning-50 text-warning-700 hover:bg-warning-100'">
          <ClockIcon class="h-3.5 w-3.5" /> Awaiting my approval ({{ awaitingApprovalCount }})
        </button>
      </div>

      <!-- Filters -->
      <AppFilterBar>
        <SearchInput v-model="search" class="sm:!max-w-md" placeholder="Search control number, title, issued by…" @search="doSearch" />
        <select v-model="filterType"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="">All Types</option>
          <option v-for="(label, code) in typeLabels" :key="code" :value="code">{{ label }}</option>
        </select>
        <select v-model="filterYear"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="">All Years</option>
          <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
        </select>
      </AppFilterBar>

      <!-- Table -->
      <AppTable :is-empty="displayed.length === 0" :skeleton-cols="isAdmin ? 9 : 7">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Control No.</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Title</th>
            <th class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Type</th>
            <th class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Issued By</th>
            <th class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
            <th v-if="isAdmin" class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Email</th>
            <th v-if="isAdmin" class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Ack.</th>
            <th class="px-3 py-3"></th>
          </tr>
        </template>

        <tr v-for="i in displayed" :key="i.id"
          class="cursor-pointer"
          :class="isAdmin && i.status === 'pending_approval' ? 'bg-warning-50/60 hover:bg-warning-50' : 'hover:bg-indigo-50/40'"
          @click="router.visit(route('issuances.show', i.id))">
          <td class="px-4 py-3">
            <span class="font-mono text-xs font-bold text-indigo-700">{{ i.control_number }}</span>
          </td>
          <td class="px-4 py-3 max-w-[200px]">
            <p class="text-sm font-medium text-slate-800 truncate">{{ i.title }}</p>
            <span v-if="i.committee" class="mt-0.5 inline-flex items-center gap-1 rounded-full bg-indigo-50 px-1.5 py-0.5 text-[10px] font-medium text-indigo-700">
              <UserGroupIcon class="h-3 w-3" /> {{ i.committee.name }}
            </span>
            <p v-if="i.status === 'draft' && i.return_reason" class="mt-0.5 text-[11px] text-danger-600 truncate" :title="i.return_reason">Returned: {{ i.return_reason }}</p>
            <p v-if="i.supplements_count" class="mt-0.5 text-[11px] font-medium text-indigo-600">{{ i.supplements_count }} related document(s)</p>
          </td>
          <td class="hidden md:table-cell px-4 py-3">
            <AppBadge :color="typeColor(i.type)">{{ i.type }}</AppBadge>
          </td>
          <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-600">{{ i.creator?.name ?? '—' }}</td>
          <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-500">{{ fmtDate(i.released_at ?? i.created_at) }}</td>
          <td class="px-4 py-3">
            <AppBadge :key="i.status" :color="statusColor(i.status)" class="capitalize">{{ statusLabel(i.status) }}</AppBadge>
            <AppBadge v-if="i.archived_at" color="slate" class="ml-1">Archived</AppBadge>
          </td>
          <td v-if="isAdmin" class="hidden md:table-cell px-4 py-3 text-xs"
            :title="i.email_counts ? `${i.email_counts.sent} sent · ${i.email_counts.failed} failed · ${i.email_counts.pending} pending · ${i.email_counts.skipped} no email` : ''">
            <span v-if="i.status !== 'released' || !i.email_counts" class="text-slate-400">—</span>
            <span v-else class="inline-flex items-center gap-1.5 font-medium">
              <span v-if="i.email_counts.sent" class="text-success-700">✓ {{ i.email_counts.sent }}</span>
              <span v-if="i.email_counts.failed" class="text-danger-600">✕ {{ i.email_counts.failed }}</span>
              <span v-if="i.email_counts.pending" class="text-warning-700">… {{ i.email_counts.pending }}</span>
              <span v-if="!i.email_counts.sent && !i.email_counts.failed && !i.email_counts.pending" class="text-slate-400">—</span>
            </span>
          </td>
          <td v-if="isAdmin" class="hidden md:table-cell px-4 py-3 text-xs text-slate-500">
            {{ i.acknowledged_count }}/{{ i.recipients_count }}
          </td>
          <td class="px-3 py-3 text-right">
            <!-- Unread indicator for staff -->
            <span v-if="!isAdmin && !i.my_acknowledged_at && i.status === 'released'"
              class="inline-block w-2 h-2 rounded-full bg-danger-600 mr-1"></span>
            <span class="text-indigo-600 text-xs font-medium">View →</span>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="i in displayed" :key="i.id" class="p-4 space-y-2" @click="router.visit(route('issuances.show', i.id))">
            <div class="flex items-start justify-between gap-2">
              <div>
                <p class="font-mono text-xs font-bold text-indigo-700">{{ i.control_number }}</p>
                <p class="text-sm font-medium text-slate-800">{{ i.title }}</p>
                <span v-if="i.committee" class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-1.5 py-0.5 text-[10px] font-medium text-indigo-700">
                  <UserGroupIcon class="h-3 w-3" /> {{ i.committee.name }}
                </span>
                <p v-if="i.supplements_count" class="text-[11px] font-medium text-indigo-600">{{ i.supplements_count }} related document(s)</p>
              </div>
              <AppBadge :key="i.status" :color="statusColor(i.status)" class="capitalize">{{ statusLabel(i.status) }}</AppBadge>
              <AppBadge v-if="i.archived_at" color="slate">Archived</AppBadge>
            </div>
            <div class="flex items-center gap-2">
              <AppBadge :color="typeColor(i.type)">{{ i.type }}</AppBadge>
              <span class="text-xs text-slate-500">{{ fmtDate(i.released_at ?? i.created_at) }}</span>
            </div>
            <div class="flex items-center justify-between pt-1">
              <span class="text-xs text-slate-500">{{ i.creator?.name ?? '—' }}</span>
              <span class="text-indigo-600 text-xs font-medium">View →</span>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState
            title="No issuances found"
            :subtitle="activeTab === 'pending' ? 'No unacknowledged issuances for you.' : 'Try adjusting your filters.'" />
        </template>

        <template #footer>
          <PaginationControl
            :current-page="currentPage" :total-pages="totalPages" :total="filtered.length"
            @prev="currentPage--" @next="currentPage++" @page="currentPage = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1" />
        </template>
      </AppTable>

      <IssuanceSettingsModal :show="showSettings" @close="showSettings = false" />
    </div>
  </AdminLayout>
</template>
