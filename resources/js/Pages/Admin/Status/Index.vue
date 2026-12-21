<script setup>
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import IncidentForm from './IncidentForm.vue'
import MaintenanceForm from './MaintenanceForm.vue'
import { confirmDelete } from '@/Composables/useConfirm'

const props = defineProps({
  incidents: { type: Array, default: () => [] },
  maintenances: { type: Array, default: () => [] },
  components: { type: Array, default: () => [] },
  publicUrl: { type: String, default: null },
  canManage: { type: Boolean, default: false },
})

const IMPACT = { minor: ['amber', 'Minor'], major: ['orange', 'Major'], critical: ['red', 'Critical'] }
const STATUS = { investigating: 'Investigating', identified: 'Identified', monitoring: 'Monitoring', resolved: 'Resolved' }

const active = computed(() => props.incidents.filter(i => !i.resolved_at))
const resolved = computed(() => props.incidents.filter(i => i.resolved_at))

const fmt = (d) => (d ? new Date(d).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' }) : '')
const names = (list) => list.map(c => c.name).join(', ') || 'No service selected'

const form = ref({ show: false, mode: 'create', incident: null })
const maintenanceOpen = ref(false)
const open = (mode, incident = null) => { form.value = { show: true, mode, incident } }

async function cancelMaintenance(m) {
  if (!await confirmDelete(`Cancel "${m.title}"? It will be removed from the public page.`, { title: 'Cancel this maintenance?', confirmText: 'Cancel maintenance' })) return
  router.delete(route('admin.status.maintenances.destroy', m.id), { preserveScroll: true })
}

const STATE = { scheduled: ['blue', 'Scheduled'], in_progress: ['amber', 'In progress'], completed: ['slate', 'Completed'] }
</script>

<template>
  <Head title="Status page" />
  <AdminLayout title="Status page">
    <AppPageHeader title="Status page" subtitle="Post incidents and maintenance for the public status page.">
      <template #actions>
        <AppButton v-if="publicUrl" as="a" variant="secondary" :href="publicUrl" target="_blank">View public page</AppButton>
        <AppButton v-if="canManage" variant="secondary" @click="maintenanceOpen = true">Schedule maintenance</AppButton>
        <AppButton v-if="canManage" @click="open('create')">Post incident</AppButton>
      </template>
    </AppPageHeader>

    <div class="space-y-6">
      <section aria-labelledby="active-heading">
        <h2 id="active-heading" class="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Active incidents</h2>
        <AppCard v-if="!active.length">
          <p class="text-sm text-slate-600">No active incidents. The public page shows everything as operational unless the monitor sees a problem.</p>
        </AppCard>
        <div v-else class="space-y-3">
          <AppCard v-for="i in active" :key="i.id">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
              <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                  <h3 class="text-base font-semibold text-slate-900">{{ i.title }}</h3>
                  <AppBadge :color="IMPACT[i.impact]?.[0]">{{ IMPACT[i.impact]?.[1] }}</AppBadge>
                  <AppBadge color="indigo">{{ STATUS[i.status] }}</AppBadge>
                  <AppBadge v-if="i.auto" color="slate">Opened by the monitor</AppBadge>
                </div>
                <p class="mt-1 text-sm text-slate-500">{{ names(i.components) }}. Started {{ fmt(i.started_at) }}.</p>
                <p v-if="i.updates?.[0]" class="mt-2 text-sm text-slate-700">{{ i.updates[0].body }}</p>
              </div>
              <div v-if="canManage" class="flex shrink-0 gap-2">
                <AppButton size="sm" @click="open('update', i)">Post update</AppButton>
                <AppButton size="sm" variant="secondary" @click="open('edit', i)">Edit</AppButton>
              </div>
            </div>
          </AppCard>
        </div>
      </section>

      <section aria-labelledby="maintenance-heading">
        <h2 id="maintenance-heading" class="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Maintenance</h2>
        <AppCard v-if="!maintenances.length"><p class="text-sm text-slate-600">No maintenance scheduled.</p></AppCard>
        <div v-else class="space-y-3">
          <AppCard v-for="m in maintenances" :key="m.id">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
              <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                  <h3 class="text-base font-semibold text-slate-900">{{ m.title }}</h3>
                  <AppBadge :color="STATE[m.state]?.[0]">{{ STATE[m.state]?.[1] }}</AppBadge>
                </div>
                <p class="mt-1 text-sm text-slate-500">{{ fmt(m.starts_at) }} to {{ fmt(m.ends_at) }}. {{ names(m.components) }}.</p>
                <p v-if="m.body" class="mt-2 text-sm text-slate-700">{{ m.body }}</p>
              </div>
              <AppButton v-if="canManage" size="sm" variant="secondary" class="shrink-0 self-start" @click="cancelMaintenance(m)">Cancel</AppButton>
            </div>
          </AppCard>
        </div>
      </section>

      <section v-if="resolved.length" aria-labelledby="resolved-heading">
        <h2 id="resolved-heading" class="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Resolved in the last 30 days</h2>
        <AppCard>
          <ul class="divide-y divide-slate-100">
            <li v-for="i in resolved" :key="i.id" class="flex flex-col gap-1 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
              <span class="text-sm font-medium text-slate-900">{{ i.title }}</span>
              <span class="text-xs text-slate-500">{{ names(i.components) }}. Resolved {{ fmt(i.resolved_at) }}.</span>
            </li>
          </ul>
        </AppCard>
      </section>
    </div>

    <IncidentForm :show="form.show" :mode="form.mode" :incident="form.incident" :components="components" @close="form.show = false" />
    <MaintenanceForm :show="maintenanceOpen" :components="components" @close="maintenanceOpen = false" />
  </AdminLayout>
</template>
