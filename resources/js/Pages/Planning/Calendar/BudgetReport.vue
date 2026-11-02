<script setup>
import { computed, reactive } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ActivityBadge from '@/Components/Planning/ActivityBadge.vue'
import { TH, TH_C, TH_END, TD } from '@/Composables/useTableClasses'
import { KIND_LABEL, STATUS_META, peso, fmtDates } from '@/Composables/planningFormat.js'
import { ArrowDownTrayIcon, BanknotesIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ rows: Array, summary: Object, filters: Object, schoolYears: Array, offices: Array })

const f = reactive({
  school_year_id: String(props.filters.school_year_id ?? ''),
  office_id: props.filters.office_id ?? '',
  kind: props.filters.kind ?? '',
  status: props.filters.status ?? '',
})
const query = () => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''))
const apply = () => router.get(route('planning.calendar.budget-report'), query(), { preserveState: true, preserveScroll: true })
const exportUrl = computed(() => route('planning.calendar.budget-report.export', query()))

const cards = computed(() => [
  { label: 'On the calendar', value: props.summary.on_calendar, hint: `${props.summary.entries} entries` },
  { label: 'Pending approval', value: props.summary.pending, hint: 'Proposals logged, not yet approved' },
  { label: 'Net programmed', value: props.summary.net, hint: 'On the calendar + pending', strong: true },
  { label: 'Cancelled', value: props.summary.cancelled, hint: `${peso(props.summary.reallocated)} reassigned to proposals` },
])
</script>

<template>
  <Head title="Calendar Budget Report" />
  <AdminLayout title="Calendar Budget Report">
    <AppPageHeader title="Calendar Budget Report" subtitle="Programmed budget per activity and competition, what proposals have added, and what cancellations released.">
      <template #actions>
        <AppButton variant="secondary" :as="'a'" :href="exportUrl" data-help="export"><ArrowDownTrayIcon class="h-4 w-4" /> Export CSV</AppButton>
      </template>
    </AppPageHeader>

    <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4" data-help="summary">
      <div v-for="c in cards" :key="c.label" :class="['rounded-xl bg-white p-4 shadow-sm ring-1', c.strong ? 'ring-indigo-200' : 'ring-slate-200/70']">
        <p class="text-xs font-medium text-slate-500">{{ c.label }}</p>
        <p :class="['mt-1 text-xl font-semibold tabular-nums', c.strong ? 'text-indigo-700' : 'text-slate-900']">{{ peso(c.value) }}</p>
        <p class="mt-0.5 text-xs text-slate-400">{{ c.hint }}</p>
      </div>
    </div>

    <div class="mb-4 flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70" data-help="filters">
      <AppSelect v-model="f.school_year_id" :show-blank="false" class="w-60" @update:model-value="apply">
        <option v-for="sy in schoolYears" :key="sy.id" :value="String(sy.id)">{{ sy.name }}{{ sy.is_current ? ' · now' : '' }}</option>
      </AppSelect>
      <AppSelect v-model="f.kind" placeholder="All kinds" class="w-36" @update:model-value="apply"><option v-for="(l, k) in KIND_LABEL" :key="k" :value="k">{{ l }}</option></AppSelect>
      <AppSelect v-model="f.status" placeholder="All statuses" class="w-44" @update:model-value="apply"><option v-for="(m, k) in STATUS_META" :key="k" :value="k">{{ m.label }}</option></AppSelect>
      <AppSelect v-model="f.office_id" placeholder="All offices" class="w-60" @update:model-value="apply"><option v-for="o in offices" :key="o.id" :value="String(o.id)">{{ o.name }}</option></AppSelect>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" data-help="table">
      <div class="overflow-x-auto">
        <table v-stack-table class="min-w-full divide-y divide-slate-100">
          <thead class="bg-slate-50/80">
            <tr>
              <th :class="TH">Activity / Competition</th><th :class="TH">Date/s</th><th :class="TH">Office</th>
              <th :class="TH_END">Budget</th><th :class="TH_END">Available</th><th :class="TH_C">Winnings</th><th :class="TH_C">Status</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in rows" :key="r.id" :class="['hover:bg-slate-50/60', r.status === 'cancelled' && 'opacity-60']">
              <td :class="TD">
                <span class="font-medium text-slate-900" :class="r.status === 'cancelled' && 'line-through'">{{ r.title }}</span>
                <AppBadge v-if="r.kind === 'competition'" color="purple" class="ml-2">Competition</AppBadge>
                <p v-if="r.proponent_name" class="text-xs text-slate-400">{{ r.proponent_name }}</p>
              </td>
              <td :class="TD + ' whitespace-nowrap'">{{ fmtDates(r.dates) }}</td>
              <td :class="TD">{{ r.office_name ?? '—' }}</td>
              <td :class="TD + ' text-right tabular-nums'">{{ peso(r.budget) }}</td>
              <td :class="TD + ' text-right tabular-nums text-slate-500'">{{ peso(r.budget_remaining) }}</td>
              <td :class="TD + ' text-center text-xs text-slate-500'">
                <template v-if="r.competitions">{{ r.competitions }} record{{ r.competitions === 1 ? '' : 's' }} · {{ r.awards }} award{{ r.awards === 1 ? '' : 's' }}</template><template v-else>—</template>
              </td>
              <td :class="TD + ' text-center'"><ActivityBadge :status="r.status" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <EmptyState v-if="!rows.length" :icon="BanknotesIcon" title="No entries match" subtitle="Change the filters to see more of the calendar." />
    </div>
  </AdminLayout>
</template>
