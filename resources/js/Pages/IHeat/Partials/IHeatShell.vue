<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import { ClipboardDocumentCheckIcon, UserGroupIcon, DocumentChartBarIcon, Cog6ToothIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  title:     { type: String, default: 'iHEAT' },
  subtitle:  { type: String, default: 'Hazard Exposure Assessment Tool: self-assessment, committee review and final result.' },
  active:    { type: String, required: true }, // my | review | reports | admin
  abilities: { type: Object, required: true },  // { self, review, manage }
})

// A tab appears only when the user can use it and its page exists.
const all = [
  { key: 'my',      label: 'My Assessment',   route: 'iheat.index',         icon: ClipboardDocumentCheckIcon, show: () => props.abilities.self },
  { key: 'review',  label: 'Review',          route: 'iheat.review.index',  icon: UserGroupIcon,              show: () => props.abilities.review },
  { key: 'reports', label: 'Reports',         route: 'iheat.reports.index', icon: DocumentChartBarIcon,       show: () => props.abilities.review || props.abilities.manage },
  { key: 'admin',   label: 'Rubric & Cycles', route: 'iheat.admin.index',   icon: Cog6ToothIcon,              show: () => props.abilities.manage },
]
const tabs = () => all.filter((t) => t.show() && route().has(t.route))
</script>

<template>
  <Head :title="`${title}`" />
  <AdminLayout :title="title">
    <div class="space-y-6">
      <AppPageHeader :title="title" :subtitle="subtitle">
        <template v-if="$slots.actions" #actions><slot name="actions" /></template>
      </AppPageHeader>

      <nav v-if="tabs().length > 1" class="-mt-2 overflow-x-auto border-b border-slate-200" aria-label="iHEAT sections">
        <ul class="flex min-w-max gap-1">
          <li v-for="tab in tabs()" :key="tab.key">
            <Link
              :href="route(tab.route)"
              :aria-current="active === tab.key ? 'page' : null"
              class="-mb-px flex items-center gap-2 border-b-2 px-3.5 py-2.5 text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500"
              :class="active === tab.key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-800'"
            >
              <component :is="tab.icon" class="h-4 w-4" aria-hidden="true" />
              {{ tab.label }}
            </Link>
          </li>
        </ul>
      </nav>

      <slot />
    </div>
  </AdminLayout>
</template>
