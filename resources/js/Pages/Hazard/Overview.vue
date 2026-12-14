<script setup>
import { computed } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import HazardShell from './Partials/HazardShell.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import {
  ExclamationCircleIcon, ExclamationTriangleIcon, InformationCircleIcon, CheckCircleIcon,
  DocumentChartBarIcon, ArrowRightIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  date_from: String,
  date_to: String,
  overview: Object,
  review: Object,
  committee: Object,
  can_manage: Boolean,
  can_link: Boolean,
  basis:   { type: String, default: 'actual' },
  cut_off: { type: String, default: null },
})

const month = computed(() => props.date_from.slice(0, 7))
const basisQuery = computed(() => (props.basis === 'advance' ? { basis: 'advance', cut_off: props.cut_off } : {}))
const periodLabel = computed(() =>
  new Date(`${props.date_from}T00:00:00`).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
)

function setMonth (e) {
  if (e.target.value) router.get(route('hazard.overview'), { month: e.target.value, ...(props.basis === 'advance' ? { basis: 'advance' } : {}) }, { preserveScroll: true })
}

const days = (v) => (Number(v) % 1 === 0 ? String(Number(v)) : Number(v).toFixed(1))

const t = computed(() => props.overview.tiles)
const tiles = computed(() => [
  { label: 'Personnel', value: t.value.personnel, hint: 'Active Plantilla roster' },
  { label: 'Actual Exposure days', value: days(t.value.exposure_days), hint: `${days(t.value.average_exposure)} per employee` },
  { label: 'Days not in Campus', value: days(t.value.not_in_campus), hint: 'Working days less exposure days' },
  { label: 'Certified', value: t.value.low + t.value.high, hint: `${t.value.low} Low · ${t.value.high} High` },
  { label: 'For certification', value: t.value.for_certification, hint: 'Computed on Low tiers' },
  { label: 'Not certified', value: t.value.not_certified, hint: 'Provisional rate only', tone: t.value.not_certified ? 'text-orange-600' : '' },
])

const SEVERITY = {
  blocker: { icon: ExclamationCircleIcon, ring: 'bg-red-50 text-red-600', label: 'Fix before submitting' },
  warning: { icon: ExclamationTriangleIcon, ring: 'bg-amber-50 text-amber-600', label: 'Check' },
  info:    { icon: InformationCircleIcon, ring: 'bg-slate-100 text-slate-500', label: 'For information' },
}
const checks = computed(() => props.overview.readiness)
const openIssues = computed(() => checks.value.filter((c) => c.severity !== 'info' && c.count > 0).length)

const STATUS = {
  draft:        { label: 'Draft',                    color: 'slate' },
  under_review: { label: 'Under committee review',   color: 'amber' },
  returned:     { label: 'Returned for correction',  color: 'orange' },
  endorsed:     { label: 'Endorsed',                 color: 'green' },
}
const status = computed(() => STATUS[props.review?.status] ?? STATUS.draft)
const endorsed = computed(() => (props.review?.signoffs ?? []).filter((s) => s.decision === 'endorsed').length)
const total = computed(() => props.review?.signoffs?.length ?? 0)

const tierMax = computed(() => Math.max(1, ...props.overview.tiers.map((x) => x.count)))
</script>

<template>
  <HazardShell
    title="Hazard Pay"
    :subtitle="`Actual Exposure and hazard allowance for ${periodLabel}.`"
    active="overview"
    :query="{ month }"
    :basis="basis"
    :cut-off="cut_off"
  >
    <template #actions>
      <input
        type="month"
        :value="month"
        class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400"
        aria-label="Period"
        @change="setMonth"
      />
      <AppButton as="a" :href="route('hazard.report', { month, ...basisQuery })" variant="secondary">
        <DocumentChartBarIcon class="h-4 w-4" />
        Open report
      </AppButton>
    </template>

    <div
      v-if="!committee.linked || committee.revoked || !committee.members"
      class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"
    >
      <p>
        <span class="font-semibold">{{ !committee.linked ? 'No Hazard Allowance Committee is linked yet.' : committee.revoked ? 'The linked committee has been revoked.' : 'The linked committee has no active members.' }}</span>
        Committee members get access to this module, and review the report, through Committee Assignment.
      </p>
      <Link :href="route('hazard.committee')" class="font-medium underline underline-offset-2">{{ can_link ? 'Link a committee' : 'View committee' }}</Link>
    </div>

    <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
      <div v-for="tile in tiles" :key="tile.label" class="rounded-xl border border-slate-200 bg-white px-4 py-3">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ tile.label }}</p>
        <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900" :class="tile.tone">{{ tile.value }}</p>
        <p class="mt-0.5 text-xs text-slate-400">{{ tile.hint }}</p>
      </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
      <!-- Readiness -->
      <section class="rounded-xl border border-slate-200 bg-white lg:col-span-2">
        <header class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
          <div>
            <h2 class="text-sm font-semibold text-slate-900">Readiness checklist</h2>
            <p class="text-xs text-slate-500">What to settle before the period goes to the committee.</p>
          </div>
          <AppBadge :color="openIssues ? 'amber' : 'green'">{{ openIssues ? `${openIssues} to resolve` : 'All clear' }}</AppBadge>
        </header>
        <ul class="divide-y divide-slate-100">
          <li v-for="c in checks" :key="c.key" class="flex gap-3 px-5 py-3.5">
            <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full"
              :class="c.count ? SEVERITY[c.severity].ring : 'bg-emerald-50 text-emerald-600'">
              <component :is="c.count ? SEVERITY[c.severity].icon : CheckCircleIcon" class="h-4 w-4" />
            </span>
            <div class="min-w-0 flex-1">
              <div class="flex flex-wrap items-baseline gap-x-2">
                <p class="text-sm font-medium text-slate-800">{{ c.label }}</p>
                <span class="text-sm font-semibold tabular-nums" :class="c.count ? 'text-slate-900' : 'text-emerald-600'">{{ c.count }}</span>
              </div>
              <p v-if="c.count && c.hint" class="mt-0.5 text-xs text-slate-500">{{ c.hint }}</p>
              <p v-if="c.items.length" class="mt-1.5 text-xs text-slate-500">
                {{ c.items.join(' · ') }}<span v-if="c.count > c.items.length"> · …</span>
              </p>
            </div>
            <Link v-if="c.count && c.link" :href="route(c.link)" class="shrink-0 self-center text-xs font-medium text-indigo-600 hover:text-indigo-800">Open</Link>
          </li>
        </ul>
      </section>

      <div class="space-y-6">
        <!-- Review status -->
        <section class="rounded-xl border border-slate-200 bg-white px-5 py-4">
          <div class="flex items-center justify-between">
            <h2 class="text-sm font-semibold text-slate-900">Committee review</h2>
            <AppBadge :color="status.color">{{ status.label }}</AppBadge>
          </div>
          <template v-if="total">
            <div class="mt-4 h-2 overflow-hidden rounded-full bg-slate-100">
              <div class="h-full rounded-full bg-indigo-600 transition-all" :style="{ width: `${(endorsed / total) * 100}%` }"></div>
            </div>
            <p class="mt-2 text-xs text-slate-500"><span class="font-semibold tabular-nums text-slate-800">{{ endorsed }}</span> of {{ total }} members have endorsed.</p>
          </template>
          <p v-else class="mt-3 text-xs text-slate-500">Not yet submitted to the committee.</p>
          <Link :href="route('hazard.review', { month, ...basisQuery })" class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-800">
            {{ can_manage ? 'Manage review' : 'Open review' }} <ArrowRightIcon class="h-3.5 w-3.5" />
          </Link>
        </section>

        <!-- Rate tiers -->
        <section class="rounded-xl border border-slate-200 bg-white px-5 py-4">
          <h2 class="text-sm font-semibold text-slate-900">Employees by rate tier</h2>
          <p v-if="!overview.tiers.length" class="mt-3 text-xs text-slate-500">No employees on the roster.</p>
          <ul v-else class="mt-3 space-y-3">
            <li v-for="tier in overview.tiers" :key="`${tier.column}-${tier.rate}`">
              <div class="flex items-center justify-between text-xs">
                <span class="font-medium text-slate-700">{{ tier.column }} risk · {{ Math.round(tier.rate * 100) }}%</span>
                <span class="tabular-nums text-slate-500">{{ tier.count }}</span>
              </div>
              <div class="mt-1 h-2 overflow-hidden rounded-full bg-slate-100">
                <div class="h-full rounded-full" :class="tier.column === 'High' ? 'bg-slate-700' : 'bg-indigo-500'" :style="{ width: `${(tier.count / tierMax) * 100}%` }"></div>
              </div>
            </li>
          </ul>
        </section>
      </div>
    </div>
  </HazardShell>
</template>
