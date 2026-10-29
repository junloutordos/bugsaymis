<script setup>
import { computed, reactive, ref, watch, onBeforeUnmount } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import SlideOver from '@/Components/Access/SlideOver.vue'
import { ArrowDownTrayIcon, ChevronRightIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'
import SearchInput from '@/Components/SearchInput.vue'

const props = defineProps({
  entries: { type: Array, default: () => [] },
  pagination: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
})

const f = reactive({
  q: props.filters.q || '',
  actor_type: props.filters.actor_type || '',
  channel: props.filters.channel || '',
  category: props.filters.category || '',
  outcome: props.filters.outcome || '',
  from: props.filters.from || '',
  to: props.filters.to || '',
  sort: props.filters.sort || 'newest',
  per_page: String(props.filters.per_page || 25),
})

const params = () => {
  const p = {}
  for (const k of ['q', 'actor_type', 'channel', 'category', 'outcome', 'from', 'to']) if (f[k]) p[k] = f[k]
  if (f.sort !== 'newest') p.sort = f.sort
  if (f.per_page !== '25') p.per_page = f.per_page
  return p
}

const apply = () => router.get(route('reports.student_audit_logs'), params(), { preserveState: true, preserveScroll: true, replace: true })

watch(() => [f.actor_type, f.channel, f.category, f.outcome, f.from, f.to, f.sort, f.per_page], apply)

const isFiltered = computed(() => f.q || f.actor_type || f.channel || f.category || f.outcome || f.from || f.to)
const clearAll = () => Object.assign(f, { q: '', actor_type: '', channel: '', category: '', outcome: '', from: '', to: '' })
const exportUrl = computed(() => route('reports.student_audit_logs', { ...params(), export: 'csv' }))

const groups = computed(() => {
  const out = []
  for (const e of props.entries) {
    const last = out[out.length - 1]
    if (last && last.day === e.day) last.items.push(e)
    else out.push({ day: e.day, items: [e] })
  }
  return out
})

const dot = { auth: 'bg-slate-400', write: 'bg-blue-500', read: 'bg-slate-300' }
const categoryLabel = { auth: 'Sign in / account', write: 'Change', read: 'Viewed' }
const outcomeColor = { failed: 'orange', denied: 'red' }
const outcomeLabel = { failed: 'Failed', denied: 'Blocked' }
const time = (e) => e.when.split(' · ')[1]
const count = (n) => Number(n || 0).toLocaleString('en-PH')

const selected = ref(null)
const showTech = ref(false)
const open = (e) => { selected.value = e; showTech.value = false }
const detailRows = (e) => Object.entries(e.details || {}).map(([k, v]) => ({
  k: k.replace(/_/g, ' '),
  v: Array.isArray(v) ? v.join(', ') : typeof v === 'object' && v !== null ? JSON.stringify(v) : String(v),
}))
</script>

<template>
  <Head title="Student & Parent Audit Logs" />
  <AdminLayout title="Student & Parent Audit Logs">
    <AppPageHeader title="Student & Parent Audit Logs" subtitle="What students and parents did in the Student Portal and AtlasGo. Entries are permanent and cannot be edited or deleted.">
      <template #actions>
        <a :href="exportUrl" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
          <ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" /> CSV
        </a>
      </template>
    </AppPageHeader>

    <AppFilterBar :result-label="pagination.total !== undefined ? `${count(pagination.total)} entries` : null">
      <div class="min-w-[220px] flex-1">
        <span class="mb-1.5 block text-xs font-medium text-slate-600">Search</span>
        <SearchInput v-model="f.q" class="sm:!max-w-none" placeholder="Name, email, PISAY ID, action, IP…" @search="apply" />
      </div>
      <AppSelect v-model="f.actor_type" label="Who" placeholder="Anyone" class="w-36">
        <option value="student">Student</option>
        <option value="parent">Parent</option>
        <option value="guest">Not signed in</option>
      </AppSelect>
      <AppSelect v-model="f.channel" label="Where" placeholder="Anywhere" class="w-40">
        <option value="portal">Student Portal</option>
        <option value="atlasgo">AtlasGo</option>
      </AppSelect>
      <AppSelect v-model="f.category" label="Type" placeholder="Any" class="w-40">
        <option value="auth">Sign in / account</option>
        <option value="write">Change</option>
        <option value="read">Viewed</option>
      </AppSelect>
      <AppSelect v-model="f.outcome" label="Result" placeholder="Any" class="w-32">
        <option value="success">Succeeded</option>
        <option value="failed">Failed</option>
        <option value="denied">Blocked</option>
      </AppSelect>
      <div>
        <label class="mb-1.5 block text-xs font-medium text-slate-600" for="sal-from">From</label>
        <input id="sal-from" v-model="f.from" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <div>
        <label class="mb-1.5 block text-xs font-medium text-slate-600" for="sal-to">To</label>
        <input id="sal-to" v-model="f.to" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <template #actions>
        <AppSelect v-model="f.sort" :show-blank="false" class="w-36">
          <option value="newest">Newest first</option>
          <option value="oldest">Oldest first</option>
        </AppSelect>
        <AppButton v-if="isFiltered" variant="secondary" size="sm" @click="clearAll">Clear</AppButton>
      </template>
    </AppFilterBar>

    <div v-if="!entries.length" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <EmptyState title="No activity found" subtitle="Try a wider date range or clear the filters." />
    </div>

    <div v-else class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <section v-for="g in groups" :key="g.day">
        <h3 class="sticky top-0 z-[1] border-b border-slate-100 bg-slate-50/90 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500 backdrop-blur">{{ g.day }}</h3>
        <ul class="divide-y divide-slate-100">
          <li v-for="e in g.items" :key="e.id">
            <button type="button" class="flex w-full items-start gap-3 px-4 py-3 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="open(e)">
              <span :class="['mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full', dot[e.category] || dot.read]" :title="categoryLabel[e.category]" />
              <span class="min-w-0 flex-1">
                <span class="block text-sm text-slate-800">
                  <span class="font-semibold text-slate-900">{{ e.actor }}</span>
                  <span v-if="e.actor_type === 'parent'" class="text-slate-500"> (parent)</span>
                  {{ e.what }}
                </span>
                <span v-if="e.subject && e.actor_type === 'parent'" class="mt-0.5 block truncate text-xs text-slate-500">About {{ e.subject }}</span>
              </span>
              <span v-if="outcomeLabel[e.outcome]" class="shrink-0"><AppBadge :color="outcomeColor[e.outcome]">{{ outcomeLabel[e.outcome] }}</AppBadge></span>
              <span class="hidden shrink-0 sm:block"><AppBadge color="slate">{{ e.channel }}</AppBadge></span>
              <span class="w-20 shrink-0 text-right text-xs tabular-nums text-slate-400">{{ time(e) }}</span>
              <ChevronRightIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-300" aria-hidden="true" />
            </button>
          </li>
        </ul>
      </section>

      <div class="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-sm text-slate-600">
        <span>Showing {{ pagination.from }}–{{ pagination.to }} of {{ count(pagination.total) }}</span>
        <div class="flex items-center gap-2">
          <span class="text-xs text-slate-400">Page {{ pagination.current }} of {{ pagination.last }}</span>
          <AppButton v-if="pagination.prev" variant="secondary" size="sm" @click="router.visit(pagination.prev, { preserveState: true })">Previous</AppButton>
          <AppButton v-if="pagination.next" size="sm" @click="router.visit(pagination.next, { preserveState: true })">Next</AppButton>
        </div>
      </div>
    </div>

    <SlideOver :show="!!selected" :title="selected ? `${selected.actor} ${selected.what}` : ''" :subtitle="selected ? selected.when : ''" width="max-w-xl" @close="selected = null">
      <div v-if="selected" class="space-y-6">
        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
          <div><dt class="text-xs font-medium text-slate-500">Who</dt><dd class="mt-0.5 text-slate-900 capitalize">{{ selected.actor }} · {{ selected.actor_type === 'guest' ? 'not signed in' : selected.actor_type }}</dd></div>
          <div><dt class="text-xs font-medium text-slate-500">Where</dt><dd class="mt-0.5 text-slate-900">{{ selected.channel }}</dd></div>
          <div><dt class="text-xs font-medium text-slate-500">Type</dt><dd class="mt-0.5 text-slate-900">{{ categoryLabel[selected.category] }}</dd></div>
          <div><dt class="text-xs font-medium text-slate-500">Result</dt><dd class="mt-0.5 text-slate-900">{{ outcomeLabel[selected.outcome] || 'Succeeded' }}</dd></div>
          <div v-if="selected.subject" class="col-span-2"><dt class="text-xs font-medium text-slate-500">Student concerned</dt><dd class="mt-0.5 text-slate-900">{{ selected.subject }}</dd></div>
          <div v-if="selected.technical.record" class="col-span-2"><dt class="text-xs font-medium text-slate-500">Record</dt><dd class="mt-0.5 text-slate-900">{{ selected.technical.record }}</dd></div>
        </dl>

        <div v-if="detailRows(selected).length">
          <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Details</h4>
          <dl class="grid grid-cols-[8rem_1fr] gap-x-3 gap-y-2 rounded-lg bg-slate-50 p-3 text-sm">
            <template v-for="r in detailRows(selected)" :key="r.k">
              <dt class="text-slate-500 capitalize">{{ r.k }}</dt><dd class="break-words text-slate-800">{{ r.v }}</dd>
            </template>
          </dl>
          <p class="mt-2 text-xs text-slate-400">For privacy, only the names of the fields saved are recorded, not what was typed.</p>
        </div>

        <div>
          <button type="button" class="flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-700" @click="showTech = !showTech">
            <ChevronDownIcon :class="['h-3.5 w-3.5 transition-transform', showTech ? 'rotate-180' : '']" aria-hidden="true" /> Technical details
          </button>
          <dl v-if="showTech" class="mt-3 grid grid-cols-[7rem_1fr] gap-x-3 gap-y-2 rounded-lg bg-slate-50 p-3 text-xs">
            <dt class="text-slate-500">Entry number</dt><dd class="text-slate-800">{{ selected.id }}</dd>
            <dt class="text-slate-500">Action code</dt><dd class="break-all font-mono text-slate-800">{{ selected.technical.code }}</dd>
            <dt class="text-slate-500">Request</dt><dd class="text-slate-800">{{ selected.technical.method }} {{ selected.technical.status }}</dd>
            <dt class="text-slate-500">IP address</dt><dd class="text-slate-800">{{ selected.technical.ip || '—' }}</dd>
            <dt class="text-slate-500">Device</dt><dd class="break-all text-slate-800">{{ selected.technical.device || '—' }}</dd>
            <dt class="text-slate-500">App version</dt><dd class="text-slate-800">{{ selected.technical.app_version || '—' }}</dd>
            <dt class="text-slate-500">Page</dt><dd class="break-all text-slate-800">{{ selected.technical.page || '—' }}</dd>
          </dl>
        </div>
      </div>
    </SlideOver>
  </AdminLayout>
</template>
