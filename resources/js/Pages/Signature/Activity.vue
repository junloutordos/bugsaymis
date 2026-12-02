<script setup>
import { ref, reactive, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ActivityDrawer from './ActivityDrawer.vue'
import { METHODS, dateTime } from './format.js'
import { ArrowDownTrayIcon, PrinterIcon, ShieldExclamationIcon, FingerPrintIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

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
const exportUrl = computed(() => {
  const base = props.isOwn ? route('signature.activity.export') : route('signature.activity.user.export', props.subject.id)
  const qs = new URLSearchParams(params()).toString()
  return qs ? `${base}?${qs}` : base
})
const activeCount = computed(() => Object.values(props.filters).filter(Boolean).length)
const openPerson = () => router.get(route('signature.activity.user', person.value))
const printPage = () => window.print()

const tiles = computed(() => [
  { label: 'Used this month', value: props.stats.this_month },
  { label: 'Documents signed', value: props.stats.documents },
  { label: 'Last used', value: props.stats.last_used_at ? dateTime(props.stats.last_used_at) : 'Never', small: true },
  { label: 'Signing status', value: props.stats.locked ? 'Locked' : 'Active', tone: props.stats.locked ? 'text-rose-600' : 'text-emerald-600' },
])

async function lock() {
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
          <div class="flex flex-wrap gap-2 print:hidden">
            <AppButton as="a" variant="secondary" :href="exportUrl"><ArrowDownTrayIcon class="h-4 w-4" /> Export CSV</AppButton>
            <AppButton variant="secondary" @click="printPage"><PrinterIcon class="h-4 w-4" /> Print</AppButton>
            <AppButton v-if="canLock && !stats.locked" variant="danger" @click="lock"><ShieldExclamationIcon class="h-4 w-4" /> This wasn't me</AppButton>
          </div>
        </template>
      </AppPageHeader>

      <div v-if="!isOwn" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        You are viewing <strong>{{ subject.name }}</strong>'s signature activity. This view is recorded in the audit log.
      </div>

      <div v-if="people.length" class="flex flex-wrap items-center gap-2 print:hidden">
        <label for="sig-person" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Employee</label>
        <select id="sig-person" v-model="person" :class="[field, 'w-full sm:w-80']" @change="openPerson">
          <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div v-for="t in tiles" :key="t.label" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t.label }}</p>
          <p :class="['mt-1 font-heading font-semibold', t.small ? 'text-sm' : 'text-2xl', t.tone ?? 'text-slate-900']">{{ t.value }}</p>
        </div>
      </div>

      <AppFilterBar class="print:hidden" :active-count="activeCount">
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
          <td class="px-4 py-3"><AppButton size="sm" variant="secondary" @click="selected = e">View</AppButton></td>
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
  </AdminLayout>
</template>
