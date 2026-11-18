<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import SearchInput from '@/Components/SearchInput.vue'
import AnnouncementFormModal from './AnnouncementFormModal.vue'
import { storageUrl } from '@/Composables/useStorage'
import Swal from 'sweetalert2'
import {
  ArrowLeftIcon, ArrowPathIcon, MegaphoneIcon, PencilSquareIcon, TrashIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  announcement:   { type: Object, required: true },
  recipients:     { type: Array, default: () => [] },
  stats:          { type: Object, default: null },
  canManage:      { type: Boolean, default: false },
  audienceCounts: { type: Object, default: null },
  employees:      { type: Array, default: () => [] },
})

const a = computed(() => props.announcement)
const isDraft = computed(() => a.value.status === 'draft')
const tracked = computed(() => (props.stats?.total ?? 0) > 0)

const fmtDateTime = (d) => d
  ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
  : '—'
const fmtDate = (d) => d
  ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  : 'Not yet published'

const audience = computed(() => a.value.audience === 'specific'
  ? `${a.value.target_count} selected`
  : { all: 'Everyone', employees: 'Employees', students: 'Students', parents: 'Parents' }[a.value.audience])

// ── Recipients datatable ────────────────────────────────────────────────────
const EMAIL_COLOR = { sent: 'green', failed: 'red', pending: 'amber', skipped: 'slate' }
const EMAIL_LABEL = { sent: 'Emailed', failed: 'Failed', pending: 'Queued', skipped: 'Not emailed' }
const TYPE_LABEL = { staff: 'Employee', student: 'Student', parent: 'Parent' }

const q = ref('')
const statusFilter = ref('')
const typeFilter = ref('')
const PER_PAGE = ref(15)
const page = ref(1)
const selected = ref([])

const filtered = computed(() => {
  const s = q.value.trim().toLowerCase()
  return props.recipients.filter(r =>
    (!statusFilter.value || r.status === statusFilter.value) &&
    (!typeFilter.value || r.type === typeFilter.value) &&
    (!s || `${r.name ?? ''} ${r.email ?? ''}`.toLowerCase().includes(s)))
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE.value, page.value * PER_PAGE.value))
watch([q, statusFilter, typeFilter], () => { page.value = 1 })

const statCards = computed(() => !props.stats ? [] : [
  { key: 'total', label: 'Recipients', value: props.stats.total, tone: 'text-slate-900' },
  { key: 'sent', label: 'Emailed', value: props.stats.sent, tone: 'text-success-700' },
  { key: 'failed', label: 'Failed', value: props.stats.failed, tone: props.stats.failed ? 'text-danger-600' : 'text-slate-400' },
  { key: 'pending', label: 'Queued', value: props.stats.pending, tone: props.stats.pending ? 'text-warning-700' : 'text-slate-400' },
  { key: 'skipped', label: 'No email', value: props.stats.skipped, tone: 'text-slate-500' },
  { key: 'read', label: 'Read in app', value: props.stats.read, tone: 'text-indigo-700' },
])

const typeChips = computed(() => Object.entries(props.stats?.by_type ?? {})
  .map(([k, n]) => `${n.toLocaleString('en-PH')} ${TYPE_LABEL[k].toLowerCase()}${n === 1 ? '' : 's'}`).join(' · '))

const fmtN = (n) => Number(n).toLocaleString('en-PH')
const pctSent = computed(() => props.stats?.total ? Math.round((props.stats.sent / props.stats.total) * 100) : 0)

function toggle(id) {
  selected.value = selected.value.includes(id) ? selected.value.filter(i => i !== id) : [...selected.value, id]
}
const pageAllSelected = computed(() => displayed.value.length > 0 && displayed.value.every(r => selected.value.includes(r.id)))
function togglePage() {
  const ids = displayed.value.map(r => r.id)
  selected.value = pageAllSelected.value
    ? selected.value.filter(i => !ids.includes(i))
    : [...new Set([...selected.value, ...ids])]
}

// ── Actions ─────────────────────────────────────────────────────────────────
const opts = { preserveScroll: true }

function resendOne(r) {
  router.post(route('announcements.recipients.resend', [a.value.id, r.id]), {}, opts)
}
function resendBulk(ids, text, onlyUnsent = false) {
  Swal.fire({ icon: 'question', title: 'Resend emails?', text, showCancelButton: true, confirmButtonText: 'Resend' })
    .then(res => {
      if (!res.isConfirmed) return
      router.post(route('announcements.recipients.resendBulk', a.value.id),
        { recipient_ids: ids, only_unsent: onlyUnsent },
        { ...opts, onSuccess: () => { selected.value = [] } })
    })
}
const unsentCount = computed(() => (props.stats?.failed ?? 0) + (props.stats?.pending ?? 0))

function confirmPublish() {
  Swal.fire({
    icon: 'question', title: 'Publish this announcement?',
    text: `"${a.value.title}" will notify and email ${audience.value.toLowerCase()}.`,
    showCancelButton: true, confirmButtonText: 'Publish',
  }).then(res => { if (res.isConfirmed) router.post(route('announcements.publish', a.value.id), {}, opts) })
}
function confirmDelete() {
  Swal.fire({
    icon: 'warning', title: 'Delete this announcement?', text: `"${a.value.title}" will be removed.`,
    showCancelButton: true, confirmButtonText: 'Delete', confirmButtonColor: '#dc2626',
  }).then(res => { if (res.isConfirmed) router.delete(route('announcements.destroy', a.value.id)) })
}

const editing = ref(false)
const lightbox = ref(false)
const TH = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider'
</script>

<template>
  <Head :title="a.title" />
  <AdminLayout :title="a.title">
    <div class="mx-auto max-w-5xl space-y-5">
      <Link :href="route('announcements.index')"
        class="inline-flex min-h-9 items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-indigo-600">
        <ArrowLeftIcon class="h-4 w-4" /> Announcements
      </Link>

      <FlashMessage :success="$page.props.flash?.success" :error="$page.props.errors?.email || $page.props.errors?.status" />

      <!-- Article -->
      <AppCard :padded="false">
        <img v-if="a.poster_path" :src="storageUrl(a.poster_path)" :alt="a.title"
          class="max-h-80 w-full cursor-zoom-in rounded-t-xl border-b border-slate-100 bg-slate-50 object-contain"
          @click="lightbox = true" />
        <div class="space-y-4 p-4 sm:p-6">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
              <div class="mb-2 flex flex-wrap items-center gap-1.5">
                <AppBadge :color="isDraft ? 'amber' : 'green'">{{ isDraft ? 'Draft' : 'Published' }}</AppBadge>
                <AppBadge v-if="canManage" :color="a.audience === 'all' ? 'indigo' : 'blue'">{{ audience }}</AppBadge>
              </div>
              <h1 class="font-heading break-words text-xl font-semibold text-slate-900 sm:text-2xl">{{ a.title }}</h1>
              <p class="mt-1 text-xs text-slate-400">
                {{ fmtDate(a.published_at) }}<template v-if="canManage && a.created_by"> · by {{ a.created_by }}</template>
              </p>
            </div>
            <div v-if="canManage" class="flex shrink-0 flex-wrap gap-2">
              <AppButton v-if="isDraft" @click="confirmPublish"><MegaphoneIcon class="h-4 w-4" /> Publish</AppButton>
              <AppButton variant="secondary" @click="editing = true"><PencilSquareIcon class="h-4 w-4" /> Edit</AppButton>
              <AppButton variant="secondary" aria-label="Delete announcement" @click="confirmDelete">
                <TrashIcon class="h-4 w-4 text-danger-600" />
              </AppButton>
            </div>
          </div>
          <p class="whitespace-pre-line break-words text-sm leading-relaxed text-slate-700">{{ a.body }}</p>
        </div>
      </AppCard>

      <!-- Delivery (managers) -->
      <template v-if="canManage && !isDraft">
        <div v-if="tracked" class="space-y-4">
          <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <div v-for="c in statCards" :key="c.key"
              class="rounded-xl bg-white p-3.5 ring-1 ring-slate-200/70">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">{{ c.label }}</p>
              <p class="mt-1 text-2xl font-semibold tabular-nums" :class="c.tone">{{ fmtN(c.value) }}</p>
            </div>
          </div>

          <AppCard :padded="false">
            <div class="space-y-3 border-b border-slate-100 p-4 sm:px-6">
              <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                  <h2 class="font-heading text-base font-semibold text-slate-900">Delivery</h2>
                  <p class="text-xs text-slate-400">{{ typeChips }} · {{ pctSent }}% emailed</p>
                </div>
                <div class="flex flex-wrap gap-2">
                  <AppButton v-if="selected.length" size="sm" variant="secondary"
                    @click="resendBulk(selected, `Resend to ${selected.length} selected recipient(s)?`)">
                    <ArrowPathIcon class="h-3.5 w-3.5" /> Resend selected ({{ selected.length }})
                  </AppButton>
                  <AppButton v-if="unsentCount" size="sm"
                    @click="resendBulk([], `Send to the ${unsentCount} recipient(s) who haven't been emailed (failed or queued).`, true)">
                    <ArrowPathIcon class="h-3.5 w-3.5" /> Send to unsent ({{ unsentCount }})
                  </AppButton>
                  <AppButton size="sm" variant="secondary"
                    @click="resendBulk([], `Re-email all ${fmtN(stats.total)} recipients? Those already emailed will get it again.`)">
                    Resend all
                  </AppButton>
                </div>
              </div>
              <div class="flex h-2 overflow-hidden rounded-full bg-slate-100">
                <div class="bg-success-500" :style="{ width: (stats.sent / stats.total) * 100 + '%' }" />
                <div class="bg-danger-600" :style="{ width: (stats.failed / stats.total) * 100 + '%' }" />
                <div class="bg-warning-500" :style="{ width: (stats.pending / stats.total) * 100 + '%' }" />
              </div>
              <div class="flex flex-col gap-2 sm:flex-row">
                <SearchInput v-model="q" placeholder="Search name or email..." class="w-full sm:w-64" />
                <select v-model="statusFilter"
                  class="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <option value="">All statuses</option>
                  <option v-for="(l, k) in EMAIL_LABEL" :key="k" :value="k">{{ l }}</option>
                </select>
                <select v-model="typeFilter"
                  class="min-h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <option value="">All recipient types</option>
                  <option v-for="(l, k) in TYPE_LABEL" :key="k" :value="k">{{ l }}</option>
                </select>
              </div>
            </div>

            <AppTable :card="false" :is-empty="displayed.length === 0">
              <template #head>
                <tr>
                  <th class="w-10 px-4 py-3">
                    <input type="checkbox" :checked="pageAllSelected" aria-label="Select page" @change="togglePage"
                      class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                  </th>
                  <th :class="TH">Recipient</th>
                  <th :class="TH + ' hidden md:table-cell'">Email</th>
                  <th :class="TH">Status</th>
                  <th :class="TH + ' hidden lg:table-cell'">Sent</th>
                  <th class="px-3 py-3"></th>
                </tr>
              </template>

              <tr v-for="r in displayed" :key="r.id" class="hover:bg-slate-50/60">
                <td class="px-4 py-3">
                  <input type="checkbox" :checked="selected.includes(r.id)" :aria-label="`Select ${r.name}`" @change="toggle(r.id)"
                    class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                </td>
                <td class="px-4 py-3">
                  <p class="text-sm font-medium text-slate-800">{{ r.name || '—' }}</p>
                  <p class="text-[11px] text-slate-400">{{ TYPE_LABEL[r.type] }}</p>
                </td>
                <td class="hidden md:table-cell px-4 py-3 text-xs text-slate-600 break-all">{{ r.email || '—' }}</td>
                <td class="px-4 py-3">
                  <AppBadge :color="EMAIL_COLOR[r.status] ?? 'slate'">{{ EMAIL_LABEL[r.status] ?? r.status }}</AppBadge>
                  <p v-if="r.error && (r.status === 'failed' || (r.status === 'skipped' && r.email))" class="mt-0.5 max-w-[220px] truncate text-[11px]"
                    :class="r.status === 'failed' ? 'text-danger-600' : 'text-slate-400'" :title="r.error">{{ r.error }}</p>
                </td>
                <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-500">{{ fmtDateTime(r.emailed_at) }}</td>
                <td class="px-3 py-3 text-right">
                  <button v-if="r.status !== 'sent' && r.status !== 'pending' && r.email" type="button"
                    class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-indigo-50 hover:text-indigo-600"
                    title="Resend email" aria-label="Resend email" @click="resendOne(r)">
                    <ArrowPathIcon class="h-4 w-4" />
                  </button>
                </td>
              </tr>

              <template #mobileCard>
                <div v-for="r in displayed" :key="r.id" class="flex items-start gap-3 p-4">
                  <input type="checkbox" :checked="selected.includes(r.id)" :aria-label="`Select ${r.name}`" @change="toggle(r.id)"
                    class="mt-1 h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                  <div class="min-w-0 flex-1">
                    <div class="flex items-start justify-between gap-2">
                      <p class="break-words text-sm font-medium text-slate-800">{{ r.name || '—' }}</p>
                      <AppBadge :color="EMAIL_COLOR[r.status] ?? 'slate'" class="shrink-0">{{ EMAIL_LABEL[r.status] ?? r.status }}</AppBadge>
                    </div>
                    <p class="text-[11px] text-slate-400">{{ TYPE_LABEL[r.type] }}<template v-if="r.emailed_at"> · {{ fmtDateTime(r.emailed_at) }}</template></p>
                    <p class="break-all text-xs text-slate-500">{{ r.email || 'No email on file' }}</p>
                    <p v-if="r.error && (r.status === 'failed' || (r.status === 'skipped' && r.email))" class="mt-0.5 break-words text-[11px]"
                      :class="r.status === 'failed' ? 'text-danger-600' : 'text-slate-400'">{{ r.error }}</p>
                    <button v-if="r.status !== 'sent' && r.status !== 'pending' && r.email" type="button"
                      class="mt-1.5 inline-flex min-h-9 items-center gap-1 text-xs font-medium text-indigo-600" @click="resendOne(r)">
                      <ArrowPathIcon class="h-3.5 w-3.5" /> Resend
                    </button>
                  </div>
                </div>
              </template>

              <template #empty><EmptyState title="No recipients match" subtitle="Try a different search or filter." /></template>

              <template #footer>
                <PaginationControl :current-page="page" :total-pages="totalPages" :total="filtered.length"
                  :per-page="PER_PAGE" :page-sizes="[15, 25, 50, 100]"
                  @prev="page--" @next="page++" @page="page = $event" @per-page="PER_PAGE = $event; page = 1" />
              </template>
            </AppTable>
          </AppCard>
        </div>

        <AppCard v-else>
          <p class="text-sm text-slate-500">
            This announcement was published before email tracking existed, so there is no per-recipient delivery record.
          </p>
        </AppCard>
      </template>
    </div>

    <div v-if="lightbox" class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" @click="lightbox = false">
      <img :src="storageUrl(a.poster_path)" class="max-h-full max-w-full rounded-lg" alt="" />
    </div>

    <AnnouncementFormModal v-if="canManage" :show="editing" :announcement="a" :employees="employees"
      :audience-counts="audienceCounts" @close="editing = false" />
  </AdminLayout>
</template>
