<script setup>
import { ref, computed, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import ReferralStatus from './components/ReferralStatus.vue'
import {
  PlusIcon, MagnifyingGlassIcon, ClipboardDocumentCheckIcon, ClockIcon, CheckBadgeIcon,
  ShieldCheckIcon, PrinterIcon, UserGroupIcon, ChevronRightIcon, PhotoIcon, PencilSquareIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  referrals: Object,   // Laravel paginator
  counts:    Object,   // { pending, acknowledged, concurred }
  filters:   Object,
  nurses:    Array,
  referrers: Array,
  can:       Object,
  myHall:    String,
})

// ── Filters ────────────────────────────────────────────────────────────────
const search   = ref(props.filters.search || '')
const dateFrom = ref(props.filters.date_from || '')
const dateTo   = ref(props.filters.date_to || '')
const hall     = ref(props.filters.hall || '')
const nurseId  = ref(props.filters.nurse_id || '')

const status = computed(() => props.filters.status ?? '')

function go(extra = {}) {
  router.get(route('rh.clinic-referrals.index'), {
    status: status.value || 'all',
    search: search.value || undefined,
    date_from: dateFrom.value || undefined,
    date_to: dateTo.value || undefined,
    hall: hall.value || undefined,
    nurse_id: nurseId.value || undefined,
    ...extra,
  }, { preserveState: true, preserveScroll: true, replace: true })
}

let t
watch(search, () => { clearTimeout(t); t = setTimeout(() => go(), 350) })
const setStatus = (s) => go({ status: s || 'all' })
const goPage = (page) => go({ page })

const total = computed(() => props.counts.pending + props.counts.acknowledged + props.counts.concurred)

const tabs = computed(() => [
  { key: '',             label: 'All',          count: total.value },
  { key: 'pending',      label: 'Pending',      count: props.counts.pending, countTone: 'amber' },
  { key: 'acknowledged', label: 'Acknowledged', count: props.counts.acknowledged, countTone: 'indigo' },
  { key: 'concurred',    label: 'Concurred',    count: props.counts.concurred },
])

const summary = computed(() => [
  { key: 'pending',      label: 'Pending',      hint: 'Waiting for the Clinic Nurse',    value: props.counts.pending,      icon: ClockIcon,        bar: 'bg-warning-500', tint: 'text-warning-600 bg-warning-50' },
  { key: 'acknowledged', label: 'Acknowledged', hint: 'Waiting for SSD Chief concurrence', value: props.counts.acknowledged, icon: ClipboardDocumentCheckIcon, bar: 'bg-blue-500', tint: 'text-blue-600 bg-blue-50' },
  { key: 'concurred',    label: 'Concurred',    hint: 'Record complete',                  value: props.counts.concurred,    icon: CheckBadgeIcon,   bar: 'bg-success-500', tint: 'text-success-600 bg-success-50' },
])

// ── Row helpers ────────────────────────────────────────────────────────────
const initials = (n) => (n || '?').split(/[\s,]+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()

const fmtDate = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
const fmtTime = (d) => new Date(d).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })

function age(r) {
  if (r.status !== 'pending') return null
  const h = r.age_hours
  const label = h < 1 ? 'just now' : h < 24 ? `${h}h waiting` : `${Math.floor(h / 24)}d waiting`
  return { label, cls: h >= 48 ? 'bg-danger-50 text-danger-600' : h >= 24 ? 'bg-warning-50 text-warning-700' : 'bg-slate-100 text-slate-500' }
}

const barClass = (s) => ({ pending: 'bg-warning-500', acknowledged: 'bg-blue-500', concurred: 'bg-success-500' }[s] || 'bg-slate-300')

// ── Monthly register ───────────────────────────────────────────────────────
const showRegister = ref(false)
const reg = ref({ month: new Date().toISOString().slice(0, 7), hall: props.myHall || '', format: 'pdf' })
function downloadRegister() {
  const q = new URLSearchParams({ month: reg.value.month, format: reg.value.format })
  if (reg.value.hall) q.set('hall', reg.value.hall)
  window.open(route('rh.clinic-referrals.register') + '?' + q.toString(), '_blank')
  showRegister.value = false
}

// ── "Referred by" names (MIS) ──────────────────────────────────────────────
const showNames = ref(false)
const editingId = ref(null)
const nameForm = useForm({ name: '', role_label: 'Dorm Volunteer', residence_hall: '', is_active: true })

function editName(r) {
  editingId.value = r.id
  Object.assign(nameForm, { name: r.name, role_label: r.role_label, residence_hall: r.residence_hall || '', is_active: !!r.is_active })
}
function resetName() { editingId.value = null; nameForm.reset(); nameForm.clearErrors() }
function saveName() {
  const opts = { preserveScroll: true, onSuccess: resetName }
  editingId.value
    ? nameForm.transform(d => ({ ...d, residence_hall: d.residence_hall || null })).put(route('rh.clinic-referrals.referrers.update', editingId.value), opts)
    : nameForm.transform(d => ({ ...d, residence_hall: d.residence_hall || null })).post(route('rh.clinic-referrals.referrers.store'), opts)
}
function toggleName(r) {
  router.put(route('rh.clinic-referrals.referrers.update', r.id), {
    name: r.name, role_label: r.role_label, residence_hall: r.residence_hall, is_active: !r.is_active,
  }, { preserveScroll: true })
}
</script>

<template>
  <Head title="Clinic Referrals" />
  <AdminLayout title="Residence Hall">
    <div class="space-y-6">

      <AppPageHeader hero class="dash-section" style="--stagger: 0" title="Clinic Referrals"
        subtitle="Dormers who need medical attention, from nightly roving to the nurse’s acknowledgment and the SSD Chief’s concurrence">
        <template #actions>
          <AppButton v-if="can.export" variant="secondary" data-help="crf-register" @click="showRegister = true">
            <PrinterIcon class="w-4 h-4" /> Monthly Register
          </AppButton>
          <AppButton v-if="can.manage" variant="secondary" data-help="crf-names" @click="showNames = true">
            <UserGroupIcon class="w-4 h-4" /> Referred By Names
          </AppButton>
          <AppButton v-if="can.submit" :href="route('rh.clinic-referrals.create')" as="link" data-help="crf-new">
            <PlusIcon class="w-4 h-4" /> New Referral
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Status at a glance -->
      <div class="dash-section grid grid-cols-1 sm:grid-cols-3 gap-4" style="--stagger: 1" data-help="crf-summary">
        <button v-for="s in summary" :key="s.key" type="button" @click="setStatus(s.key)"
                :class="['group relative overflow-hidden rounded-xl bg-white p-5 text-left shadow-sm ring-1 transition hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
                         status === s.key ? 'ring-indigo-400' : 'ring-slate-200/70']">
          <span :class="['absolute inset-y-0 left-0 w-1', s.bar]" aria-hidden="true" />
          <div class="flex items-start justify-between">
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ s.label }}</p>
              <p class="font-heading mt-1 text-3xl font-semibold tracking-tight text-slate-900">{{ s.value }}</p>
            </div>
            <span :class="['flex h-10 w-10 items-center justify-center rounded-xl', s.tint]">
              <component :is="s.icon" class="h-5 w-5" />
            </span>
          </div>
          <p class="mt-2 text-xs text-slate-500">{{ s.hint }}</p>
        </button>
      </div>

      <div class="dash-section space-y-0" style="--stagger: 2">
        <div data-help="crf-tabs" class="mb-4">
          <AppTabs :tabs="tabs" :model-value="status" @update:model-value="setStatus" />
        </div>

        <!-- Filters -->
        <div data-help="crf-filters">
          <AppFilterBar :result-label="`${referrals.total} ${referrals.total === 1 ? 'referral' : 'referrals'}`">
            <div class="flex-1 min-w-[220px]">
              <label class="app-label">Search</label>
              <div class="relative">
                <MagnifyingGlassIcon class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                <input v-model="search" type="text" placeholder="Dormer, reference no. or referred by…" class="app-input pl-9" />
              </div>
            </div>
            <div>
              <label class="app-label">From</label>
              <input v-model="dateFrom" @change="go()" type="date" class="app-input" />
            </div>
            <div>
              <label class="app-label">To</label>
              <input v-model="dateTo" @change="go()" type="date" class="app-input" />
            </div>
            <div v-if="can.viewAll && !myHall">
              <label class="app-label">Hall</label>
              <select v-model="hall" @change="go()" class="app-input">
                <option value="">Both halls</option>
                <option value="BRH">BRH · Boys</option>
                <option value="GRH">GRH · Girls</option>
              </select>
            </div>
            <div v-if="can.viewAll">
              <label class="app-label">Clinic Nurse</label>
              <select v-model="nurseId" @change="go()" class="app-input">
                <option value="">All nurses</option>
                <option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option>
              </select>
            </div>
          </AppFilterBar>
        </div>

        <!-- List -->
        <div data-help="crf-list" class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <EmptyState v-if="!referrals.data.length" :icon="ClipboardDocumentCheckIcon"
                      title="No clinic referrals found"
                      :subtitle="status === 'pending' ? 'Nothing is waiting to be acknowledged.' : 'Try another status, date range or search.'" />

          <ul v-else class="divide-y divide-slate-100">
            <li v-for="r in referrals.data" :key="r.id">
              <Link :href="route('rh.clinic-referrals.show', r.id)"
                    class="group relative flex items-center gap-4 px-4 py-4 sm:px-5 transition-colors hover:bg-slate-50/80 focus:outline-none focus-visible:bg-slate-50">
                <span :class="['absolute inset-y-0 left-0 w-1', barClass(r.status)]" aria-hidden="true" />

                <span class="hidden sm:flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700 ring-1 ring-indigo-100">
                  {{ initials(r.student_name) }}
                </span>

                <div class="min-w-0 flex-1">
                  <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <p class="text-sm font-semibold text-slate-900 truncate">{{ r.student_name }}</p>
                    <span v-if="r.grade_section" class="text-xs text-slate-500">{{ r.grade_section }}</span>
                    <AppBadge v-if="r.hall" :color="r.hall === 'BRH' ? 'indigo' : 'purple'">{{ r.hall }}</AppBadge>
                  </div>
                  <p class="mt-0.5 text-sm text-slate-600 line-clamp-1">{{ r.complaints }}</p>
                  <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-400">
                    <span class="font-mono text-[11px]">{{ r.reference_no }}</span>
                    <span>Referred by {{ r.referred_by_name }}</span>
                    <span>to {{ r.nurse_name }}</span>
                    <span v-if="r.photo_count" class="inline-flex items-center gap-1"><PhotoIcon class="h-3.5 w-3.5" />{{ r.photo_count }}</span>
                  </p>
                </div>

                <div class="flex shrink-0 flex-col items-end gap-1.5">
                  <ReferralStatus :status="r.status" />
                  <span v-if="age(r)" :class="['rounded-full px-2 py-0.5 text-[10px] font-medium', age(r).cls]">{{ age(r).label }}</span>
                  <span class="text-xs text-slate-400">{{ fmtDate(r.referred_at) }} · {{ fmtTime(r.referred_at) }}</span>
                </div>
                <ChevronRightIcon class="hidden sm:block h-4 w-4 shrink-0 text-slate-300 transition group-hover:translate-x-0.5 group-hover:text-slate-500" />
              </Link>
            </li>
          </ul>

          <div class="border-t border-slate-100 px-4 py-3">
            <PaginationControl :links="referrals.links" :current-page="referrals.current_page"
                               :total-pages="referrals.last_page" :total="referrals.total" @page="goPage" :per-page="referrals.per_page" :from="referrals.from" :to="referrals.to" :page-sizes="[10, 15, 25, 50, 100]" />
          </div>
        </div>

        <p class="mt-3 flex items-center gap-1.5 text-xs text-slate-400">
          <ShieldCheckIcon class="h-4 w-4" />
          Confidential student health information. Access is limited and every view is logged.
        </p>
      </div>
    </div>

    <!-- Monthly register -->
    <AppModal :show="showRegister" title="Monthly register" subtitle="Same columns as the paper Dormers Clinic Referral form"
              size="md" @close="showRegister = false">
      <div class="space-y-4">
        <div>
          <label class="app-label">Month</label>
          <input v-model="reg.month" type="month" class="app-input" />
        </div>
        <div v-if="!myHall">
          <label class="app-label">Hall</label>
          <select v-model="reg.hall" class="app-input">
            <option value="">Both halls</option>
            <option value="BRH">BRH · Boys</option>
            <option value="GRH">GRH · Girls</option>
          </select>
        </div>
        <div>
          <label class="app-label">Format</label>
          <div class="grid grid-cols-2 gap-2">
            <label v-for="f in [{ k: 'pdf', l: 'PDF (print)' }, { k: 'csv', l: 'CSV (spreadsheet)' }]" :key="f.k"
                   :class="['flex cursor-pointer items-center justify-center rounded-lg border px-3 py-2 text-sm font-medium transition',
                            reg.format === f.k ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600 hover:bg-slate-50']">
              <input v-model="reg.format" type="radio" :value="f.k" class="sr-only" /> {{ f.l }}
            </label>
          </div>
        </div>
        <p class="text-xs text-slate-500">Downloads are recorded in each referral’s audit trail.</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showRegister = false">Cancel</AppButton>
        <AppButton :disabled="!reg.month" @click="downloadRegister"><PrinterIcon class="w-4 h-4" /> Download</AppButton>
      </template>
    </AppModal>

    <!-- Referred by names -->
    <AppModal :show="showNames" title="Referred by names" subtitle="Dorm managers, staff and volunteers offered in the form’s Referred by list"
              size="2xl" @close="showNames = false; resetName()">
      <div class="space-y-5">
        <form class="grid grid-cols-1 gap-3 sm:grid-cols-12 sm:items-end" @submit.prevent="saveName">
          <div class="sm:col-span-5"><AppInput v-model="nameForm.name" label="Name" required :error="nameForm.errors.name" /></div>
          <div class="sm:col-span-3">
            <AppSelect v-model="nameForm.role_label" label="Role" :show-blank="false" :error="nameForm.errors.role_label">
              <option>Dorm Manager</option><option>Dorm Staff</option><option>Dorm Volunteer</option>
            </AppSelect>
          </div>
          <div class="sm:col-span-2">
            <AppSelect v-model="nameForm.residence_hall" label="Hall" placeholder="Both">
              <option value="BRH">BRH</option><option value="GRH">GRH</option>
            </AppSelect>
          </div>
          <div class="sm:col-span-2 flex gap-2">
            <AppButton type="submit" :loading="nameForm.processing" block>{{ editingId ? 'Save' : 'Add' }}</AppButton>
            <AppButton v-if="editingId" variant="ghost" @click="resetName">Cancel</AppButton>
          </div>
        </form>

        <ul class="divide-y divide-slate-100 rounded-lg ring-1 ring-slate-200/70">
          <li v-for="r in referrers" :key="r.id" class="flex items-center justify-between gap-3 px-4 py-2.5">
            <div class="min-w-0">
              <p :class="['text-sm font-medium truncate', r.is_active ? 'text-slate-800' : 'text-slate-400 line-through']">{{ r.name }}</p>
              <p class="text-xs text-slate-500">{{ r.role_label }} · {{ r.residence_hall || 'Both halls' }}</p>
            </div>
            <div class="flex items-center gap-1">
              <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" title="Edit" @click="editName(r)">
                <PencilSquareIcon class="h-4 w-4" />
              </button>
              <button type="button" class="rounded-lg px-2.5 py-1 text-xs font-medium ring-1 ring-inset transition"
                      :class="r.is_active ? 'text-slate-600 ring-slate-200 hover:bg-slate-50' : 'text-success-700 ring-success-200 hover:bg-success-50'"
                      @click="toggleName(r)">{{ r.is_active ? 'Turn off' : 'Turn on' }}</button>
            </div>
          </li>
          <li v-if="!referrers.length" class="px-4 py-6 text-center text-sm text-slate-400">No names yet.</li>
        </ul>
      </div>
    </AppModal>
  </AdminLayout>
</template>
