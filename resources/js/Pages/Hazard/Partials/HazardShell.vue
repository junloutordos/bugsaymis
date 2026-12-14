<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import BasisSwitch from './BasisSwitch.vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import {
  Squares2X2Icon, DocumentChartBarIcon, ClockIcon, ShieldExclamationIcon,
  ClipboardDocumentCheckIcon, UserGroupIcon, ChatBubbleLeftRightIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  title:    { type: String, required: true },
  subtitle: { type: String, default: null },
  active:   { type: String, required: true }, // overview | report | dtr | risk | feedback | review | committee
  // Period carried across the period-based tabs (overview / report / review).
  query:    { type: Object, default: () => ({}) },
  // Set on period-based pages; shows the Actual / Advance switch.
  basis:    { type: String, default: null },
  // Cut-off of the advance computation on screen, carried to the other period tabs.
  cutOff:   { type: String, default: null },
})

const tabs = [
  { key: 'overview',  label: 'Overview',    route: 'hazard.overview',    icon: Squares2X2Icon, period: true },
  { key: 'report',    label: 'Report',      route: 'hazard.report',      icon: DocumentChartBarIcon, period: true },
  { key: 'dtr',       label: 'DTR Records', route: 'hazard.dtr.index',   icon: ClockIcon },
  { key: 'risk',      label: 'Risk Levels', route: 'hazard.risk-levels', icon: ShieldExclamationIcon },
  { key: 'feedback',  label: 'Feedback',    route: 'hazard.feedback',    icon: ChatBubbleLeftRightIcon, period: true },
  { key: 'review',    label: 'Review',      route: 'hazard.review',      icon: ClipboardDocumentCheckIcon, period: true },
  { key: 'committee', label: 'Committee',   route: 'hazard.committee',   icon: UserGroupIcon },
]

const basisQuery = () => (props.basis === 'advance' ? { basis: 'advance', cut_off: props.cutOff } : {})
const cutOffText = () => new Date(`${props.cutOff}T00:00:00`).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' })
const hrefFor = (tab) => route(tab.route, tab.period ? { ...props.query, ...basisQuery() } : {})

function setBasis (basis) {
  const current = tabs.find((t) => t.key === props.active)
  router.get(route(current.route), { ...props.query, ...(basis === 'advance' ? { basis } : {}) }, { preserveScroll: true })
}
</script>

<template>
  <Head :title="`${title} · Hazard Pay`" />
  <AdminLayout :title="title">
    <div class="space-y-6">
      <AppPageHeader :title="title" :subtitle="subtitle">
        <template v-if="$slots.actions" #actions><slot name="actions" /></template>
      </AppPageHeader>

      <nav class="-mt-2 overflow-x-auto border-b border-slate-200" aria-label="Hazard Pay sections">
        <ul class="flex min-w-max gap-1">
          <li v-for="tab in tabs" :key="tab.key">
            <Link
              :href="hrefFor(tab)"
              :aria-current="active === tab.key ? 'page' : null"
              class="group -mb-px flex items-center gap-2 border-b-2 px-3.5 py-2.5 text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500"
              :class="active === tab.key
                ? 'border-indigo-600 text-indigo-700'
                : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-800'"
            >
              <component :is="tab.icon" class="h-4 w-4" :class="active === tab.key ? 'text-indigo-600' : 'text-slate-400 group-hover:text-slate-600'" />
              {{ tab.label }}
            </Link>
          </li>
        </ul>
      </nav>

      <div v-if="basis" class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <BasisSwitch :basis="basis" @change="setBasis" />
        <p class="text-xs text-slate-500">
          {{ basis === 'advance' ? `Advance: actual DTR up to ${cutOff ? cutOffText() : 'the cut-off'}, other working days projected as present.` : 'Actual: from DTR records and approved leaves.' }}
        </p>
      </div>

      <slot />
    </div>
  </AdminLayout>
</template>
