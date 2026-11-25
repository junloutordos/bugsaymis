<script setup>
// Everything an approver needs about one gate pass, in one place: when it is, who it is for, where and why,
// when it was filed, and where it sits in the approval chain. Used by the OCD review panel and the Gate Pass page.
import { computed } from 'vue'
import { ClockIcon, MapPinIcon, DocumentTextIcon, BuildingOfficeIcon, TagIcon } from '@heroicons/vue/24/outline'
import GatePassDateTile from './GatePassDateTile.vue'
import ApprovalTimeline from '@/Pages/ClassRecord/components/ApprovalTimeline.vue'
import { eventWhenClass } from '@/Pages/Approvals/inboxFormat.js'

const props = defineProps({
  g:        { type: Object, required: true },        // GatePassPresenter::present() output
  actual:   { type: Object, default: null },         // { timeout, timein } recorded by HR after the trip
  timeline: { type: Boolean, default: true },
})

const initials = computed(() => (props.g.requester_name ?? '?')
  .split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]?.toUpperCase()).join('') || '?')
const hasActual = computed(() => props.actual && (props.actual.timeout || props.actual.timein))
const whenLabel = computed(() => props.g.when && props.g.when.key !== 'upcoming' ? props.g.when : null)
</script>

<template>
  <div class="space-y-5 text-sm">
    <!-- When: the thing the approver is deciding on -->
    <section class="flex items-center gap-4 rounded-2xl border border-indigo-100 bg-gradient-to-br from-indigo-50 via-white to-white p-4">
      <GatePassDateTile :tile="g.date_tile" :when="g.when" size="lg" />
      <div class="min-w-0 flex-1">
        <p class="text-[11px] font-semibold uppercase tracking-wider text-indigo-600">Gate pass date</p>
        <p class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-lg font-semibold leading-tight text-slate-900">
          {{ g.date_label || 'No date given' }}
          <span v-if="whenLabel" :class="['rounded-full px-2 py-0.5 text-[11px] font-semibold', eventWhenClass(whenLabel)]">{{ whenLabel.label }}</span>
        </p>
        <p class="mt-1.5 flex items-center gap-1.5 text-sm font-medium text-slate-700">
          <ClockIcon class="h-4 w-4 text-slate-400" />
          <span>{{ g.time_out_label || '—' }}</span>
          <span class="text-slate-300">→</span>
          <span>{{ g.time_in_label || '—' }}</span>
        </p>
        <p v-if="hasActual" class="mt-1 text-xs font-medium text-emerald-600">
          Actual: {{ actual.timeout || '—' }} → {{ actual.timein || '—' }}
        </p>
      </div>
      <span v-if="g.type" class="hidden shrink-0 items-center gap-1 self-start rounded-full bg-white px-2.5 py-1 text-xs font-medium text-slate-600 ring-1 ring-slate-200 sm:inline-flex">
        <TagIcon class="h-3.5 w-3.5 text-slate-400" /> {{ g.type }}
      </span>
    </section>

    <!-- Who -->
    <section class="flex items-center gap-3">
      <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-sm font-semibold text-white" aria-hidden="true">{{ initials }}</span>
      <div class="min-w-0">
        <p class="truncate font-semibold text-slate-900">{{ g.requester_name || '—' }}</p>
        <p class="truncate text-xs text-slate-500">{{ g.requester_position || 'Employee' }}</p>
        <p v-if="g.division_name" class="mt-0.5 flex items-center gap-1 truncate text-xs text-slate-500">
          <BuildingOfficeIcon class="h-3.5 w-3.5 shrink-0 text-slate-400" /> {{ g.division_name }}
        </p>
      </div>
      <span v-if="g.type" class="ml-auto inline-flex shrink-0 items-center rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600 sm:hidden">{{ g.type }}</span>
    </section>

    <!-- Where and why -->
    <section class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white">
      <div class="flex gap-3 px-4 py-3">
        <MapPinIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
        <div class="min-w-0">
          <p class="text-xs text-slate-500">Destination</p>
          <p class="mt-0.5 break-words font-medium text-slate-900">{{ g.destination || '—' }}</p>
        </div>
      </div>
      <div class="flex gap-3 px-4 py-3">
        <DocumentTextIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
        <div class="min-w-0">
          <p class="text-xs text-slate-500">Purpose</p>
          <p class="mt-0.5 whitespace-pre-wrap break-words text-slate-800">{{ g.purpose || '—' }}</p>
        </div>
      </div>
    </section>

    <p v-if="g.remarks" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
      <span class="block text-xs font-semibold uppercase tracking-wide text-amber-700">Remarks</span>
      {{ g.remarks }}
    </p>

    <!-- Filing -->
    <dl class="grid grid-cols-2 gap-x-4 gap-y-3 rounded-xl bg-slate-50 px-4 py-3">
      <div>
        <dt class="text-xs text-slate-500">Control No.</dt>
        <dd class="mt-0.5 font-mono text-xs font-medium text-slate-800">{{ g.controlno || '—' }}</dd>
      </div>
      <div>
        <dt class="text-xs text-slate-500">Date filed</dt>
        <dd class="mt-0.5 font-medium text-slate-800">{{ g.filed_label || '—' }}</dd>
      </div>
      <div v-if="g.dc_approved_label" class="col-span-2">
        <dt class="text-xs text-slate-500">Division Chief approved</dt>
        <dd class="mt-0.5 font-medium text-slate-800">{{ g.dc_approved_label }}</dd>
      </div>
      <div v-if="g.hr_checked_label" class="col-span-2">
        <dt class="text-xs text-slate-500">Checked and filed by HR</dt>
        <dd class="mt-0.5 font-medium text-slate-800">{{ g.hr_checked_by || '—' }} · {{ g.hr_checked_label }}</dd>
      </div>
    </dl>

    <!-- Approval chain -->
    <section v-if="timeline && g.timeline?.length">
      <h3 class="mb-3 text-xs font-semibold uppercase tracking-wider text-slate-500">Approval route</h3>
      <ApprovalTimeline :steps="g.timeline" :verify-url="t => route('document.verify', t)" />
    </section>
  </div>
</template>
