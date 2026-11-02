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
  options: { type: Object, default: () => ({}) },
})

const f = reactive({
  q: props.filters.q || '',
  who: props.filters.who || 'people',
  category: props.filters.category || '',
  module: props.filters.module || '',
  user_id: props.filters.user_id ? String(props.filters.user_id) : '',
  from: props.filters.from || '',
  to: props.filters.to || '',
  sort: props.filters.sort || 'newest',
  per_page: String(props.filters.per_page || 25),
  show_routine: !!props.filters.show_routine,
  guard_activity: !!props.filters.guard_activity,
  guard_id: props.filters.guard_id ? String(props.filters.guard_id) : '',
  kiosk_device_id: props.filters.kiosk_device_id ? String(props.filters.kiosk_device_id) : '',
})

const whoOptions = [
  { value: 'people', label: 'People' },
  { value: 'system', label: 'Automatic' },
  { value: 'all', label: 'Everyone' },
]

const showMore = ref(!!(f.guard_activity || f.guard_id || f.kiosk_device_id))

const params = () => {
  const p = {}
  if (f.q) p.q = f.q
  if (f.who !== 'people') p.who = f.who
  if (f.category) p.category = f.category
  if (f.module) p.module = f.module
  if (f.user_id) p.user_id = f.user_id
  if (f.from) p.from = f.from
  if (f.to) p.to = f.to
  if (f.sort !== 'newest') p.sort = f.sort
  if (f.per_page !== '25') p.per_page = f.per_page
  if (f.show_routine) p.show_routine = 1
  if (f.guard_activity) p.guard_activity = 1
  if (f.guard_id) p.guard_id = f.guard_id
  if (f.kiosk_device_id) p.kiosk_device_id = f.kiosk_device_id
  return p
}

const apply = () => router.get(route('reports.audit_logs'), params(), { preserveState: true, preserveScroll: true, replace: true })

watch(() => [f.who, f.category, f.module, f.user_id, f.from, f.to, f.sort, f.per_page, f.show_routine, f.guard_activity, f.guard_id, f.kiosk_device_id], apply)

const isFiltered = computed(() =>
  f.q || f.who !== 'people' || f.category || f.module || f.user_id || f.from || f.to || f.show_routine || f.guard_activity || f.guard_id || f.kiosk_device_id)

function clearAll() {
  Object.assign(f, { q: '', who: 'people', category: '', module: '', user_id: '', from: '', to: '', show_routine: false, guard_activity: false, guard_id: '', kiosk_device_id: '' })
}

const exportUrl = (format) => route('reports.audit_logs', { ...params(), export: format })

// Group the page by day, keeping the server's order.
const groups = computed(() => {
  const out = []
  for (const e of props.entries) {
    const last = out[out.length - 1]
    if (last && last.day === e.day) last.items.push(e)
    else out.push({ day: e.day, items: [e] })
  }
  return out
})

const dot = {
  green: 'bg-emerald-500', blue: 'bg-blue-500', red: 'bg-red-500', indigo: 'bg-indigo-500',
  orange: 'bg-orange-500', slate: 'bg-slate-400',
}

const time = (e) => e.when.split(' · ')[1]
const peopleCount = (n) => Number(n || 0).toLocaleString('en-PH')

const selected = ref(null)
const showTech = ref(false)
const open = (e) => { selected.value = e; showTech.value = false }
const close = () => { selected.value = null }

const firstChange = (e) => e.changes?.[0]
const changeLine = (c) => (c.before !== null && c.before !== undefined ? `${c.field}: ${c.before} → ${c.after}` : `${c.field}: ${c.after}`)
</script>

<template>
  <Head title="Audit Logs" />
  <AdminLayout title="Audit Logs">
    <AppPageHeader title="Audit Logs" subtitle="A plain-language record of who did what in the system, and when">
      <template #actions>
        <a :href="exportUrl('xlsx')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
          <ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" /> Excel
        </a>
        <a :href="exportUrl('csv')" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
          <ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" /> CSV
        </a>
      </template>
    </AppPageHeader>

    <AppFilterBar :result-label="pagination.total !== undefined ? `${peopleCount(pagination.total)} activities` : null">
      <div class="min-w-[220px] flex-1">
        <span class="mb-1.5 block text-xs font-medium text-slate-600">Search</span>
        <SearchInput v-model="f.q" class="sm:!max-w-none" placeholder="Name, action, or record…" @search="apply" />
      </div>
      <div>
        <span class="mb-1.5 block text-xs font-medium text-slate-600">Show activity by</span>
        <div class="inline-flex rounded-lg bg-slate-100 p-0.5" role="group" aria-label="Who">
          <button v-for="o in whoOptions" :key="o.value" type="button"
            :class="['rounded-md px-3 py-1.5 text-sm font-medium transition-colors', f.who === o.value ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
            @click="f.who = o.value">{{ o.label }}</button>
        </div>
      </div>
      <AppSelect v-model="f.user_id" label="Person" placeholder="Anyone" class="w-44">
        <option v-for="u in options.users" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
      </AppSelect>
      <AppSelect v-model="f.category" label="Type of action" placeholder="Any" class="w-40">
        <option v-for="c in options.categories" :key="c.value" :value="c.value">{{ c.label }}</option>
      </AppSelect>
      <AppSelect v-model="f.module" label="Module" placeholder="Any" class="w-48">
        <option v-for="m in options.modules" :key="m" :value="m">{{ m }}</option>
      </AppSelect>
      <div>
        <label class="mb-1.5 block text-xs font-medium text-slate-600" for="audit-from">From</label>
        <input id="audit-from" v-model="f.from" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <div>
        <label class="mb-1.5 block text-xs font-medium text-slate-600" for="audit-to">To</label>
        <input id="audit-to" v-model="f.to" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <template #actions>
        <button type="button" class="flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-700" @click="showMore = !showMore">
          <ChevronDownIcon :class="['h-3.5 w-3.5 transition-transform', showMore ? 'rotate-180' : '']" aria-hidden="true" /> More options
        </button>
        <AppButton v-if="isFiltered" variant="secondary" size="sm" @click="clearAll">Clear</AppButton>
      </template>
    </AppFilterBar>

    <div v-if="showMore" class="-mt-2 mb-5 flex flex-wrap items-end gap-x-4 gap-y-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
      <label class="flex items-center gap-2 text-sm text-slate-600">
        <input v-model="f.show_routine" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        Include routine saves (changes to the "last updated" time only)
      </label>
      <label class="flex items-center gap-2 text-sm text-slate-600">
        <input v-model="f.guard_activity" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        Security guard activity only
      </label>
      <AppSelect v-model="f.guard_id" placeholder="All guards" class="w-44">
        <option v-for="g in options.guards" :key="g.id" :value="String(g.id)">{{ g.name }}</option>
      </AppSelect>
      <AppSelect v-model="f.kiosk_device_id" placeholder="All kiosk devices" class="w-48">
        <option v-for="d in options.kioskDevices" :key="d.id" :value="String(d.id)">{{ d.name }}</option>
      </AppSelect>
      <AppSelect v-model="f.sort" :show-blank="false" label="Order" class="w-40">
        <option value="newest">Newest first</option>
        <option value="oldest">Oldest first</option>
      </AppSelect>
      <AppSelect v-model="f.per_page" :show-blank="false" label="Per page" class="w-28">
        <option value="25">25</option>
        <option value="50">50</option>
        <option value="100">100</option>
      </AppSelect>
    </div>

    <div v-if="!entries.length" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <EmptyState title="No activity found" subtitle="Try a wider date range, or switch to Everyone to include automatic activity." />
    </div>

    <div v-else class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <section v-for="g in groups" :key="g.day">
        <h3 class="sticky top-0 z-[1] border-b border-slate-100 bg-slate-50/90 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500 backdrop-blur">{{ g.day }}</h3>
        <ul class="divide-y divide-slate-100">
          <li v-for="e in g.items" :key="e.id">
            <button type="button" class="flex w-full items-start gap-3 px-4 py-3 text-left hover:bg-slate-50 focus:outline-none focus-visible:bg-slate-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500" @click="open(e)">
              <span :class="['mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full', dot[e.color] || dot.slate]" :title="e.category_label" />
              <span class="min-w-0 flex-1">
                <span class="block text-sm text-slate-800">
                  <span class="font-semibold text-slate-900">{{ e.actor }}</span>
                  {{ e.what.charAt(0).toLowerCase() + e.what.slice(1) }}
                </span>
                <span v-if="firstChange(e)" class="mt-0.5 block truncate text-xs text-slate-500">
                  {{ changeLine(firstChange(e)) }}<template v-if="e.changes.length > 1"> · +{{ e.changes.length - 1 + (e.changes_more || 0) }} more</template>
                </span>
              </span>
              <span class="hidden shrink-0 sm:block"><AppBadge color="slate">{{ e.module }}</AppBadge></span>
              <span class="w-16 shrink-0 text-right text-xs tabular-nums text-slate-400">{{ time(e) }}</span>
              <ChevronRightIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-300" aria-hidden="true" />
            </button>
          </li>
        </ul>
      </section>

      <div class="flex items-center justify-between border-t border-slate-100 px-4 py-3 text-sm text-slate-600">
        <span>Showing {{ pagination.from }}–{{ pagination.to }} of {{ peopleCount(pagination.total) }}</span>
        <div class="flex items-center gap-2">
          <span class="text-xs text-slate-400">Page {{ pagination.current }} of {{ pagination.last }}</span>
          <AppButton v-if="pagination.prev" variant="secondary" size="sm" @click="router.visit(pagination.prev, { preserveState: true })">Previous</AppButton>
          <AppButton v-if="pagination.next" size="sm" @click="router.visit(pagination.next, { preserveState: true })">Next</AppButton>
        </div>
      </div>
    </div>

    <SlideOver :show="!!selected" :title="selected?.what || ''" :subtitle="selected ? `${selected.actor} · ${selected.when}` : ''" width="max-w-xl" @close="close">
      <div v-if="selected" class="space-y-6">
        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
          <div><dt class="text-xs font-medium text-slate-500">Who</dt><dd class="mt-0.5 text-slate-900">{{ selected.actor }}</dd></div>
          <div><dt class="text-xs font-medium text-slate-500">When</dt><dd class="mt-0.5 text-slate-900">{{ selected.when }}</dd></div>
          <div><dt class="text-xs font-medium text-slate-500">Type of action</dt><dd class="mt-0.5"><AppBadge :color="selected.color === 'slate' ? 'slate' : selected.color">{{ selected.category_label }}</AppBadge></dd></div>
          <div><dt class="text-xs font-medium text-slate-500">Module</dt><dd class="mt-0.5 text-slate-900">{{ selected.module }}</dd></div>
          <div v-if="selected.target.id" class="col-span-2">
            <dt class="text-xs font-medium text-slate-500">Record</dt>
            <dd class="mt-0.5 text-slate-900 first-letter:uppercase">{{ selected.target.type }}<template v-if="selected.target.name"> — {{ selected.target.name }}</template> <span class="text-slate-400">(#{{ selected.target.id }})</span></dd>
          </div>
        </dl>

        <div v-if="selected.changes.length">
          <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">
            {{ selected.changes_kind === 'changed' ? 'What changed' : selected.changes_kind === 'added' ? 'What was recorded' : 'What was removed' }}
          </h4>
          <div class="overflow-hidden rounded-lg ring-1 ring-slate-200">
            <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
              <thead class="bg-slate-50 text-left text-xs text-slate-500">
                <tr>
                  <th class="px-3 py-2 font-medium">Field</th>
                  <th v-if="selected.changes_kind !== 'added'" class="px-3 py-2 font-medium">Before</th>
                  <th v-if="selected.changes_kind !== 'removed'" class="px-3 py-2 font-medium">{{ selected.changes_kind === 'changed' ? 'After' : 'Value' }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="c in selected.changes" :key="c.field">
                  <td class="px-3 py-2 font-medium text-slate-700">{{ c.field }}</td>
                  <td v-if="selected.changes_kind !== 'added'" class="break-words px-3 py-2 text-slate-500">{{ c.before }}</td>
                  <td v-if="selected.changes_kind !== 'removed'" class="break-words px-3 py-2 text-slate-900">{{ c.after }}</td>
                </tr>
              </tbody>
            </table></div>
          </div>
          <p v-if="selected.changes_more" class="mt-2 text-xs text-slate-400">+{{ selected.changes_more }} more fields not shown. Export to see everything.</p>
        </div>
        <p v-else class="text-sm text-slate-500">No field-level details were recorded for this activity.</p>

        <div>
          <button type="button" class="flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-700" @click="showTech = !showTech">
            <ChevronDownIcon :class="['h-3.5 w-3.5 transition-transform', showTech ? 'rotate-180' : '']" aria-hidden="true" /> Technical details
          </button>
          <dl v-if="showTech" class="mt-3 grid grid-cols-[7rem_1fr] gap-x-3 gap-y-2 rounded-lg bg-slate-50 p-3 text-xs">
            <dt class="text-slate-500">Entry number</dt><dd class="text-slate-800">{{ selected.id }}</dd>
            <dt class="text-slate-500">Action code</dt><dd class="break-all font-mono text-slate-800">{{ selected.technical.code }}</dd>
            <template v-if="selected.technical.model"><dt class="text-slate-500">Data type</dt><dd class="break-all font-mono text-slate-800">{{ selected.technical.model }}</dd></template>
            <dt class="text-slate-500">IP address</dt><dd class="text-slate-800">{{ selected.technical.ip || '—' }}</dd>
            <dt class="text-slate-500">Device</dt><dd class="text-slate-800">{{ selected.technical.device || '—' }}</dd>
            <dt class="text-slate-500">Page</dt><dd class="break-all text-slate-800">{{ selected.technical.url || '—' }}</dd>
          </dl>
        </div>
      </div>
    </SlideOver>
  </AdminLayout>
</template>
