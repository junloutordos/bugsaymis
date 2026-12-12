<script setup>
// ALP Notices register: every memo / suspension / advisory posted to ALP clubs, for coordinators, the DSA Chief and
// auditors. Filters run on the server so the printable PDF always matches what is on screen.
import { computed, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AlpNoticeCard from '@/Components/ALP/AlpNoticeCard.vue'
import AlpNoticeComposer from '@/Components/ALP/AlpNoticeComposer.vue'
import { notifySuccess, promptReason } from '@/Composables/useConfirm'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { DocumentArrowDownIcon, MagnifyingGlassIcon, MegaphoneIcon, PlusIcon, PencilSquareIcon, ArchiveBoxIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { CATEGORIES } from '@/Utils/alpNotice'

const props = defineProps({
  rows: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  schoolYears: { type: Array, default: () => [] },
  clubs: { type: Array, default: () => [] },
  canPost: { type: Boolean, default: false },
  canPostToAll: { type: Boolean, default: false },
  postableClubs: { type: Array, default: () => [] },
})

const { showError } = useErrorHandler()

// ── Posting from the register: the ALP Coordinator reaches all or chosen clubs without opening each one ─────
const composer = ref({ show: false, editing: null })
const openNew = () => { composer.value = { show: true, editing: null } }
const openEdit = (n) => { composer.value = { show: true, editing: n } }
const reload = () => router.reload({ only: ['rows'], preserveScroll: true })
const canManage = (n) => props.canPost && (props.canPostToAll || n.clubs.every((c) => props.postableClubs.some((p) => p.id === c.id)))

async function archive(n) {
  const reason = await promptReason({
    title: 'Archive this notice?', text: 'It disappears from members’ view but stays on record for the audit.',
    label: 'Reason', placeholder: 'e.g. Superseded by Memo 113', confirmText: 'Archive', minLength: 3, destructive: true,
  })
  if (!reason) return
  try {
    await axios.post(`/cid/alp/notices/${n.id}/archive`, { reason })
    notifySuccess('Notice archived')
    reload()
  } catch (e) {
    showError(e, { fallback: 'Could not archive the notice.' })
  }
}

async function destroy(n) {
  const reason = await promptReason({
    title: 'Delete this notice?', text: 'It is removed for everyone, including members. The record is kept for the audit.',
    label: 'Reason', placeholder: 'e.g. Posted by mistake', confirmText: 'Delete', minLength: 3, destructive: true,
  })
  if (!reason) return
  try {
    await axios.delete(`/cid/alp/notices/${n.id}`, { data: { reason } })
    notifySuccess('Notice deleted')
    reload()
  } catch (e) {
    showError(e, { fallback: 'Could not delete the notice.' })
  }
}

const f = ref({
  school_year_id: props.filters.school_year_id ?? '',
  cycle_id: props.filters.cycle_id ?? '',
  category: props.filters.category ?? '',
  status: props.filters.status ?? '',
  q: props.filters.q ?? '',
  from: props.filters.from ?? '',
  to: props.filters.to ?? '',
})

const clean = () => Object.fromEntries(Object.entries(f.value).filter(([, v]) => v !== '' && v != null))
const apply = () => router.get(route('alp.notices.index'), clean(), { preserveState: true, preserveScroll: true, replace: true })

let timer = null
watch(() => f.value.q, () => { clearTimeout(timer); timer = setTimeout(apply, 350) })
// A different school year has different clubs: drop the club filter with it.
const changeYear = (id) => { f.value.school_year_id = id; f.value.cycle_id = ''; apply() }
const pick = (key, value) => { f.value[key] = value; apply() }
const reset = () => { f.value = { ...f.value, cycle_id: '', category: '', status: '', q: '', from: '', to: '' }; apply() }
const filtered = computed(() => Object.keys(clean()).some((k) => k !== 'school_year_id'))

const pdfHref = computed(() => route('alp.notices.pdf', clean()))

const PER_PAGE = 15
const page = ref(1)
watch(() => props.rows, () => { page.value = 1 })
const totalPages = computed(() => Math.max(1, Math.ceil(props.rows.length / PER_PAGE)))
const shown = computed(() => props.rows.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))

const FIELD = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25'
</script>

<template>
  <Head title="ALP Notices" />
  <AdminLayout title="ALP Notices">
    <div class="space-y-6">
      <AppPageHeader
        title="Notices register"
        subtitle="Memos, class suspensions and advisories posted to ALP clubs, with their attachments, for the record."
        :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: 'Notices' }]"
      >
        <template #actions>
          <AppButton v-if="canPost" data-help="alp-notice-new" @click="openNew"><PlusIcon class="h-4 w-4" /> New notice</AppButton>
          <AppSelect :model-value="f.school_year_id" :show-blank="false" aria-label="School year" class="min-w-40" @update:model-value="changeYear">
            <option v-for="y in schoolYears" :key="y.id" :value="y.id">{{ y.name }}</option>
          </AppSelect>
          <AppButton data-help="alp-notice-pdf" as="a" :href="pdfHref" target="_blank" variant="secondary">
            <DocumentArrowDownIcon class="h-4 w-4" /> Download PDF
          </AppButton>
        </template>
      </AppPageHeader>

      <AppFilterBar data-help="alp-notice-filters">
        <div class="relative w-full sm:w-64">
          <MagnifyingGlassIcon class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input v-model="f.q" type="search" placeholder="Search title or memo no." :class="[FIELD, 'pl-9']" />
        </div>
        <select :value="f.cycle_id" :class="[FIELD, 'sm:w-auto']" aria-label="Club" @change="pick('cycle_id', $event.target.value)">
          <option value="">All clubs</option>
          <option v-for="c in clubs" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
        <select :value="f.category" :class="[FIELD, 'sm:w-auto']" aria-label="Type" @change="pick('category', $event.target.value)">
          <option value="">All types</option>
          <option v-for="c in CATEGORIES" :key="c.value" :value="c.value">{{ c.label }}</option>
        </select>
        <select :value="f.status" :class="[FIELD, 'sm:w-auto']" aria-label="Status" @change="pick('status', $event.target.value)">
          <option value="">Active and archived</option>
          <option value="published">Active</option>
          <option value="archived">Archived</option>
        </select>
        <div class="flex w-full items-center gap-2 sm:w-auto">
          <input :value="f.from" type="date" :class="FIELD" aria-label="From date" @change="pick('from', $event.target.value)" />
          <span class="text-xs text-slate-400">to</span>
          <input :value="f.to" type="date" :class="FIELD" aria-label="To date" @change="pick('to', $event.target.value)" />
        </div>
        <button v-if="filtered" type="button" class="text-sm font-medium text-indigo-600 hover:text-indigo-700" @click="reset">Clear filters</button>
      </AppFilterBar>

      <p class="text-sm text-slate-500">{{ rows.length }} notice{{ rows.length === 1 ? '' : 's' }}</p>

      <div v-if="shown.length" class="space-y-3">
        <AlpNoticeCard v-for="n in shown" :key="n.id" :notice="n" :show-clubs="true">
          <template v-if="canManage(n)" #actions>
            <template v-if="n.status !== 'archived'">
              <AppIconButton label="Edit notice" @click="openEdit(n)"><PencilSquareIcon class="h-4 w-4" /></AppIconButton>
              <AppIconButton label="Archive notice" @click="archive(n)"><ArchiveBoxIcon class="h-4 w-4" /></AppIconButton>
            </template>
            <AppIconButton label="Delete notice" variant="danger" @click="destroy(n)"><TrashIcon class="h-4 w-4" /></AppIconButton>
          </template>
        </AlpNoticeCard>
        <nav v-if="totalPages > 1" class="flex items-center justify-between pt-2 text-sm text-slate-600" aria-label="Pagination">
          <AppButton variant="secondary" size="sm" :disabled="page === 1" @click="page--">Previous</AppButton>
          <span>Page {{ page }} of {{ totalPages }}</span>
          <AppButton variant="secondary" size="sm" :disabled="page === totalPages" @click="page++">Next</AppButton>
        </nav>
      </div>
      <div v-else class="rounded-2xl border border-dashed border-slate-200 bg-white">
        <EmptyState :title="filtered ? 'No notices match these filters' : 'No notices posted yet'" :icon="MegaphoneIcon"
          :subtitle="filtered ? 'Try a different club, type or date range.' : canPost ? 'Post the first memo or class suspension.' : 'Notices posted by the ALP Coordinator appear here.'">
          <AppButton v-if="canPost && !filtered" class="mt-4" @click="openNew"><PlusIcon class="h-4 w-4" /> New notice</AppButton>
        </EmptyState>
      </div>

      <AlpNoticeComposer :show="composer.show" :editing="composer.editing" :school-year-id="Number(f.school_year_id)" :clubs="postableClubs" :can-post-to-all="canPostToAll"
        @close="composer.show = false" @saved="reload" />
    </div>
  </AdminLayout>
</template>
