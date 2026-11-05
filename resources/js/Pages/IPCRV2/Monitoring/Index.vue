<script setup>
import { computed, ref } from "vue"
import { Head, router } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppCard from "@/Components/AppCard.vue"
import AppSelect from "@/Components/AppSelect.vue"
import SearchInput from "@/Components/SearchInput.vue"
import EmptyState from "@/Components/EmptyState.vue"
import PaginationControl from "@/Components/PaginationControl.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import { UsersIcon, ArrowDownTrayIcon } from "@heroicons/vue/24/outline"

const props = defineProps({
  rows: Object,
  summary: Object,
  filters: Object,
  periods: Array,
  divisions: { type: Array, default: () => [] },
  scopeLabel: String,
  campusWide: Boolean,
  rollup: { type: Array, default: () => [] },
})

const view = ref("people") // people | units
const reportHref = computed(() => route("ipcr-v2-monitoring.report", Object.fromEntries(Object.entries({ ...props.filters, attention: null }).filter(([, v]) => v !== null && v !== undefined && v !== ""))))
const seg = (g, k) => (g.total ? (g[k] / g.total) * 100 : 0)

const search = ref(props.filters.search ?? "")

const go = (patch = {}) => {
  const next = { ...props.filters, search: search.value || null, ...patch }
  Object.keys(next).forEach((k) => (next[k] === null || next[k] === "" || next[k] === undefined) && delete next[k])
  router.get(route("ipcr-v2-monitoring.index"), next, { preserveState: true, preserveScroll: true, replace: true })
}

const tiles = computed(() => [
  { key: "high", label: "Needs attention", value: props.summary.high, dot: "bg-danger-600" },
  { key: "watch", label: "Keep an eye on", value: props.summary.watch, dot: "bg-warning-500" },
  { key: "ok", label: "On track", value: props.summary.ok, dot: "bg-success-600" },
  { key: null, label: "All ratees", value: props.summary.total, dot: null },
])

const attentionLabel = { high: "Needs attention", watch: "Keep an eye on", ok: "On track" }
const attentionPill = {
  high: "bg-danger-50 text-danger-600",
  watch: "bg-warning-50 text-warning-700",
  ok: "bg-success-50 text-success-700",
}
const edge = { high: "border-l-danger-600", watch: "border-l-warning-500", ok: "border-l-transparent" }

const pct = (r) => (r.items ? Math.round((r.items_with_entries / r.items) * 100) : 0)

const ago = (days) => {
  if (days === null || days === undefined) return null
  if (days === 0) return "Today"
  if (days === 1) return "Yesterday"
  if (days < 60) return `${days} days ago`
  return `${Math.round(days / 30)} months ago`
}

const fmtDate = (d) =>
  d ? new Date(d).toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" }) : null

const sources = (r) =>
  [
    r.entries ? `${r.entries} ${r.entries === 1 ? "entry" : "entries"}` : null,
    r.submissions ? `${r.submissions} ${r.submissions === 1 ? "submission" : "submissions"}` : null,
    r.committee_posts ? `${r.committee_posts} committee ${r.committee_posts === 1 ? "post" : "posts"}` : null,
  ].filter(Boolean).join(" · ")

const open = (r) => router.get(route("ipcr-v2-monitoring.show", r.id))
</script>

<template>
  <Head title="Progress Monitoring" />
  <AdminLayout title="Progress Monitoring">
    <AppPageHeader title="Progress Monitoring" :subtitle="scopeLabel">
      <template #actions>
        <a :href="reportHref" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3.5 py-2 text-sm font-medium text-slate-700 ring-1 ring-slate-200 hover:ring-slate-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <ArrowDownTrayIcon class="h-4 w-4" /> Report (PDF)
        </a>
      </template>
    </AppPageHeader>

    <!-- Summary: tiles double as the attention filter -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-5">
      <button
        v-for="t in tiles"
        :key="t.label"
        type="button"
        class="text-left rounded-xl bg-white px-5 py-4 shadow-sm ring-1 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        :class="(filters.attention ?? null) === t.key ? 'ring-2 ring-indigo-500' : 'ring-slate-200/70 hover:ring-slate-300'"
        @click="go({ attention: t.key, page: undefined })"
      >
        <div class="flex items-center gap-2 text-xs font-medium text-slate-600">
          <span v-if="t.dot" class="h-1.5 w-1.5 rounded-full" :class="t.dot" aria-hidden="true"></span>
          {{ t.label }}
        </div>
        <div class="mt-1.5 font-heading text-3xl font-semibold tracking-tight text-indigo-900 tabular-nums">{{ t.value }}</div>
      </button>
    </div>

    <div v-if="rollup.length" class="mb-4 flex gap-6 border-b border-slate-200" role="tablist">
      <button v-for="t in [{ k: 'people', l: 'Employees' }, { k: 'units', l: campusWide ? 'Divisions' : 'Units' }]" :key="t.k" type="button" role="tab" :aria-selected="view === t.k"
        class="-mb-px border-b-2 px-0.5 pb-2.5 text-sm font-medium transition-colors focus:outline-none focus-visible:text-indigo-700"
        :class="view === t.k ? 'border-indigo-600 text-indigo-900' : 'border-transparent text-slate-500 hover:text-slate-700'"
        @click="view = t.k">{{ t.l }}</button>
    </div>

    <AppCard v-if="view === 'units' && rollup.length" :padded="false">
      <div class="max-sm:overflow-x-auto">
        <table v-stack-table class="w-full">
          <thead>
            <tr class="text-left">
              <th class="px-5 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ campusWide ? "Division" : "Unit" }}</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide text-right">Ratees</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide w-64">Progress</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide text-right">Reports overdue</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide text-right">Milestones overdue</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide text-right">No activity yet</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="g in rollup" :key="g.label">
              <td class="px-5 py-3.5 text-sm font-semibold text-indigo-900">{{ g.label }}</td>
              <td class="px-4 py-3.5 text-sm text-slate-700 text-right tabular-nums">{{ g.total }}</td>
              <td class="px-4 py-3.5">
                <div class="flex items-center gap-3">
                  <div class="flex h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100" role="img" :aria-label="`${g.ok} on track, ${g.watch} to watch, ${g.high} need attention`">
                    <div class="bg-success-600" :style="{ width: seg(g, 'ok') + '%' }"></div>
                    <div class="bg-warning-500" :style="{ width: seg(g, 'watch') + '%' }"></div>
                    <div class="bg-danger-600" :style="{ width: seg(g, 'high') + '%' }"></div>
                  </div>
                  <span class="w-20 text-right text-xs text-slate-600 tabular-nums">{{ g.pct_ok }}% on track</span>
                </div>
                <p v-if="g.high || g.watch" class="mt-1 text-xs text-slate-500 tabular-nums"><template v-if="g.high"><span class="text-danger-600">{{ g.high }} need attention</span></template><template v-if="g.high && g.watch"> · </template><template v-if="g.watch">{{ g.watch }} to watch</template></p>
              </td>
              <td class="px-4 py-3.5 text-sm text-right tabular-nums" :class="g.reports_overdue ? 'text-danger-600 font-medium' : 'text-slate-700'">{{ g.reports_overdue }}</td>
              <td class="px-4 py-3.5 text-sm text-right tabular-nums" :class="g.milestones_overdue ? 'text-danger-600 font-medium' : 'text-slate-700'">{{ g.milestones_overdue }}</td>
              <td class="px-4 py-3.5 text-sm text-slate-700 text-right tabular-nums">{{ g.no_activity }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </AppCard>

    <AppCard v-else :padded="false">
      <div class="flex flex-col lg:flex-row lg:items-end gap-3 p-4 border-b border-slate-100">
        <div class="flex-1 min-w-0">
          <SearchInput v-model="search" placeholder="Search employee…" @search="go({ page: undefined })" />
        </div>
        <AppSelect
          class="lg:w-72"
          label="Rating period"
          :show-blank="false"
          :model-value="filters.period_id"
          @update:model-value="go({ period_id: $event, page: undefined })"
        >
          <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }}</option>
        </AppSelect>
        <AppSelect
          v-if="campusWide"
          class="lg:w-52"
          label="Division"
          placeholder="All divisions"
          :model-value="filters.division_id ?? ''"
          @update:model-value="go({ division_id: $event || null, page: undefined })"
        >
          <option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.name }}</option>
        </AppSelect>
        <AppSelect
          class="lg:w-44"
          label="Show"
          :show-blank="false"
          :model-value="filters.stage"
          @update:model-value="go({ stage: $event, page: undefined })"
        >
          <option value="active">In progress</option>
          <option value="all">Including rated</option>
        </AppSelect>
      </div>

      <div class="max-sm:overflow-x-auto">
        <table v-stack-table class="w-full">
          <thead>
            <tr class="text-left">
              <th class="px-5 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide">Employee</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide">Status</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide w-48">Targets with activity</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide">Last activity</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide">Last coaching</th>
              <th class="px-4 py-3 text-xs font-semibold text-slate-500 uppercase tracking-wide">Progress</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr
              v-for="r in rows.data"
              :key="r.id"
              class="cursor-pointer border-l-2 hover:bg-slate-50/70 focus-within:bg-slate-50/70"
              :class="edge[r.attention]"
              @click="open(r)"
            >
              <td class="px-5 py-3.5">
                <button type="button" class="text-left focus:outline-none focus-visible:underline" @click.stop="open(r)">
                  <div class="text-sm font-semibold text-indigo-900">{{ r.name }}</div>
                  <div class="text-xs text-slate-500 mt-0.5">{{ r.position }}</div>
                </button>
              </td>
              <td class="px-4 py-3.5">
                <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="ipcrStatusClass(r.status)">{{ r.status }}</span>
              </td>
              <td class="px-4 py-3.5"><div class="min-w-0 w-full">
                <template v-if="r.items">
                  <div class="flex items-center gap-2">
                    <div class="h-1.5 flex-1 rounded-full bg-slate-100 overflow-hidden" role="progressbar" :aria-valuenow="pct(r)" aria-valuemin="0" aria-valuemax="100">
                      <div class="h-full rounded-full bg-indigo-600" :style="{ width: pct(r) + '%' }"></div>
                    </div>
                    <span class="text-xs text-slate-600 tabular-nums w-10 text-right">{{ r.items_with_entries }}/{{ r.items }}</span>
                  </div>
                </template>
                <span v-else class="text-xs text-slate-400">No items yet</span>
                <p v-if="r.reports_awaiting" class="mt-1.5 text-xs text-indigo-700">{{ r.reports_awaiting }} {{ r.reports_awaiting === 1 ? "report" : "reports" }} to review</p>
                <p v-if="r.milestones_total" class="mt-1.5 text-xs tabular-nums text-slate-500">
                  {{ r.milestones_done }} of {{ r.milestones_total }} milestones done<template v-if="r.milestones_overdue"> · <span class="text-danger-600">{{ r.milestones_overdue }} overdue</span></template>
                </p>
              </div></td>
              <td class="px-4 py-3.5 text-sm"><div class="min-w-0 w-full sm:w-auto">
                <template v-if="r.last_activity">
                  <div :class="r.days_since_activity > 21 ? 'text-warning-700' : 'text-slate-700'">{{ ago(r.days_since_activity) }}</div>
                  <div class="text-xs text-slate-500 tabular-nums">{{ sources(r) }}</div>
                </template>
                <span v-else class="text-sm text-slate-400">None yet</span>
              </div></td>
              <td class="px-4 py-3.5 text-sm text-slate-700">
                <template v-if="r.last_coaching">{{ fmtDate(r.last_coaching) }}</template>
                <span v-else class="text-slate-400">None</span>
              </td>
              <td class="px-4 py-3.5"><div class="min-w-0 w-full sm:w-auto">
                <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium" :class="attentionPill[r.attention]">{{ attentionLabel[r.attention] }}</span>
                <ul v-if="r.reasons.length" class="mt-1.5 space-y-0.5 max-w-xs">
                  <li v-for="reason in r.reasons" :key="reason" class="text-xs text-slate-500 leading-snug">{{ reason }}</li>
                </ul>
              </div></td>
            </tr>
            <tr v-if="!rows.data.length">
              <td colspan="6">
                <EmptyState
                  :icon="UsersIcon"
                  :title="summary.total ? 'No one matches these filters' : 'No ratees to monitor'"
                  :subtitle="summary.total ? null : 'Employees you supervise appear here once they have an IPCR in this period.'"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="rows.last_page > 1" class="px-5 py-3 border-t border-slate-100">
        <PaginationControl
          :links="rows.links"
          :current-page="rows.current_page"
          :total-pages="rows.last_page"
          :total="rows.total"
          :per-page="rows.per_page"
          :from="rows.from"
          :to="rows.to"
        />
      </div>
    </AppCard>

    <p class="mt-4 text-xs text-slate-500 max-w-3xl">
      Progress is read from the entries employees log in My Accomplishments, Submission Ratings they tag to a target, and their committee-board posts. Only entries tagged to a target are visible here; untagged diary entries stay private and are shown as a count.
    </p>
  </AdminLayout>
</template>
