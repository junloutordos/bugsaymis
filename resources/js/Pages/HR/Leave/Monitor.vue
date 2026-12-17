<script setup>
import { computed, ref, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import LeaveTimeline from '@/Components/Leave/LeaveTimeline.vue'
import RecallModal from '@/Components/Leave/RecallModal.vue'
import { fmtDates, fmtDay } from '@/Composables/leaveTimeline.js'
import { MagnifyingGlassIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  scope: Object, today: String, filters: Object, days: Array, kpis: Object, rows: Array, recalls: Object, options: Object,
  divisions_breakdown: { type: Array, default: null },
})

const flash = computed(() => usePage().props.flash || {})
const isCampus = computed(() => props.scope.type === 'campus')

// ── Tabs ────────────────────────────────────────────────────────────────
const tab = ref(props.recalls.pending.length && !props.rows.length ? 'recalls' : 'leave')
const tabs = computed(() => [
  { key: 'leave', label: 'On leave & upcoming', count: props.rows.length },
  { key: 'recalls', label: 'Recalls', count: props.recalls.pending.length || null, countTone: 'amber' },
  ...(props.divisions_breakdown ? [{ key: 'divisions', label: 'By division' }] : []),
])

// ── Filters (server-side; chiefs can never widen their scope) ───────────────
const f = ref({ division_id: props.filters.division_id ?? '', leave_type_id: props.filters.leave_type_id ?? '', q: props.filters.q ?? '', from: props.filters.from })
let timer
function apply(immediate = true) {
  clearTimeout(timer)
  const go = () => router.get(route('hr.leave.monitor'), Object.fromEntries(Object.entries(f.value).filter(([, v]) => v !== '' && v != null)), { preserveState: true, preserveScroll: true, replace: true, only: ['rows', 'filters', 'days'] })
  immediate ? go() : (timer = setTimeout(go, 300))
}
watch(() => f.value.q, () => apply(false))
const moveWindow = (n) => { const d = new Date(`${f.value.from}T00:00:00`); d.setDate(d.getDate() + n); f.value.from = d.toLocaleDateString('en-CA'); apply() }
const backToToday = () => { f.value.from = props.today; apply() }
const clearFilters = () => { f.value = { division_id: '', leave_type_id: '', q: '', from: props.today }; apply() }
const filtered = computed(() => !!(f.value.division_id || f.value.leave_type_id || f.value.q))
const pickDivision = (id) => { f.value.division_id = String(id); tab.value = 'leave'; apply() }

// ── Recall (chief) ───────────────────────────────────────────────────────
const recallRow = ref(null)
const recallLeave = computed(() => recallRow.value && {
  name: recallRow.value.name, type_name: recallRow.value.type_name, recall_url: recallRow.value.recall_url,
  dates: recallRow.value.dates.filter((d) => d >= props.today),
})

// ── Decide (Director) / withdraw (chief) ───────────────────────────────────
const deciding = ref(null) // { recall, action }
const remarks = ref('')
const busy = ref(false)
const decideErrors = ref({})
const openDecide = (recall, action) => { deciding.value = { recall, action }; remarks.value = ''; decideErrors.value = {} }
const remarksLeft = computed(() => Math.max(0, 10 - remarks.value.trim().length))
function submitDecision() {
  busy.value = true
  router.post(deciding.value.recall.decide_url, { action: deciding.value.action, remarks: remarks.value.trim() }, {
    preserveScroll: true,
    onSuccess: () => { deciding.value = null },
    onError: (e) => { decideErrors.value = e },
    onFinish: () => { busy.value = false },
  })
}
const withdraw = (r) => router.post(r.withdraw_url, {}, { preserveScroll: true })

const STATUS = { recommended: ['amber', 'Awaiting decision'], approved: ['green', 'Approved'], rejected: ['red', 'Declined'], withdrawn: ['slate', 'Withdrawn'] }
const kpiCards = computed(() => [
  { label: 'On leave today', value: props.kpis.on_leave_today, hint: 'approved leave covering today' },
  { label: 'Starting in 7 days', value: props.kpis.starting_7_days, hint: 'leave beginning after today' },
  { label: 'Recalls awaiting action', value: props.kpis.recalls_pending, hint: isCampus.value ? 'for the Campus Director' : 'in your division', tone: props.kpis.recalls_pending ? 'amber' : '' },
  { label: 'Recalled this month', value: props.kpis.recalled_this_month, hint: 'approved this month' },
])
const dayLabel = (iso) => fmtDay(iso, { weekday: 'short', month: 'short', day: 'numeric' })
</script>

<template>
  <Head title="Leave Monitor" />
  <AdminLayout title="Leave Monitor">
    <div class="space-y-6">
      <AppPageHeader title="Leave Monitor" :subtitle="`${scope.label} · who is out, who is coming up, and recalls for exigency of service`" />

      <div v-if="flash.success" class="rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700" role="status">{{ flash.success }}</div>
      <div v-if="flash.warning" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">{{ flash.warning }}</div>

      <!-- KPIs -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div v-for="k in kpiCards" :key="k.label" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ k.label }}</p>
          <p class="mt-1.5 text-3xl font-semibold tabular-nums" :class="k.tone === 'amber' ? 'text-amber-700' : 'text-slate-900'">{{ k.value }}</p>
          <p class="mt-0.5 text-xs text-slate-400">{{ k.hint }}</p>
        </div>
      </div>

      <AppTabs v-model="tab" :tabs="tabs" variant="pills" />

      <!-- ── Leave ─────────────────────────────────────────────────────── -->
      <section v-show="tab === 'leave'" class="space-y-4">
        <div class="flex flex-col gap-2 lg:flex-row lg:items-end">
          <div class="relative flex-1">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <input v-model="f.q" type="search" placeholder="Search employee" aria-label="Search employee"
              class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div v-if="isCampus" class="lg:w-52">
            <AppSelect v-model="f.division_id" placeholder="All divisions" @update:modelValue="apply()">
              <option v-for="d in options.divisions" :key="d.id" :value="String(d.id)">{{ d.acronym || d.division_name }}</option>
            </AppSelect>
          </div>
          <div class="lg:w-52">
            <AppSelect v-model="f.leave_type_id" placeholder="All leave types" @update:modelValue="apply()">
              <option v-for="t in options.types" :key="t.id" :value="String(t.id)">{{ t.name }}</option>
            </AppSelect>
          </div>
          <div class="flex items-center gap-1.5">
            <AppButton variant="secondary" size="sm" aria-label="Previous weeks" @click="moveWindow(-14)">‹</AppButton>
            <AppButton variant="secondary" size="sm" :disabled="f.from === today" @click="backToToday">Today</AppButton>
            <AppButton variant="secondary" size="sm" aria-label="Next weeks" @click="moveWindow(14)">›</AppButton>
            <AppButton v-if="filtered" variant="ghost" size="sm" @click="clearFilters">Clear</AppButton>
          </div>
        </div>

        <EmptyState v-if="!rows.length" title="No approved leave in this window" :subtitle="filtered ? 'Try clearing the filters.' : 'Nobody in your view is on approved leave for these dates.'" />

        <template v-else>
          <!-- Desktop timeline -->
          <div class="hidden sm:block">
            <LeaveTimeline :rows="rows" :days="days" :today="today" @recall="recallRow = $event" />
            <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-500">
              <span class="inline-flex items-center gap-1.5"><i class="h-2.5 w-4 rounded bg-indigo-200" /> Vacation / Force</span>
              <span class="inline-flex items-center gap-1.5"><i class="h-2.5 w-4 rounded bg-slate-300" /> Sick</span>
              <span class="inline-flex items-center gap-1.5"><i class="h-2.5 w-4 rounded bg-teal-200" /> Other</span>
              <span class="inline-flex items-center gap-1.5"><i class="h-2.5 w-4 rounded border border-red-300" style="background: repeating-linear-gradient(135deg, #fecaca 0 3px, #fff 3px 6px)" /> Recalled</span>
            </div>
          </div>

          <!-- Phone: one card per person -->
          <ul class="space-y-2 sm:hidden">
            <li v-for="r in rows" :key="r.id" class="rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <a :href="r.show_url" class="block truncate text-sm font-semibold text-slate-900">{{ r.name }}</a>
                  <p class="text-xs text-slate-500">{{ r.division }} · {{ r.type_name }}</p>
                </div>
                <AppBadge v-if="r.open_recall" color="amber">Recall pending</AppBadge>
              </div>
              <div class="mt-2 flex flex-wrap gap-1.5">
                <span v-for="d in r.window_dates" :key="d" class="rounded-md bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700" :class="d === today ? 'ring-1 ring-indigo-400' : ''">{{ dayLabel(d) }}</span>
                <span v-for="d in r.recalled_dates" :key="'r' + d" class="rounded-md border border-red-200 bg-red-50 px-2 py-0.5 text-xs text-red-700 line-through">{{ dayLabel(d) }}</span>
              </div>
              <AppButton v-if="r.can_recall && !r.open_recall" class="mt-3" block size="sm" variant="secondary" @click="recallRow = r">Recall for exigency of service</AppButton>
            </li>
          </ul>
        </template>
      </section>

      <!-- ── Recalls ───────────────────────────────────────────────────── -->
      <section v-show="tab === 'recalls'" class="space-y-6">
        <div>
          <h2 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Awaiting decision</h2>
          <EmptyState v-if="!recalls.pending.length" title="No recalls waiting" subtitle="Recommended recalls appear here for the Campus Director." />
          <ul v-else class="space-y-3">
            <li v-for="r in recalls.pending" :key="r.id" class="rounded-xl border border-amber-200 bg-white p-4 shadow-sm">
              <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <p class="text-sm font-semibold text-slate-900">{{ r.employee }} <span class="font-normal text-slate-500">· {{ r.division }} · {{ r.type_name }}</span></p>
                  <p class="text-xs text-slate-500">{{ r.recall_no }} · recommended by {{ r.recommended_by }}</p>
                </div>
                <p class="text-sm font-medium text-slate-800">{{ fmtDates(r.dates) }}</p>
              </div>
              <p class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700"><span class="mb-0.5 block text-[11px] font-semibold uppercase tracking-wide text-slate-400">Exigency of service</span>{{ r.exigency }}</p>
              <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:justify-end">
                <AppButton v-if="r.can_withdraw" variant="secondary" size="sm" @click="withdraw(r)">Withdraw</AppButton>
                <template v-if="r.can_decide">
                  <AppButton variant="secondary" size="sm" @click="openDecide(r, 'reject')">Decline</AppButton>
                  <AppButton size="sm" @click="openDecide(r, 'approve')">Approve recall</AppButton>
                </template>
              </div>
            </li>
          </ul>
        </div>

        <div>
          <h2 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">History</h2>
          <EmptyState v-if="!recalls.history.length" title="No past recalls" />
          <ul v-else class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white shadow-sm">
            <li v-for="r in recalls.history" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
              <div class="min-w-0">
                <p class="truncate font-medium text-slate-800">{{ r.employee }} · {{ fmtDates(r.dates) }}</p>
                <p class="text-xs text-slate-500">{{ r.recall_no }} · {{ r.decided_by ? `decided by ${r.decided_by}` : 'withdrawn' }}<template v-if="r.status === 'approved'"> · {{ r.credits_restored }} day(s) restored</template></p>
              </div>
              <div class="flex items-center gap-2">
                <AppBadge v-if="r.acknowledged_at" color="green">Acknowledged</AppBadge>
                <AppBadge :color="STATUS[r.status]?.[0]">{{ STATUS[r.status]?.[1] }}</AppBadge>
                <a v-if="r.memo_url" :href="r.memo_url" target="_blank" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-800"><DocumentTextIcon class="h-4 w-4" />Memo</a>
              </div>
            </li>
          </ul>
        </div>
      </section>

      <!-- ── By division (campus) ──────────────────────────────────────── -->
      <section v-if="divisions_breakdown" v-show="tab === 'divisions'">
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
          <table class="w-full text-sm">
            <thead class="border-b border-slate-200 bg-slate-50/70 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
              <tr><th class="px-4 py-2.5">Division</th><th class="px-4 py-2.5 text-right">On leave today</th><th class="px-4 py-2.5 text-right">Starting in 7 days</th><th class="px-4 py-2.5 text-right">Recalls pending</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="d in divisions_breakdown" :key="d.id" class="cursor-pointer hover:bg-slate-50" tabindex="0" @click="pickDivision(d.id)" @keyup.enter="pickDivision(d.id)">
                <td class="px-4 py-2.5 font-medium text-slate-800">{{ d.name }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ d.on_leave_today }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ d.upcoming_7 }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums" :class="d.recalls_pending ? 'font-semibold text-amber-700' : ''">{{ d.recalls_pending }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </div>

    <RecallModal :show="!!recallRow" :leave="recallLeave" @close="recallRow = null" />

    <AppModal :show="!!deciding" :title="deciding?.action === 'approve' ? 'Approve this recall?' : 'Decline this recall?'" size="md" @close="deciding = null">
      <div v-if="deciding" class="space-y-4">
        <p class="text-sm text-slate-600">
          <template v-if="deciding.action === 'approve'">The recalled dates are removed from {{ deciding.recall.employee }}'s leave and their credits restored. A recall memorandum is issued.</template>
          <template v-else>The leave stays as approved. {{ deciding.recall.recommended_by }} is told why.</template>
        </p>
        <AppTextarea v-model="remarks" :label="deciding.action === 'approve' ? 'Remarks' : 'Reason'" :rows="3" required :error="decideErrors.remarks || decideErrors.dates || decideErrors.recall" />
        <p class="text-xs text-slate-400">{{ remarksLeft ? `${remarksLeft} more character${remarksLeft === 1 ? '' : 's'} needed` : 'Ready' }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="deciding = null">Keep open</AppButton>
        <AppButton :variant="deciding?.action === 'approve' ? 'primary' : 'danger'" :disabled="remarksLeft > 0 || busy" :loading="busy" @click="submitDecision">
          {{ deciding?.action === 'approve' ? 'Approve recall' : 'Decline recall' }}
        </AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
