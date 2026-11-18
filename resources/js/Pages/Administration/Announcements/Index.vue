<script setup>
import { computed, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import SearchInput from '@/Components/SearchInput.vue'
import AnnouncementFormModal from './AnnouncementFormModal.vue'
import { storageUrl } from '@/Composables/useStorage'
import Swal from 'sweetalert2'
import { MegaphoneIcon, PlusIcon, PhotoIcon, EnvelopeIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  announcements:  { type: Array, default: () => [] },
  employees:      { type: Array, default: () => [] },
  canManage:      { type: Boolean, default: false },
  audienceCounts: { type: Object, default: null },
})

// ── Filters, tabs & pagination ──────────────────────────────────────────────
const search = ref('')
const tab = ref('all') // all | published | draft | failed
const PER_PAGE = ref(15)
const currentPage = ref(1)

const counts = computed(() => ({
  all: props.announcements.length,
  published: props.announcements.filter(a => a.status === 'published').length,
  draft: props.announcements.filter(a => a.status === 'draft').length,
  failed: props.announcements.filter(a => a.email_counts?.failed > 0).length,
}))

const tabs = computed(() => {
  const t = [{ key: 'all', label: 'All' }]
  if (props.canManage) t.push({ key: 'published', label: 'Published' }, { key: 'draft', label: 'Drafts' })
  if (props.canManage && counts.value.failed) t.push({ key: 'failed', label: 'Email failures' })
  return t
})

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.announcements.filter(a => {
    if (tab.value === 'published' && a.status !== 'published') return false
    if (tab.value === 'draft' && a.status !== 'draft') return false
    if (tab.value === 'failed' && !(a.email_counts?.failed > 0)) return false
    return !q || `${a.title} ${a.body}`.toLowerCase().includes(q)
  })
})

const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE.value
  return filtered.value.slice(start, start + PER_PAGE.value)
})
watch([search, tab], () => { currentPage.value = 1 })

// ── Formatting ──────────────────────────────────────────────────────────────
const fmtDate = (d) => d
  ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  : null

function audienceLabel(a) {
  if (a.audience === 'specific') return `${a.target_count} selected`
  return { all: 'Everyone', employees: 'Employees', students: 'Students', parents: 'Parents' }[a.audience] ?? a.audience
}

const excerpt = (a) => (a.body.length > 110 ? a.body.slice(0, 110).trimEnd() + '…' : a.body)
const open = (a) => router.visit(route('announcements.show', a.id))

// ── Create / edit ───────────────────────────────────────────────────────────
const modal = ref(false)
const editing = ref(null)
function openForm(a = null) { editing.value = a; modal.value = true }

function confirmPublish(a) {
  const who = a.audience === 'specific' ? `${a.target_count} selected recipient(s)` : audienceLabel(a).toLowerCase()
  Swal.fire({
    icon: 'question',
    title: 'Publish this announcement?',
    text: `"${a.title}" will notify and email ${who}.`,
    showCancelButton: true,
    confirmButtonText: 'Publish',
  }).then((res) => {
    if (res.isConfirmed) router.post(route('announcements.publish', a.id), {}, { preserveScroll: true })
  })
}

function confirmDelete(a) {
  Swal.fire({
    icon: 'warning',
    title: 'Delete this announcement?',
    text: `"${a.title}" will be removed.`,
    showCancelButton: true,
    confirmButtonText: 'Delete',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (res.isConfirmed) router.delete(route('announcements.destroy', a.id), { preserveScroll: true })
  })
}

const pct = (n, t) => (t ? Math.round((n / t) * 100) : 0)
const TH = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider'
</script>

<template>
  <Head title="Announcements" />
  <AdminLayout title="Announcements">
    <div class="space-y-5">
      <AppPageHeader title="Announcements" subtitle="Campus announcements and advisories">
        <template #actions>
          <AppButton v-if="canManage" @click="openForm()">
            <PlusIcon class="h-4 w-4" /> New announcement
          </AppButton>
        </template>
      </AppPageHeader>

      <FlashMessage :success="$page.props.flash?.success" :error="$page.props.errors?.email || $page.props.errors?.status" />

      <AppFilterBar>
        <SearchInput v-model="search" placeholder="Search announcements..." class="w-full sm:w-72" />
        <div v-if="tabs.length > 1" class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-0.5">
          <button v-for="t in tabs" :key="t.key" type="button"
            class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-full border px-3.5 text-sm font-medium transition-colors"
            :class="tab === t.key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
            @click="tab = t.key">
            {{ t.label }}
            <span class="text-xs tabular-nums" :class="tab === t.key ? 'text-white/80' : 'text-slate-400'">{{ counts[t.key] }}</span>
          </button>
        </div>
      </AppFilterBar>

      <AppTable :is-empty="displayed.length === 0" :skeleton-cols="canManage ? 6 : 3">
        <template #head>
          <tr>
            <th :class="TH">Announcement</th>
            <th v-if="canManage" :class="TH + ' hidden md:table-cell'">Audience</th>
            <th v-if="canManage" :class="TH">Status</th>
            <th v-if="canManage" :class="TH + ' hidden md:table-cell'">Emailed</th>
            <th :class="TH + ' hidden lg:table-cell'">Published</th>
            <th class="px-3 py-3"></th>
          </tr>
        </template>

        <tr v-for="a in displayed" :key="a.id" class="cursor-pointer hover:bg-indigo-50/40" @click="open(a)">
          <td class="px-4 py-3">
            <div class="flex items-center gap-3">
              <div class="h-11 w-11 shrink-0 overflow-hidden rounded-lg border border-slate-100 bg-slate-50">
                <img v-if="a.poster_path" :src="storageUrl(a.poster_path)" alt="" class="h-full w-full object-cover" loading="lazy" />
                <PhotoIcon v-else class="m-3 h-5 w-5 text-slate-300" />
              </div>
              <div class="min-w-0 max-w-md">
                <p class="truncate text-sm font-medium text-slate-800">{{ a.title }}</p>
                <p class="truncate text-xs text-slate-400">{{ excerpt(a) }}</p>
              </div>
            </div>
          </td>
          <td v-if="canManage" class="hidden md:table-cell px-4 py-3">
            <AppBadge :color="a.audience === 'all' ? 'indigo' : 'blue'">{{ audienceLabel(a) }}</AppBadge>
          </td>
          <td v-if="canManage" class="px-4 py-3">
            <AppBadge :color="a.status === 'draft' ? 'amber' : 'green'" class="capitalize">{{ a.status }}</AppBadge>
          </td>
          <td v-if="canManage" class="hidden md:table-cell px-4 py-3">
            <span v-if="a.status === 'draft'" class="text-xs text-slate-400">—</span>
            <span v-else-if="!a.email_counts" class="text-xs text-slate-400" title="Published before email tracking">Not tracked</span>
            <div v-else class="w-40"
              :title="`${a.email_counts.sent} sent · ${a.email_counts.failed} failed · ${a.email_counts.pending} pending · ${a.email_counts.skipped} no email`">
              <div class="flex h-1.5 overflow-hidden rounded-full bg-slate-100">
                <div class="bg-success-500" :style="{ width: pct(a.email_counts.sent, a.email_counts.total) + '%' }" />
                <div class="bg-danger-600" :style="{ width: pct(a.email_counts.failed, a.email_counts.total) + '%' }" />
                <div class="bg-warning-500" :style="{ width: pct(a.email_counts.pending, a.email_counts.total) + '%' }" />
              </div>
              <p class="mt-1 flex items-center gap-2 text-[11px] font-medium tabular-nums">
                <span class="text-success-700">{{ a.email_counts.sent.toLocaleString('en-PH') }} / {{ a.email_counts.total.toLocaleString('en-PH') }}</span>
                <span v-if="a.email_counts.failed" class="text-danger-600">✕ {{ a.email_counts.failed }}</span>
                <span v-if="a.email_counts.pending" class="text-warning-700">… {{ a.email_counts.pending }}</span>
              </p>
            </div>
          </td>
          <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-500">
            {{ fmtDate(a.published_at) ?? 'Not yet published' }}
            <span v-if="canManage && a.created_by" class="block text-slate-400">by {{ a.created_by }}</span>
          </td>
          <td class="px-3 py-3 text-right whitespace-nowrap" @click.stop>
            <AppButton v-if="canManage && a.status === 'draft'" size="sm" @click="confirmPublish(a)">
              <MegaphoneIcon class="h-3.5 w-3.5" /> Publish
            </AppButton>
            <button v-else type="button" class="text-xs font-medium text-indigo-600" @click="open(a)">View →</button>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="a in displayed" :key="a.id" class="flex gap-3 p-4" @click="open(a)">
            <div class="h-14 w-14 shrink-0 overflow-hidden rounded-lg border border-slate-100 bg-slate-50">
              <img v-if="a.poster_path" :src="storageUrl(a.poster_path)" alt="" class="h-full w-full object-cover" loading="lazy" />
              <PhotoIcon v-else class="m-4 h-6 w-6 text-slate-300" />
            </div>
            <div class="min-w-0 flex-1 space-y-1.5">
              <p class="break-words text-sm font-medium text-slate-800">{{ a.title }}</p>
              <p class="line-clamp-2 text-xs text-slate-500">{{ a.body }}</p>
              <div class="flex flex-wrap items-center gap-1.5">
                <AppBadge v-if="canManage" :color="a.status === 'draft' ? 'amber' : 'green'" class="capitalize">{{ a.status }}</AppBadge>
                <AppBadge v-if="canManage" :color="a.audience === 'all' ? 'indigo' : 'blue'">{{ audienceLabel(a) }}</AppBadge>
                <span class="text-[11px] text-slate-400">{{ fmtDate(a.published_at) ?? 'Not yet published' }}</span>
              </div>
              <p v-if="canManage && a.email_counts" class="flex items-center gap-1 text-[11px] font-medium text-slate-500">
                <EnvelopeIcon class="h-3.5 w-3.5" />
                <span class="text-success-700">{{ a.email_counts.sent }}/{{ a.email_counts.total }} emailed</span>
                <span v-if="a.email_counts.failed" class="text-danger-600">· {{ a.email_counts.failed }} failed</span>
              </p>
              <div v-if="canManage && a.status === 'draft'" class="pt-1" @click.stop>
                <AppButton size="sm" @click="confirmPublish(a)"><MegaphoneIcon class="h-3.5 w-3.5" /> Publish</AppButton>
              </div>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState title="No announcements"
            :subtitle="canManage ? 'Create your first announcement to reach the campus.' : 'There are no announcements for you right now.'"
            :icon="MegaphoneIcon" />
        </template>

        <template #footer>
          <PaginationControl :current-page="currentPage" :total-pages="totalPages" :total="filtered.length"
            :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]"
            @prev="currentPage--" @next="currentPage++" @page="currentPage = $event"
            @per-page="PER_PAGE = $event; currentPage = 1" />
        </template>
      </AppTable>
    </div>

    <AnnouncementFormModal :show="modal" :announcement="editing" :employees="employees"
      :audience-counts="audienceCounts" @close="modal = false" />
  </AdminLayout>
</template>
