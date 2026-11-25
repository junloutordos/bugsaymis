<script setup>
// ALP Notices register: every memo / suspension / advisory posted to ALP clubs, for coordinators, the DSA Chief and
// auditors. Filters run on the server so the printable PDF always matches what is on screen.
import { computed, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import AlpNoticeCard from '@/Components/ALP/AlpNoticeCard.vue'
import { DocumentArrowDownIcon, MagnifyingGlassIcon, MegaphoneIcon } from '@heroicons/vue/24/outline'
import { CATEGORIES } from '@/Utils/alpNotice'

const props = defineProps({
  rows: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  schoolYears: { type: Array, default: () => [] },
  clubs: { type: Array, default: () => [] },
})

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
          <AppSelect :model-value="f.school_year_id" :show-blank="false" aria-label="School year" class="min-w-40" @update:model-value="changeYear">
            <option v-for="y in schoolYears" :key="y.id" :value="y.id">{{ y.name }}</option>
          </AppSelect>
          <AppButton as="a" :href="pdfHref" target="_blank" variant="secondary">
            <DocumentArrowDownIcon class="h-4 w-4" /> Download PDF
          </AppButton>
        </template>
      </AppPageHeader>

      <AppFilterBar>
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
        <AlpNoticeCard v-for="n in shown" :key="n.id" :notice="n" :show-clubs="true" />
        <nav v-if="totalPages > 1" class="flex items-center justify-between pt-2 text-sm text-slate-600" aria-label="Pagination">
          <AppButton variant="secondary" size="sm" :disabled="page === 1" @click="page--">Previous</AppButton>
          <span>Page {{ page }} of {{ totalPages }}</span>
          <AppButton variant="secondary" size="sm" :disabled="page === totalPages" @click="page++">Next</AppButton>
        </nav>
      </div>
      <div v-else class="rounded-2xl border border-dashed border-slate-200 bg-white">
        <EmptyState :title="filtered ? 'No notices match these filters' : 'No notices posted yet'" :icon="MegaphoneIcon"
          :subtitle="filtered ? 'Try a different club, type or date range.' : 'Notices posted by the ALP Coordinator appear here.'" />
      </div>
    </div>
  </AdminLayout>
</template>
