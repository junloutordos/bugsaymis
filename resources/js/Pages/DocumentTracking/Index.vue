<script setup>
import SearchInput from '@/Components/SearchInput.vue'
import { ref, computed, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ProposalWizard from '@/Components/Planning/ProposalWizard.vue'
import { fmtDates } from '@/Composables/planningFormat.js'
import { UserPlusIcon, CheckBadgeIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { userDisplayName } from '@/Utils/userDisplay.js'
import {
  PlusIcon, ArrowUpTrayIcon, Cog6ToothIcon, MagnifyingGlassIcon,
  LockClosedIcon, ExclamationTriangleIcon, CalendarDaysIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  documents:       Object,   // Laravel paginator: { data, current_page, last_page, total }
  filters:         Object,
  counts:          Object,   // { mine, open, completed, closed } for the current scope
  switchMine:      Object,   // { internal, external } documents awaiting me, for the scope switch badges
  stageCounts:     Object,   // external only: { ocd, dispatch, recipient }
  documentTypes:   Array,
  users:           Array,
  canLogExternal:  Boolean,
  canLogPersonal:  Boolean,   // Records only: hand a personal (non-official) item straight to an employee
  canSeeExternal:  Boolean,
  isAdmin:         Boolean,
})

// ── Scope (Internal | External) and status tabs ─────────────────────────────
// The two kinds of documents never share a list: the scope switch decides which register is shown.
const scope = ref(props.filters?.scope ?? 'internal')
const tab   = ref(props.filters?.tab ?? 'open')
const stage = ref(props.filters?.stage ?? '')
const isExternalScope = computed(() => scope.value === 'external')

const scopes = computed(() => [
  { key: 'internal', label: 'Internal' },
  ...(props.canSeeExternal ? [{ key: 'external', label: 'External' }] : []),
])
const tabs = computed(() => [
  { key: 'mine',      label: 'For My Action', count: props.counts?.mine ?? 0, alert: true },
  { key: 'open',      label: isExternalScope.value ? 'Pending' : 'In Progress', count: props.counts?.open ?? 0 },
  { key: 'completed', label: 'Completed', count: props.counts?.completed ?? 0 },
  ...(isExternalScope.value ? [] : [{ key: 'closed', label: 'Closed', count: props.counts?.closed ?? 0, title: 'Rejected or cancelled' }]),
])
const stageChips = computed(() => [
  { key: '',          label: 'All pending' },
  { key: 'ocd',       label: 'With OCD',       count: props.stageCounts?.ocd },
  { key: 'dispatch',  label: 'For dispatch',   count: props.stageCounts?.dispatch },
  { key: 'recipient', label: 'With recipients', count: props.stageCounts?.recipient },
])

function setScope(next) {
  if (next === scope.value) return
  scope.value = next
  tab.value = 'open'
  stage.value = ''
  filterTypeId.value = ''
  dateFrom.value = ''
  dateTo.value = ''
  load()
}
function setTab(next) {
  tab.value = next
  if (next !== 'open') stage.value = ''
  load()
}
function setStage(next) { stage.value = next; load() }

// ── Filters (applied server-side; the list is paginated there) ──────────────
const search          = ref(props.filters?.search ?? '')
const filterTypeId    = ref(props.filters?.type_id ?? '')
const filterPriority  = ref(props.filters?.priority ?? '')
const sortOrder       = ref(props.filters?.sort === 'oldest' ? 'oldest' : 'newest')
const dateFrom        = ref(props.filters?.from ?? '')
const dateTo          = ref(props.filters?.to ?? '')

const displayed   = computed(() => props.documents?.data ?? [])
const currentPage = computed(() => props.documents?.current_page ?? 1)
const totalPages  = computed(() => props.documents?.last_page ?? 1)
const totalDocs   = computed(() => props.documents?.total ?? 0)

// The Type filter only lists types that belong to the scope being viewed.
const emptyTitle = computed(() => {
  const what = isExternalScope.value ? 'external documents' : 'internal documents'
  return { mine: `No ${what} are waiting for your action`, open: `No pending ${what}`, completed: `No completed ${what}`, closed: `No rejected or cancelled ${what}` }[tab.value] ?? 'No documents found'
})

const filterTypes = computed(() => (props.documentTypes ?? []).filter(t => t.applicable_to === scope.value || t.applicable_to === 'both'))

function load(page = 1) {
  router.get(route('document-tracking.index'), {
    scope:    scope.value,
    tab:      tab.value === 'open' ? undefined : tab.value,
    stage:    stage.value || undefined,
    search:   search.value.trim() || undefined,
    type_id:  filterTypeId.value || undefined,
    priority: filterPriority.value || undefined,
    sort:     sortOrder.value === 'oldest' ? 'oldest' : undefined,
    from:     isExternalScope.value ? dateFrom.value || undefined : undefined,
    to:       isExternalScope.value ? dateTo.value || undefined : undefined,
    page:     page > 1 ? page : undefined,
  }, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    only: ['documents', 'filters', 'counts', 'switchMine', 'stageCounts'],
  })
}

watch([filterTypeId, filterPriority, sortOrder, dateFrom, dateTo], () => load())

// ── Status helpers ─────────────────────────────────────────────────────────
// Returns an AppBadge color key (not a raw Tailwind class).
function overallBadge(doc) {
  if (doc.overall_status === 'Completed') return 'green'
  if (doc.overall_status === 'Returned')  return 'red'
  if (doc.has_overdue) return 'red'
  if (doc.has_pending) return 'amber'
  return 'blue'
}
function overallLabel(doc) {
  if (doc.overall_status === 'Completed') return 'Completed'
  if (doc.overall_status === 'Returned')  return 'Returned'
  if (doc.has_overdue) return 'Overdue'
  if (doc.has_pending) return 'Pending Action'
  return doc.overall_status
}
// External documents are described by where they sit in the OCD → Records → recipients flow.
function stageBadge(doc) {
  if (doc.overall_status === 'Completed') return ['green', 'Completed']
  if (doc.overall_status === 'Returned')  return ['red', 'Returned']
  if (doc.stage === 'ocd')       return ['amber', 'With OCD']
  if (doc.stage === 'dispatch')  return ['blue', 'For dispatch']
  if (doc.stage === 'recipient') return ['indigo', `With recipients · ${doc.recipients_done} of ${doc.recipients_total} done`]
  return [overallBadge(doc), overallLabel(doc)]
}
function ageLabel(days) {
  if (days === null || days === undefined) return '—'
  return days === 0 ? 'Today' : `${days} day${days === 1 ? '' : 's'}`
}
function ageClass(days) {
  if (days === null || days === undefined) return 'text-slate-400'
  return days >= 7 ? 'text-red-600 font-medium' : days >= 3 ? 'text-amber-600' : 'text-slate-600'
}
function priorityColor(priority) {
  const map = { Rush: 'red', Urgent: 'amber', Normal: 'slate' }
  return map[priority] ?? 'slate'
}
function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
}

// ── Modal ──────────────────────────────────────────────────────────────────
const showModal  = ref(false)
const logOrigin  = ref('external')
const submitting = ref(false)
const errors     = ref({})

const form = ref({
  origin_type: 'external', document_type_id: '', subject: '', description: '',
  priority: 'Normal', urgency: 'Normal', is_confidential: false,
  source_office: '', sender_name: '', date_of_document: '',
  date_received: new Date().toISOString().slice(0, 10),
  document_number: '', deadline_at: '', receiver_id: '', instructions: '',
  scan_base64: null, scan_filename: '', scan_mime: '',
  co_proponent_ids: [],
  is_personal: false, personal_recipient_id: '',
})
const isPersonal = computed(() => logOrigin.value === 'external' && form.value.is_personal)

// ── Calendar of Activities (types flagged requires_calendar) ────────────────
const showWizard = ref(false)
const plan       = ref(null)   // the settled proposal this document will file

function planSettled(p) {
  plan.value = p
  showWizard.value = false
  if (!form.value.subject) form.value.subject = p.title
}

function openModal(origin) {
  plan.value = null
  form.value.co_proponent_ids = []
  form.value.is_personal = false
  form.value.personal_recipient_id = ''
  logOrigin.value            = origin
  form.value.origin_type     = origin
  form.value.document_type_id = ''   // reset so stale selection from opposite category is cleared
  errors.value               = {}
  showModal.value            = true
}

function handleScan(e) {
  const file = e.target.files[0]
  if (!file) return
  form.value.scan_filename = file.name
  form.value.scan_mime     = file.type
  const reader = new FileReader()
  reader.onload = ev => { form.value.scan_base64 = ev.target.result }
  reader.readAsDataURL(file)
}

function submitForm() {
  submitting.value = true
  errors.value     = {}
  // A personal item carries only what Records hands over: who it is for, what it is, and when it came.
  const payload = isPersonal.value
    ? { is_personal: true, origin_type: 'external', personal_recipient_id: form.value.personal_recipient_id, subject: form.value.subject, date_received: form.value.date_received }
    : { ...form.value, is_personal: false, calendar_proposal_id: needsCalendar.value ? plan.value?.id ?? null : null, co_proponent_ids: isProposal.value ? form.value.co_proponent_ids : [] }
  router.post(route('document-tracking.store'), payload, {
    onSuccess: () => { showModal.value = false },
    onError:   e  => { errors.value = e },
    onFinish:  ()  => { submitting.value = false },
    preserveScroll: true,
  })
}

// Filter types by the current log origin
const availableTypes = computed(() =>
  (props.documentTypes ?? []).filter(t =>
    t.applicable_to === logOrigin.value || t.applicable_to === 'both'
  )
)

const selectedType = computed(() => availableTypes.value.find(t => t.id === +form.value.document_type_id))
const needsCalendar = computed(() => logOrigin.value === 'internal' && !!selectedType.value?.requires_calendar)

// ── Approval chain + co-proponents (activity proposals) ────────────────────
const hasApproval = computed(() => logOrigin.value === 'internal' && !!selectedType.value?.routing_steps?.some(st => st.step_kind === 'approval'))
const isProposal  = computed(() => needsCalendar.value || hasApproval.value)
const chain       = ref([])
const chainOk     = ref(true)
const chainLoading = ref(false)
let chainRequest = 0
watch(() => [form.value.document_type_id, hasApproval.value], async ([typeId, on]) => {
  const mine = ++chainRequest        // a slower answer for a type picked earlier must never overwrite a newer one
  chain.value = []
  chainOk.value = true
  chainLoading.value = false
  if (!typeId || !on) return
  chainLoading.value = true
  try {
    const { data } = await axios.get(route('document-tracking.chain-preview', { document_type_id: typeId }))
    if (mine !== chainRequest) return
    chain.value = data.chain
    chainOk.value = data.fileable
  } finally { if (mine === chainRequest) chainLoading.value = false }
})

const coToAdd = ref('')
const coOptions = computed(() => (props.users ?? []).filter(u => u.id !== usePage().props.auth?.user?.id && !form.value.co_proponent_ids.includes(u.id)))
const coName = (id) => userDisplayName((props.users ?? []).find(u => u.id === id) ?? { name: '—' }, props.users)
function addCo() {
  const id = Number(coToAdd.value)
  if (id && !form.value.co_proponent_ids.includes(id)) form.value.co_proponent_ids.push(id)
  coToAdd.value = ''
}
// External docs never need a manual receiver — Records → OCD is auto-routed
const needsManualReceiver = computed(() =>
  logOrigin.value !== 'external' &&
  (!selectedType.value || selectedType.value.routing_type === 'manual' || !selectedType.value.routing_steps?.length)
)
</script>

<template>
  <Head title="Document Tracking" />
  <AdminLayout title="Document Tracking">
    <div class="space-y-6">

      <AppPageHeader
        title="Document Tracking System"
        subtitle="Track internal and external document routing across all offices"
      >
        <template #actions>
          <AppButton
            v-if="isAdmin"
            as="link"
            variant="secondary"
            :href="route('document-tracking.types.index')"
          >
            <Cog6ToothIcon class="h-4 w-4" />
            Document Types
          </AppButton>
          <AppButton v-if="!isExternalScope" data-help="new-document" @click="openModal('internal')">
            <PlusIcon class="h-4 w-4" />
            Create Internal Document
          </AppButton>
          <AppButton v-else-if="canLogExternal" variant="success" @click="openModal('external')">
            <ArrowUpTrayIcon class="h-4 w-4" />
            Log External Document
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Flash -->
      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm">
        {{ $page.props.flash.success }}
      </div>
      <div v-if="$page.props.flash?.error" class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-4 py-3 text-sm">
        {{ $page.props.flash.error }}
      </div>

      <!-- Scope: internal and external documents are separate registers -->
      <div v-if="scopes.length > 1" data-help="scope-switch" class="inline-flex rounded-lg bg-slate-100 p-1" role="tablist">
        <button v-for="sc in scopes" :key="sc.key" type="button" role="tab" :aria-selected="scope === sc.key"
          class="inline-flex items-center gap-2 rounded-md px-4 py-1.5 text-sm font-medium transition-colors"
          :class="scope === sc.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'"
          @click="setScope(sc.key)">
          {{ sc.label }}
          <span v-if="(switchMine?.[sc.key] ?? 0) > 0 && scope !== sc.key"
            class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">
            {{ switchMine[sc.key] > 9 ? '9+' : switchMine[sc.key] }}
          </span>
        </button>
      </div>

      <!-- Status tabs -->
      <div data-help="tabs" class="flex gap-0 border-b border-slate-200 overflow-x-auto">
        <button v-for="t in tabs" :key="t.key" type="button" :title="t.title" @click="setTab(t.key)"
          class="px-4 py-2.5 text-sm font-medium whitespace-nowrap transition-colors border-b-2"
          :class="tab === t.key ? 'text-indigo-600 border-indigo-600' : 'text-slate-500 border-transparent hover:text-slate-700'">
          {{ t.label }}
          <span v-if="t.alert && t.count > 0"
            class="ml-1.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">
            {{ t.count > 9 ? '9+' : t.count }}
          </span>
          <span v-else-if="!t.alert" class="ml-1.5 text-xs font-normal text-slate-400">{{ t.count.toLocaleString('en-PH') }}</span>
        </button>
      </div>

      <!-- External pending: where each letter currently sits -->
      <div v-if="isExternalScope && tab === 'open'" class="flex flex-wrap gap-2" data-help="stage-chips">
        <button v-for="c in stageChips" :key="c.key" type="button" @click="setStage(c.key)"
          class="rounded-full border px-3 py-1 text-xs font-medium transition-colors"
          :class="stage === c.key ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'">
          {{ c.label }}<span v-if="c.count !== undefined" class="ml-1 text-slate-400">{{ c.count }}</span>
        </button>
      </div>

      <!-- Filters -->
      <AppFilterBar data-help="filters">
        <SearchInput v-model="search" :placeholder="isExternalScope ? 'Tracking no., subject, source office, sender, ref. no...' : 'Tracking no., subject, type...'" @search="load()" />
        <AppSelect v-model="filterTypeId" placeholder="All Types" class="min-w-[160px]">
          <option v-for="t in filterTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
        </AppSelect>
        <AppSelect v-model="filterPriority" placeholder="All Priorities" class="min-w-[150px]">
          <option>Normal</option><option>Urgent</option><option>Rush</option>
        </AppSelect>
        <AppSelect v-model="sortOrder" class="min-w-[150px]" aria-label="Sort order">
          <option value="newest">Newest first</option><option value="oldest">Oldest first</option>
        </AppSelect>
        <template v-if="isExternalScope">
          <label class="flex items-center gap-2 text-xs text-slate-500">Received
            <input type="date" v-model="dateFrom" class="app-input sm:w-auto" aria-label="Received from" />
            <span>to</span>
            <input type="date" v-model="dateTo" class="app-input sm:w-auto" aria-label="Received to" />
          </label>
        </template>
      </AppFilterBar>

      <!-- Table -->
      <AppTable data-help="document-list" :is-empty="displayed.length === 0" :skeleton-cols="8">
        <template #head>
          <tr v-if="isExternalScope">
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Tracking No.</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Subject / Source</th>
            <th class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Sender</th>
            <th class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Received</th>
            <th v-if="tab !== 'completed'" class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Age</th>
            <th v-else class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Completed</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">{{ tab === 'completed' ? 'Status' : 'Stage' }}</th>
            <th class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Holder</th>
            <th class="px-3 py-3"></th>
          </tr>
          <tr v-else>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Tracking No.</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Subject</th>
            <th class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Type</th>
            <th class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Priority</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
            <th class="hidden lg:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Holder</th>
            <th class="hidden md:table-cell px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
            <th class="px-3 py-3"></th>
          </tr>
        </template>

        <tr v-for="doc in displayed" :key="doc.id" class="hover:bg-indigo-50/40 cursor-pointer"
          @click="router.visit(route('document-tracking.show', doc.id))">
          <td class="px-4 py-3">
            <span v-if="doc.is_personal" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-medium text-slate-600">Personal</span>
            <span v-else class="font-mono text-xs font-bold text-indigo-600">{{ doc.tracking_no }}</span>
            <div v-if="!isExternalScope && doc.document_number" class="text-[11px] text-slate-400">Ref: {{ doc.document_number }}</div>
          </td>
          <td class="px-4 py-3 max-w-[260px]">
            <div class="flex items-center gap-1.5">
              <LockClosedIcon v-if="doc.is_confidential" class="h-3.5 w-3.5 text-purple-500 shrink-0" />
              <ExclamationTriangleIcon v-if="doc.has_overdue" class="h-3.5 w-3.5 text-red-500 shrink-0" />
              <span class="font-medium text-slate-800 truncate text-xs">{{ doc.subject }}</span>
            </div>
            <div v-if="isExternalScope && doc.source_office" class="text-[11px] text-emerald-600 mt-0.5 truncate">{{ doc.source_office }}</div>
          </td>

          <template v-if="isExternalScope">
            <td class="hidden md:table-cell px-4 py-3 text-xs text-slate-600">
              {{ doc.sender_name ?? '—' }}
              <div v-if="doc.document_number" class="text-[11px] text-slate-400">Ref: {{ doc.document_number }}</div>
            </td>
            <td class="hidden md:table-cell px-4 py-3 text-xs text-slate-500">{{ fmtDate(doc.date_received ?? doc.created_at) }}</td>
            <td v-if="tab !== 'completed'" class="hidden lg:table-cell px-4 py-3 text-xs" :class="ageClass(doc.age_days)">{{ ageLabel(doc.age_days) }}</td>
            <td v-else class="hidden lg:table-cell px-4 py-3 text-xs text-slate-500">{{ fmtDate(doc.completed_at) }}</td>
            <td class="px-4 py-3">
              <AppBadge :color="stageBadge(doc)[0]">{{ stageBadge(doc)[1] }}</AppBadge>
            </td>
            <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-600">{{ doc.current_holder?.name ?? '—' }}</td>
          </template>
          <template v-else>
            <td class="hidden md:table-cell px-4 py-3 text-xs text-slate-500">{{ doc.document_type?.name ?? '—' }}</td>
            <td class="hidden lg:table-cell px-4 py-3">
              <AppBadge :color="priorityColor(doc.priority)">{{ doc.priority }}</AppBadge>
            </td>
            <td class="px-4 py-3">
              <AppBadge :color="overallBadge(doc)">{{ overallLabel(doc) }}</AppBadge>
            </td>
            <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-600">{{ doc.current_holder?.name ?? '—' }}</td>
            <td class="hidden md:table-cell px-4 py-3 text-xs text-slate-500">{{ fmtDate(doc.date_received ?? doc.created_at) }}</td>
          </template>
          <td class="px-3 py-3 text-right">
            <span class="text-indigo-600 text-xs font-medium">View →</span>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="doc in displayed" :key="doc.id" class="p-4 space-y-2 cursor-pointer"
            @click="router.visit(route('document-tracking.show', doc.id))">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <span v-if="doc.is_personal" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-medium text-slate-600">Personal</span>
            <span v-else class="font-mono text-xs font-bold text-indigo-600">{{ doc.tracking_no }}</span>
                <div class="flex items-center gap-1 mt-0.5">
                  <LockClosedIcon v-if="doc.is_confidential" class="h-3.5 w-3.5 text-purple-500 shrink-0" />
                  <ExclamationTriangleIcon v-if="doc.has_overdue" class="h-3.5 w-3.5 text-red-500 shrink-0" />
                  <p class="font-medium text-slate-800 text-sm truncate">{{ doc.subject }}</p>
                </div>
                <p v-if="isExternalScope && doc.source_office" class="text-[11px] text-emerald-600 mt-0.5">{{ doc.source_office }}</p>
              </div>
              <AppBadge v-if="isExternalScope" :color="stageBadge(doc)[0]">{{ stageBadge(doc)[1] }}</AppBadge>
              <AppBadge v-else :color="overallBadge(doc)">{{ overallLabel(doc) }}</AppBadge>
            </div>
            <div v-if="!isExternalScope" class="flex flex-wrap items-center gap-1.5">
              <span class="text-xs text-slate-500">{{ doc.document_type?.name ?? '—' }}</span>
              <AppBadge :color="priorityColor(doc.priority)">{{ doc.priority }}</AppBadge>
            </div>
            <div class="flex items-center justify-between pt-1 text-xs text-slate-500">
              <span>
                {{ doc.current_holder?.name ?? '—' }} &middot; {{ fmtDate(doc.date_received ?? doc.created_at) }}
                <template v-if="isExternalScope && tab !== 'completed' && doc.age_days !== null"> &middot; <span :class="ageClass(doc.age_days)">{{ ageLabel(doc.age_days) }}</span></template>
              </span>
              <span class="text-indigo-600 font-medium">View →</span>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState :title="emptyTitle" subtitle="Try adjusting your filters." />
        </template>

        <template #footer>
          <PaginationControl :page-sizes="[10, 15, 25, 50, 100]"
            :current-page="currentPage" :total-pages="totalPages" :total="totalDocs"
            @prev="load(currentPage - 1)" @next="load(currentPage + 1)" @page="load($event)" />
        </template>
      </AppTable>

    </div>

    <!-- Log / Create Modal -->
    <AppModal
      :show="showModal"
      size="2xl"
      :title="isPersonal ? '🎁 Log Personal Item' : logOrigin === 'external' ? '📥 Log External Incoming Document' : '📄 Create Internal Document'"
      :subtitle="isPersonal ? 'Not an official document: no OCD review, no scan. The employee is notified to pick it up.' : logOrigin === 'external'
        ? 'Record a document received from an external agency/office'
        : 'Route an internal document across offices or personnel'"
      @close="showModal = false"
    >
      <form @submit.prevent="submitForm" class="space-y-4">

        <!-- Personal item (Records only) -->
        <label v-if="logOrigin === 'external' && canLogPersonal" class="flex items-start gap-2 rounded-lg border border-slate-200 p-3 cursor-pointer" data-help="personal-item">
          <input type="checkbox" v-model="form.is_personal" class="mt-0.5 rounded border-slate-300 text-indigo-600" />
          <span>
            <span class="block text-sm font-medium text-slate-800">Personal item, not an official document</span>
            <span class="block text-xs text-slate-500">Skips OCD and the DTS process. Records hands it directly to the employee; it is logged as closed.</span>
          </span>
        </label>

        <!-- Personal item: recipient -->
        <div v-if="isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Hand over to <span class="text-red-500">*</span></label>
          <select v-model="form.personal_recipient_id" required class="app-input">
            <option value="">Select employee…</option>
            <option v-for="u in users" :key="u.id" :value="u.id">{{ userDisplayName(u, users) }}</option>
          </select>
          <p v-if="errors.personal_recipient_id" class="text-xs text-red-500 mt-1">{{ errors.personal_recipient_id }}</p>
        </div>

        <!-- Document Type -->
        <div v-if="!isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Document Type <span class="text-red-500">*</span></label>
          <select v-model="form.document_type_id" required
            class="app-input">
            <option value="">Select type…</option>
            <option v-for="t in availableTypes" :key="t.id" :value="t.id">[{{ t.code }}] {{ t.name }}</option>
          </select>
          <p v-if="selectedType" class="text-xs text-slate-500 mt-1">
            Routing: <strong class="capitalize">{{ selectedType.routing_type }}</strong>
            · Lead time: {{ selectedType.lead_time_hours }}h
            <span v-if="selectedType.routing_steps?.length > 0">
              · {{ selectedType.routing_steps.length }} auto-configured step(s)
            </span>
          </p>
          <p v-if="errors.document_type_id" class="text-xs text-red-500 mt-1">{{ errors.document_type_id }}</p>
        </div>

        <!-- Approval chain + co-proponents (activity proposals) -->
        <div v-if="isProposal && !isPersonal" class="space-y-3" data-help="proposal-extras">
          <div v-if="hasApproval" class="rounded-xl border border-slate-200 bg-slate-50/60 p-4" data-help="approval-chain">
            <p class="flex items-center gap-2 text-sm font-semibold text-slate-900"><CheckBadgeIcon class="h-4 w-4 text-emerald-600" /> Approval chain</p>
            <p v-if="chainLoading" class="mt-2 text-xs text-slate-400">Finding your approvers…</p>
            <ol v-else class="mt-2 space-y-1.5">
              <li v-for="st in chain" :key="st.order" class="flex items-start gap-2 text-sm">
                <span :class="['mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold', st.problem ? 'bg-red-100 text-red-600' : 'bg-white text-slate-500 ring-1 ring-slate-200']">{{ st.order }}</span>
                <span class="min-w-0">
                  <span class="text-slate-700">{{ st.label }}</span>
                  <span v-if="st.skipped" class="ml-1 text-xs text-slate-400">· skipped, you are the only possible receiver</span>
                  <span v-else-if="st.problem" class="block text-xs text-red-600">{{ st.problem }}</span>
                  <span v-else class="block text-xs text-slate-500">{{ st.receivers.map(r => r.name).join(', ') }}</span>
                </span>
              </li>
            </ol>
            <p v-if="!chainLoading && !chainOk" class="mt-2 text-xs font-medium text-red-600">This proposal cannot be filed until the highlighted step is fixed.</p>
          </div>

          <div class="rounded-xl border border-slate-200 p-4" data-help="co-proponents">
            <p class="flex items-center gap-2 text-sm font-semibold text-slate-900"><UserPlusIcon class="h-4 w-4 text-indigo-600" /> Co-proponents <span class="font-normal text-slate-400">(optional)</span></p>
            <p class="mt-0.5 text-xs text-slate-500">They can see and edit this proposal, share the activity on the calendar, and are told of every decision. You stay the main proponent.</p>
            <div class="mt-2 flex gap-2">
              <select v-model="coToAdd" class="app-input flex-1">
                <option value="">Add a co-proponent…</option>
                <option v-for="u in coOptions" :key="u.id" :value="u.id">{{ userDisplayName(u, users) }}</option>
              </select>
              <AppButton size="sm" variant="secondary" :disabled="!coToAdd" @click="addCo">Add</AppButton>
            </div>
            <div v-if="form.co_proponent_ids.length" class="mt-2 flex flex-wrap gap-1.5">
              <span v-for="id in form.co_proponent_ids" :key="id" class="inline-flex items-center gap-1 rounded-full bg-indigo-50 py-1 pl-2.5 pr-1.5 text-xs font-medium text-indigo-700 ring-1 ring-indigo-100">
                {{ coName(id) }}
                <button type="button" class="rounded-full p-0.5 hover:bg-indigo-100" :aria-label="`Remove ${coName(id)}`" @click="form.co_proponent_ids = form.co_proponent_ids.filter(x => x !== id)"><XMarkIcon class="h-3 w-3" /></button>
              </span>
            </div>
            <p v-if="errors.co_proponent_ids" class="mt-1 text-xs text-red-500">{{ errors.co_proponent_ids }}</p>
          </div>
        </div>

        <!-- Calendar of Activities -->
        <div v-if="needsCalendar" class="rounded-xl border border-indigo-100 bg-indigo-50/40 p-4" data-help="calendar-block">
          <div class="flex items-start justify-between gap-3">
            <div class="flex items-start gap-3">
              <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white text-indigo-600 ring-1 ring-indigo-100"><CalendarDaysIcon class="h-5 w-5" /></span>
              <div v-if="plan">
                <p class="text-sm font-semibold text-slate-900">{{ plan.title }}</p>
                <p class="text-xs text-slate-500">{{ fmtDates(plan.proposed_dates) }} · settled on the calendar</p>
              </div>
              <div v-else>
                <p class="text-sm font-semibold text-slate-900">Plan it on the Calendar of Activities first</p>
                <p class="text-xs text-slate-500">Pick the activity, confirm its budget and dates, then log the proposal.</p>
              </div>
            </div>
            <AppButton size="sm" :variant="plan ? 'secondary' : 'primary'" @click="showWizard = true">{{ plan ? 'Change' : 'Plan on calendar' }}</AppButton>
          </div>
          <p v-if="errors.calendar_proposal_id" class="mt-2 text-xs text-red-500">{{ errors.calendar_proposal_id }}</p>
          <p v-if="errors.dates" class="mt-2 text-xs text-red-500">{{ errors.dates }}</p>
        </div>

        <!-- Subject -->
        <div>
          <label class="block text-sm font-medium text-slate-700 mb-1">{{ isPersonal ? 'Item' : 'Subject' }} <span class="text-red-500">*</span></label>
          <input v-model="form.subject" type="text" required :maxlength="isPersonal ? 255 : 500"
            class="app-input"
            :placeholder="isPersonal ? 'e.g. Parcel, Letter (keep it generic)' : 'Brief subject / title of the document'" />
          <p v-if="errors.subject" class="text-xs text-red-500 mt-1">{{ errors.subject }}</p>
        </div>

        <!-- External fields -->
        <template v-if="logOrigin === 'external' && !isPersonal">
          <div class="bg-green-50 border border-green-200 rounded-xl p-4 space-y-3">
            <p class="text-xs font-semibold text-green-700 uppercase tracking-wide">External Document Details</p>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="app-label">Source Office <span class="text-red-500">*</span></label>
                <input v-model="form.source_office" type="text" required
                  class="app-input"
                  placeholder="e.g. DepEd Region XIII" />
              </div>
              <div>
                <label class="app-label">Sender Name</label>
                <input v-model="form.sender_name" type="text"
                  class="app-input"
                  placeholder="Signing official" />
              </div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label class="app-label">Doc Date</label>
                <input v-model="form.date_of_document" type="date"
                  class="app-input" />
              </div>
              <div>
                <label class="app-label">Date Received</label>
                <input v-model="form.date_received" type="date"
                  class="app-input" />
              </div>
              <div>
                <label class="app-label">Ref. No.</label>
                <input v-model="form.document_number" type="text"
                  class="app-input"
                  placeholder="Control no." />
              </div>
            </div>
          </div>
        </template>

        <div v-if="isPersonal">
          <label class="app-label">Date Received</label>
          <input v-model="form.date_received" type="date" class="app-input" />
        </div>

        <!-- Priority / Urgency -->
        <div v-if="!isPersonal" class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Priority</label>
            <select v-model="form.priority"
              class="app-input">
              <option>Normal</option><option>Urgent</option><option>Rush</option>
            </select>
          </div>
          <div>
            <label class="app-label">Urgency</label>
            <select v-model="form.urgency"
              class="app-input">
              <option>Normal</option><option>Urgent</option><option>Very Urgent</option>
            </select>
          </div>
        </div>

        <!-- Manual receiver -->
        <div v-if="needsManualReceiver && !isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Route To <span class="text-red-500">*</span></label>
          <select v-model="form.receiver_id"
            class="app-input">
            <option value="">Select recipient…</option>
            <option v-for="u in users" :key="u.id" :value="u.id">{{ userDisplayName(u, users) }}</option>
          </select>
        </div>

        <!-- Instructions -->
        <div v-if="!isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Instructions / Routing Notes</label>
          <textarea v-model="form.instructions" rows="2"
            class="app-input"
            placeholder="Instructions for the first receiver or routing notes…" />
        </div>

        <!-- Deadline -->
        <div v-if="!isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Deadline (optional)</label>
          <input v-model="form.deadline_at" type="datetime-local"
            class="app-input" />
        </div>

        <!-- Scan / Attachment -->
        <div v-if="!isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Scan / Attachment</label>
          <input type="file" accept=".pdf,.jpg,.jpeg,.png" @change="handleScan"
            class="w-full text-sm text-slate-500 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" />
          <p class="text-xs text-slate-400 mt-1">PDF, JPG, PNG · Max 20 MB · Saved to Google Drive Records folder</p>
          <p v-if="form.scan_filename" class="text-xs text-emerald-600 mt-1">✓ {{ form.scan_filename }}</p>
        </div>

        <!-- Description -->
        <div v-if="!isPersonal">
          <label class="block text-sm font-medium text-slate-700 mb-1">Description (optional)</label>
          <textarea v-model="form.description" rows="2"
            class="app-input"
            placeholder="Additional details about the document…" />
        </div>

        <!-- Confidential -->
        <label v-if="!isPersonal" class="flex items-center gap-2 cursor-pointer">
          <input type="checkbox" v-model="form.is_confidential" class="rounded border-slate-300 text-indigo-600" />
          <span class="text-sm text-slate-700 flex items-center gap-1">
            <LockClosedIcon class="h-3.5 w-3.5 text-purple-500" /> Mark as confidential
          </span>
        </label>

      </form>

      <template #footer>
        <AppButton variant="secondary" @click="showModal = false">Cancel</AppButton>
        <AppButton :variant="logOrigin === 'external' ? 'success' : 'primary'" :loading="submitting" :disabled="(isPersonal && !form.personal_recipient_id) || (needsCalendar && !plan) || (hasApproval && (chainLoading || !chainOk))" @click="submitForm">
          {{ isPersonal ? 'Log Personal Item' : logOrigin === 'external' ? 'Log Document' : 'Create & Route' }}
        </AppButton>
      </template>
    </AppModal>

  <ProposalWizard :show="showWizard" @close="showWizard = false" @settled="planSettled" />
  </AdminLayout>
</template>
