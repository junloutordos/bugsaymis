<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import CalendarGrid from '@/Components/Planning/CalendarGrid.vue'
import ChangeRequestDrawer from '@/Components/Planning/ChangeRequestDrawer.vue'
import ActivityBadge from '@/Components/Planning/ActivityBadge.vue'
import { KIND_LABEL, STATUS_META, peso, fmtDates } from '@/Composables/planningFormat.js'
import { ChevronLeftIcon, ChevronRightIcon, MagnifyingGlassIcon, CalendarDaysIcon, Cog6ToothIcon, BanknotesIcon, ListBulletIcon, Squares2X2Icon } from '@heroicons/vue/24/outline'

const props = defineProps({
  activities: Array, holidays: Array, schoolYears: Array, schoolYearId: Number, offices: Array, abilities: Object, pendingRequests: { type: Number, default: 0 },
})

const me = computed(() => usePage().props.auth?.user?.id)

// ── View state ───────────────────────────────────────────────────────────────
const view = ref(typeof window !== 'undefined' && window.innerWidth < 640 ? 'agenda' : 'month')
const month = ref(new Date(new Date().getFullYear(), new Date().getMonth(), 1))
const shift = (n) => { month.value = new Date(month.value.getFullYear(), month.value.getMonth() + n, 1) }
const monthLabel = computed(() => month.value.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }))

const q = ref('')
const kind = ref('')
const status = ref('')
const office = ref('')
const mine = ref(false)

const filtered = computed(() => {
  const needle = q.value.trim().toLowerCase()
  return props.activities.filter((a) =>
    (status.value ? a.status === status.value : a.status !== 'cancelled') &&
    (!kind.value || a.kind === kind.value) &&
    (!office.value || String(a.office_id) === office.value) &&
    (!mine.value || a.proponent_id === me.value) &&
    (!needle || a.title.toLowerCase().includes(needle) || (a.proponent_name ?? '').toLowerCase().includes(needle)))
})

const agenda = computed(() => {
  const groups = new Map()
  for (const a of filtered.value) {
    const first = [...a.dates].sort()[0]
    if (!first) continue
    const key = first.slice(0, 7)
    if (!groups.has(key)) groups.set(key, [])
    groups.get(key).push({ ...a, first })
  }
  return [...groups.entries()].sort(([x], [y]) => x.localeCompare(y)).map(([key, rows]) => ({
    key,
    label: new Date(key + '-01T00:00:00').toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }),
    rows: rows.sort((x, y) => x.first.localeCompare(y.first)),
  }))
})

const dayParts = (iso) => {
  const d = new Date(iso + 'T00:00:00')
  return { day: d.getDate(), wk: d.toLocaleDateString('en-PH', { weekday: 'short' }) }
}

// ── Detail ───────────────────────────────────────────────────────────────────
const detail = ref(null)
const showRequests = ref(false)
const dayList = ref(null)
function openDay(key) {
  dayList.value = { key, items: filtered.value.filter((a) => a.dates.includes(key)) }
}
const dayLabel = (key) => new Date(key + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })

function changeYear(id) { router.get(route('planning.calendar.index'), { school_year_id: id }, { preserveState: false }) }

// ── Live refresh: the server pings, we refetch through the normal (budget-gated) endpoint ──
const refresh = () => router.reload({ only: ['activities', 'holidays'], preserveScroll: true })
onMounted(() => window.Echo?.private('planning-calendar').listen('.calendar.updated', refresh))
onBeforeUnmount(() => window.Echo?.leave('planning-calendar'))
watch(() => props.schoolYearId, () => { month.value = new Date(new Date().getFullYear(), new Date().getMonth(), 1) })
</script>

<template>
  <Head title="Calendar of Activities" />
  <AdminLayout title="Calendar of Activities">
    <AppPageHeader title="Calendar of Activities" subtitle="Every programmed activity and competition for the school year, kept up to date as proposals are filed.">
      <template #actions>
        <AppButton v-if="abilities.budget" variant="secondary" :as="'link'" :href="route('planning.calendar.budget-report')" data-help="budget-report"><BanknotesIcon class="h-4 w-4" /> Budget report</AppButton>
        <AppButton v-if="abilities.manage" variant="secondary" :as="'link'" :href="route('planning.calendar.manage')" data-help="manage"><Cog6ToothIcon class="h-4 w-4" /> Manage calendar</AppButton>
      </template>
    </AppPageHeader>

    <button v-if="pendingRequests" type="button" class="mb-4 flex w-full items-center justify-between gap-3 rounded-xl bg-amber-50 px-4 py-3 text-left ring-1 ring-amber-200 transition hover:bg-amber-100/70" data-help="requests" @click="showRequests = true">
      <span class="text-sm font-medium text-amber-900">{{ pendingRequests }} date change {{ pendingRequests === 1 ? 'request needs' : 'requests need' }} your answer</span>
      <span class="text-sm font-semibold text-amber-800">Review</span>
    </button>

    <div class="mb-4 flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70" data-help="filters">
      <div class="relative min-w-[13rem] flex-1">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input v-model="q" type="search" placeholder="Search activity or proponent" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
      </div>
      <AppSelect :model-value="String(schoolYearId ?? '')" :show-blank="false" class="w-40" @update:model-value="changeYear">
        <option v-for="sy in schoolYears" :key="sy.id" :value="String(sy.id)">{{ sy.name }}{{ sy.is_current ? ' (current)' : '' }}</option>
      </AppSelect>
      <AppSelect v-model="kind" placeholder="All kinds" class="w-36"><option v-for="(l, k) in KIND_LABEL" :key="k" :value="k">{{ l }}</option></AppSelect>
      <AppSelect v-model="status" placeholder="Active" class="w-40"><option v-for="(m, k) in STATUS_META" :key="k" :value="k">{{ m.label }}</option></AppSelect>
      <AppSelect v-model="office" placeholder="All offices" class="w-44"><option v-for="o in offices" :key="o.id" :value="String(o.id)">{{ o.name }}</option></AppSelect>
      <label class="flex items-center gap-2 pb-2 text-sm text-slate-600"><input v-model="mine" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Mine</label>
    </div>

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
      <div v-if="view === 'month'" class="flex items-center gap-1.5">
        <button class="rounded-lg p-2 text-slate-500 ring-1 ring-slate-200 transition hover:bg-white hover:text-indigo-600" aria-label="Previous month" @click="shift(-1)"><ChevronLeftIcon class="h-4 w-4" /></button>
        <h2 class="min-w-[10.5rem] text-center text-base font-semibold text-slate-900">{{ monthLabel }}</h2>
        <button class="rounded-lg p-2 text-slate-500 ring-1 ring-slate-200 transition hover:bg-white hover:text-indigo-600" aria-label="Next month" @click="shift(1)"><ChevronRightIcon class="h-4 w-4" /></button>
        <button class="ml-1 rounded-lg px-3 py-2 text-sm font-medium text-indigo-600 hover:bg-indigo-50" @click="month = new Date(new Date().getFullYear(), new Date().getMonth(), 1)">Today</button>
      </div>
      <p v-else class="text-sm text-slate-500">{{ filtered.length }} {{ filtered.length === 1 ? 'entry' : 'entries' }}</p>

      <div class="inline-flex rounded-lg bg-slate-100 p-0.5" data-help="view-toggle" role="tablist">
        <button v-for="v in [{ k: 'month', l: 'Month', i: Squares2X2Icon }, { k: 'agenda', l: 'Agenda', i: ListBulletIcon }]" :key="v.k" role="tab" :aria-selected="view === v.k"
          :class="['inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition', view === v.k ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700']" @click="view = v.k">
          <component :is="v.i" class="h-4 w-4" /> {{ v.l }}
        </button>
      </div>
    </div>

    <div v-if="view === 'month'" class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" data-help="calendar">
      <CalendarGrid :month="month" :items="filtered" :holidays="holidays" @select="detail = $event" @day="openDay" />
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-slate-100 px-4 py-2.5 text-[11px] text-slate-500">
        <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-indigo-200"></span> Activity</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-purple-200"></span> Competition</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm border border-dashed border-amber-400 bg-amber-50"></span> Pending approval</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-blue-200"></span> Rescheduled</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-rose-200"></span> Holiday / suspension</span>
      </div>
    </div>

    <div v-else data-help="calendar" class="space-y-5">
      <EmptyState v-if="!agenda.length" :icon="CalendarDaysIcon" title="Nothing matches" subtitle="Try clearing a filter." class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" />
      <section v-for="g in agenda" :key="g.key">
        <h3 class="mb-2 px-1 text-xs font-semibold uppercase tracking-wider text-slate-500">{{ g.label }}</h3>
        <ul class="divide-y divide-slate-100 overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <li v-for="a in g.rows" :key="a.id">
            <button type="button" class="flex w-full items-center gap-4 px-4 py-3 text-left transition hover:bg-slate-50/70" @click="detail = a">
              <span class="flex w-12 shrink-0 flex-col items-center rounded-lg bg-slate-50 py-1.5 ring-1 ring-slate-100">
                <span class="text-lg font-semibold leading-none tabular-nums text-slate-900">{{ dayParts(a.first).day }}</span>
                <span class="mt-0.5 text-[10px] font-medium uppercase text-slate-400">{{ dayParts(a.first).wk }}</span>
              </span>
              <span class="min-w-0 flex-1">
                <span class="flex flex-wrap items-center gap-2">
                  <span class="truncate text-sm font-medium text-slate-900">{{ a.title }}</span>
                  <AppBadge v-if="a.kind === 'competition'" color="purple">Competition</AppBadge>
                  <ActivityBadge v-if="a.status !== 'programmed'" :status="a.status" />
                </span>
                <span class="mt-0.5 block truncate text-xs text-slate-500">{{ fmtDates(a.dates) }}<template v-if="a.proponent_name"> · {{ a.proponent_name }}</template></span>
              </span>
              <span v-if="a.budget !== undefined" class="hidden shrink-0 text-sm tabular-nums text-slate-600 sm:block">{{ peso(a.budget) }}</span>
            </button>
          </li>
        </ul>
      </section>
    </div>

    <ChangeRequestDrawer :show="showRequests" @close="showRequests = false" @changed="router.reload({ preserveScroll: true })" />

    <!-- Day list -->
    <AppModal :show="!!dayList" :title="dayList ? dayLabel(dayList.key) : ''" size="lg" @close="dayList = null">
      <ul v-if="dayList" class="divide-y divide-slate-100">
        <li v-for="a in dayList.items" :key="a.id">
          <button type="button" class="flex w-full items-center justify-between gap-3 py-2.5 text-left hover:text-indigo-700" @click="dayList = null; detail = a">
            <span class="text-sm font-medium text-slate-900">{{ a.title }}</span><ActivityBadge :status="a.status" />
          </button>
        </li>
      </ul>
    </AppModal>

    <!-- Detail -->
    <AppModal :show="!!detail" :title="detail?.title ?? ''" :subtitle="detail ? KIND_LABEL[detail.kind] : ''" size="md" @close="detail = null">
      <dl v-if="detail" class="space-y-3 text-sm">
        <div class="flex items-center justify-between gap-4"><dt class="text-slate-500">Status</dt><dd><ActivityBadge :status="detail.status" /></dd></div>
        <div class="flex justify-between gap-4"><dt class="text-slate-500">Date/s</dt><dd class="text-right font-medium text-slate-900">{{ fmtDates(detail.dates) }}</dd></div>
        <div v-if="detail.proponent_name" class="flex justify-between gap-4"><dt class="text-slate-500">Proponent</dt><dd class="text-slate-900">{{ detail.proponent_name }}</dd></div>
        <div v-if="detail.office_name" class="flex justify-between gap-4"><dt class="text-slate-500">Office</dt><dd class="text-slate-900">{{ detail.office_name }}</dd></div>
        <div v-if="detail.budget !== undefined" class="flex justify-between gap-4 border-t border-slate-100 pt-3"><dt class="text-slate-500">Programmed budget</dt><dd class="font-semibold tabular-nums text-slate-900">{{ peso(detail.budget) }}</dd></div>
        <p v-if="detail.allows_concurrent" class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">Other activities may share these dates.</p>
      </dl>
    </AppModal>
  </AdminLayout>
</template>
