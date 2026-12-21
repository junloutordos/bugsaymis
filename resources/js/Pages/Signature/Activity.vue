<script setup>
import { ref, reactive, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppButton from '@/Components/AppButton.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ActivityDrawer from './ActivityDrawer.vue'
import Dropdown from '@/Components/Dropdown.vue'
import ReadingGuide from './ReadingGuide.vue'
import HowItWorksModal from './HowItWorksModal.vue'
import { METHODS, dateTime } from './format.js'
import { ArrowDownTrayIcon, ChevronDownIcon, DocumentTextIcon, TableCellsIcon, ShieldExclamationIcon, ShieldCheckIcon, FingerPrintIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  events:  { type: Object, required: true },
  stats:   { type: Object, required: true },
  filters: { type: Object, default: () => ({}) },
  modules: { type: Array, default: () => [] },
  subject: { type: Object, required: true },
  isOwn:   { type: Boolean, default: true },
  canLock: { type: Boolean, default: true },
  people:  { type: Array, default: () => [] },
})

const field = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500'
const form = reactive({ q: '', module: '', method: '', from: '', to: '', ...props.filters })
const selected = ref(null)
const person = ref(props.subject.id)

const params = () => Object.fromEntries(Object.entries(form).filter(([, v]) => v))
const pageUrl = () => (props.isOwn ? route('signature.activity') : route('signature.activity.user', props.subject.id))
const apply = () => router.get(pageUrl(), params(), { preserveState: true, replace: true })
const reset = () => { Object.keys(form).forEach(k => { form[k] = '' }); apply() }
const exportUrl = kind => {
  const name = { csv: 'export', pdf: 'pdf', xlsx: 'xlsx' }[kind]
  const base = props.isOwn ? route(`signature.activity.${name}`) : route(`signature.activity.user.${name}`, props.subject.id)
  const qs = new URLSearchParams(params()).toString()
  return qs ? `${base}?${qs}` : base
}
const EXPORTS = [
  { kind: 'pdf', label: 'PDF report', hint: 'For printing or filing', icon: DocumentTextIcon, newTab: true },
  { kind: 'xlsx', label: 'Excel workbook', hint: 'Every row, with filters noted', icon: TableCellsIcon },
  { kind: 'csv', label: 'CSV file', hint: 'Plain data for other tools', icon: ArrowDownTrayIcon },
]

// The page guide stays out of the way once someone has read it, but is one click from coming back.
const GUIDE_KEY = 'atlas.signatureActivity.guideHidden'
const guideHidden = ref(false)
try { guideHidden.value = localStorage.getItem(GUIDE_KEY) === '1' } catch { /* private mode: show it every time */ }
const setGuide = hidden => {
  guideHidden.value = hidden
  try { hidden ? localStorage.setItem(GUIDE_KEY, '1') : localStorage.removeItem(GUIDE_KEY) } catch { /* ignore */ }
}
const showHow = ref(false)
const activeCount = computed(() => Object.values(props.filters).filter(Boolean).length)
const openPerson = () => router.get(route('signature.activity.user', person.value))

const tiles = computed(() => [
  { label: 'Used this month', value: props.stats.this_month },
  { label: 'Documents signed', value: props.stats.documents },
  { label: 'Last used', value: props.stats.last_used_at ? dateTime(props.stats.last_used_at) : 'Never', small: true },
  { label: 'Signing status', value: props.stats.locked ? 'Locked' : 'Active', tone: props.stats.locked ? 'text-rose-600' : 'text-emerald-600' },
])

async function lock() {
  showHow.value = false
  const { isConfirmed } = await Swal.fire({
    icon: 'warning',
    title: 'Lock your digital signing?',
    text: 'Nothing can be signed in your name until you unlock it from Profile → Digital Signature. Also change your signature PIN and tell the MIS Office.',
    showCancelButton: true, confirmButtonText: 'Lock signing', cancelButtonText: 'Cancel',
  })
  if (isConfirmed) router.post(route('signature.activity.lock'), {}, { preserveScroll: true })
}
</script>

<template>
  <Head :title="isOwn ? 'My Signature Activity' : `Signature Activity — ${subject.name}`" />
  <AdminLayout title="Signature Activity">
    <div class="space-y-6">
      <AppPageHeader :title="isOwn ? 'My Signature Activity' : 'Signature Activity'" :subtitle="isOwn ? 'When, where and how your digital signature was used' : subject.name">
        <template #actions>
          <div class="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center">
            <Dropdown align="right" width="72" content-classes="py-1.5 bg-white">
              <template #trigger>
                <AppButton variant="secondary" class="w-full justify-center sm:w-auto" aria-haspopup="menu"><ArrowDownTrayIcon class="h-4 w-4" /> Export <ChevronDownIcon class="h-3.5 w-3.5 text-slate-400" /></AppButton>
              </template>
              <template #content>
                <a v-for="x in EXPORTS" :key="x.kind" :href="exportUrl(x.kind)" :target="x.newTab ? '_blank' : null" :rel="x.newTab ? 'noopener' : null"
                   class="flex items-start gap-3 px-4 py-2.5 hover:bg-slate-50 focus:bg-slate-50 focus:outline-none">
                  <component :is="x.icon" class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
                  <span class="min-w-0"><span class="block text-sm font-medium text-slate-900">{{ x.label }}</span><span class="block text-xs text-slate-500">{{ x.hint }}</span></span>
                </a>
                <p v-if="activeCount" class="border-t border-slate-100 px-4 pb-1 pt-2 text-xs text-slate-500">Your filters apply to every export.</p>
              </template>
            </Dropdown>
            <AppButton variant="secondary" class="justify-center" @click="showHow = true"><ShieldCheckIcon class="h-4 w-4 shrink-0" /> <span class="sm:hidden">How it works</span><span class="hidden sm:inline">How digital signing works</span></AppButton>
            <AppButton v-if="canLock && !stats.locked" variant="danger" class="col-span-2 justify-center sm:col-auto" @click="lock"><ShieldExclamationIcon class="h-4 w-4" /> This wasn't me</AppButton>
          </div>
        </template>
      </AppPageHeader>

      <ReadingGuide v-if="!guideHidden" :is-own="isOwn" @hide="setGuide(true)" @learn="showHow = true" />
      <p v-else class="-mt-3 text-sm text-slate-500">
        <button type="button" class="font-medium text-indigo-600 hover:text-indigo-700 focus:outline-none focus-visible:underline" @click="setGuide(false)">Show the page guide</button>
      </p>

      <div v-if="!isOwn" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        You are viewing <strong>{{ subject.name }}</strong>'s signature activity. This view is recorded in the audit log.
      </div>

      <div v-if="people.length" class="flex flex-wrap items-center gap-2">
        <label for="sig-person" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Employee</label>
        <select id="sig-person" v-model="person" :class="[field, 'w-full sm:w-80']" @change="openPerson">
          <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <dl class="grid grid-cols-2 divide-slate-100 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70 max-lg:divide-y lg:grid-cols-4 lg:divide-x">
        <div v-for="(t, i) in tiles" :key="t.label" :class="['px-5 py-4', i % 2 === 1 ? 'max-lg:border-l max-lg:border-slate-100' : '', i > 1 ? 'max-lg:border-t max-lg:border-slate-100' : '']">
          <dt class="text-sm text-slate-500">{{ t.label }}</dt>
          <dd :class="['mt-1 font-heading font-semibold tabular-nums', t.small ? 'text-base leading-7' : 'text-2xl', t.tone ?? 'text-indigo-900']">{{ t.value }}</dd>
        </div>
      </dl>

      <AppFilterBar :active-count="activeCount">
        <div class="relative w-full sm:w-64">
          <MagnifyingGlassIcon class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input v-model="form.q" type="search" aria-label="Search document or module" placeholder="Search document…" :class="[field, 'w-full pl-9']" @keyup.enter="apply" />
        </div>
        <select v-model="form.module" aria-label="Module" :class="field" @change="apply">
          <option value="">All modules</option>
          <option v-for="m in modules" :key="m" :value="m">{{ m }}</option>
        </select>
        <select v-model="form.method" aria-label="Method" :class="field" @change="apply">
          <option value="">All methods</option>
          <option v-for="(m, key) in METHODS" :key="key" :value="key">{{ m.label }}</option>
        </select>
        <input v-model="form.from" type="date" aria-label="From date" :class="field" @change="apply" />
        <input v-model="form.to" type="date" aria-label="To date" :class="field" @change="apply" />
        <AppButton v-if="activeCount" variant="secondary" size="sm" @click="reset">Clear</AppButton>
      </AppFilterBar>

      <AppTable :is-empty="!events.data.length">
        <template #head>
          <tr>
            <th v-for="h in ['Date & time', 'Document', 'Module', 'Method', 'Device / IP', 'Details']" :key="h" class="px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ h }}</th>
          </tr>
        </template>
        <tr v-for="e in events.data" :key="e.id" class="hover:bg-slate-50/70">
          <td class="whitespace-nowrap px-4 py-3 text-sm text-slate-700">{{ dateTime(e.occurred_at) }}</td>
          <td class="max-w-xs px-4 py-3 text-sm text-slate-900"><p class="truncate">{{ e.document_title || 'Authorised an action' }}</p></td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ e.module }}</td>
          <td class="px-4 py-3"><AppBadge :color="METHODS[e.method]?.color ?? 'slate'">{{ METHODS[e.method]?.label ?? e.method }}</AppBadge></td>
          <td class="px-4 py-3 text-xs text-slate-600">
            <p>{{ e.method === 'not_recorded' ? 'Not recorded' : e.device }}</p>
            <p v-if="e.ip_address" class="text-slate-400">{{ e.ip_address }}</p>
          </td>
          <td class="px-4 py-3"><AppActionCell><AppIconButton intent="view" @click="selected = e" /></AppActionCell></td>
        </tr>

        <template #mobileCard>
          <button v-for="e in events.data" :key="e.id" type="button" class="block w-full space-y-1.5 p-4 text-left" @click="selected = e">
            <div class="flex items-start justify-between gap-2">
              <span class="min-w-0 break-words text-sm font-medium text-slate-900">{{ e.document_title || 'Authorised an action' }}</span>
              <AppBadge :color="METHODS[e.method]?.color ?? 'slate'">{{ METHODS[e.method]?.label ?? e.method }}</AppBadge>
            </div>
            <p class="text-xs text-slate-600">{{ e.module }} · {{ dateTime(e.occurred_at) }}</p>
            <p class="text-xs text-slate-400">{{ e.method === 'not_recorded' ? 'Device not recorded' : e.device }}<template v-if="e.ip_address"> · {{ e.ip_address }}</template></p>
          </button>
        </template>

        <template #empty>
          <EmptyState title="No signature activity found" subtitle="Nothing matches these filters." :icon="FingerPrintIcon" />
        </template>
        <template #footer>
          <PaginationControl :links="events.links" :total="events.total" />
        </template>
      </AppTable>
    </div>

    <ActivityDrawer :event="selected" @close="selected = null" />
    <HowItWorksModal :show="showHow" :can-lock="canLock && !stats.locked" @close="showHow = false" @lock="lock" />
  </AdminLayout>
</template>
