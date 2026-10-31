<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import { ArrowLeftIcon, ArrowDownTrayIcon, DocumentPlusIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { scopeBadge, scopeLabel, formatDate, initials } from '@/Composables/useCommitteeUi'

const props = defineProps({
  committee: { type: Object, required: true },
  can: { type: Object, default: () => ({}) },
})

const amended = computed(() => !!props.committee.amended_into)
</script>

<template>
  <div class="space-y-4">
    <Link :href="route('pm-committees.index')"
      class="inline-flex items-center gap-1 text-sm text-slate-500 transition-colors hover:text-slate-800">
      <ArrowLeftIcon class="h-4 w-4" /> Back to Committees
    </Link>

    <div v-if="committee.is_revoked"
      :class="['flex items-start gap-3 rounded-xl p-4 ring-1', amended ? 'bg-warning-50 ring-warning-100 text-warning-700' : 'bg-danger-50 ring-danger-100 text-danger-700']"
      role="alert">
      <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0" />
      <div class="text-sm">
        <p class="font-semibold">{{ amended ? 'This committee was amended' : 'This committee was revoked' }}</p>
        <p class="mt-0.5">
          By {{ committee.revoked_by?.name ?? '—' }} on {{ formatDate(committee.revoked_at, { year: 'numeric', month: 'long', day: 'numeric' }) }}<span v-if="committee.revocation_reason"> — {{ committee.revocation_reason }}</span>
        </p>
        <p v-if="committee.amended_into" class="mt-1">
          Amended into:
          <Link :href="route('pm-committees.show', committee.amended_into.id)" class="font-medium underline">{{ committee.amended_into.name }}</Link>
        </p>
      </div>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <div class="h-1.5 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100"></div>
      <div class="flex flex-col gap-4 p-5 sm:p-6 lg:flex-row lg:items-start lg:justify-between">
        <div class="min-w-0 space-y-3">
          <div>
            <h1 class="font-heading text-2xl font-semibold text-slate-900">{{ committee.name }}</h1>
            <span v-if="committee.code" class="font-mono text-xs text-indigo-600">{{ committee.code }}</span>
          </div>

          <div class="flex flex-wrap items-center gap-1.5">
            <AppBadge :color="scopeBadge(committee.scope_type)">{{ scopeLabel(committee.scope_type) }}</AppBadge>
            <AppBadge v-if="committee.is_revoked" color="red">Revoked</AppBadge>
            <AppBadge v-if="amended" color="amber">Amended</AppBadge>
            <AppBadge v-if="committee.fiscal_year" color="slate">FY {{ committee.fiscal_year }}</AppBadge>
            <Link v-if="committee.parent" :href="route('pm-committees.show', committee.parent.id)"
              class="text-xs font-medium text-indigo-600 hover:underline">
              Sub-committee of {{ committee.parent.name }}
            </Link>
          </div>

          <div v-if="committee.head" class="inline-flex items-center gap-2.5 rounded-full bg-slate-50 py-1 pl-1 pr-4 ring-1 ring-slate-200/70">
            <span class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-600 text-xs font-semibold text-white">{{ initials(committee.head.name) }}</span>
            <span class="text-sm leading-tight">
              <span class="block font-medium text-slate-800">{{ committee.head.name }}</span>
              <span class="block text-xs text-slate-500">Chairperson<span v-if="committee.head.position"> · {{ committee.head.position }}</span></span>
            </span>
          </div>

          <p v-if="committee.description" class="max-w-3xl text-sm leading-relaxed text-slate-600">{{ committee.description }}</p>

          <p v-if="committee.issuance || committee.so_number" class="text-xs text-slate-500">
            <span class="font-semibold uppercase tracking-wide">Reference:</span>
            {{ committee.issuance ? committee.issuance.label : `SO ${committee.so_number}` }}
          </p>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">
          <template v-if="can.manage_roster">
            <AppButton as="a" :href="route('pm-committees.catalog.export.pdf', committee.id)" variant="secondary" size="sm">
              <ArrowDownTrayIcon class="h-4 w-4" /> Roster PDF
            </AppButton>
            <AppButton as="a" :href="route('pm-committees.catalog.export.excel', committee.id)" variant="secondary" size="sm">
              <ArrowDownTrayIcon class="h-4 w-4" /> Roster Excel
            </AppButton>
          </template>
          <AppButton v-if="can.draft_issuance && !committee.is_revoked" as="link"
            :href="route('pm-committees.issuances.create', committee.id)" size="sm">
            <DocumentPlusIcon class="h-4 w-4" /> New issuance
          </AppButton>
        </div>
      </div>
    </div>
  </div>
</template>
