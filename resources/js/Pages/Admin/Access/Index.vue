<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import UsersTab from '@/Components/Access/UsersTab.vue'
import RolesTab from '@/Components/Access/RolesTab.vue'
import MatrixTab from '@/Components/Access/MatrixTab.vue'
import SimulatorTab from '@/Components/Access/SimulatorTab.vue'
import AuditTab from '@/Components/Access/AuditTab.vue'
import DelegationsTab from '@/Components/Access/DelegationsTab.vue'
import {
  UsersIcon, ShieldCheckIcon, TableCellsIcon, BeakerIcon, ClockIcon, KeyIcon,
  UserGroupIcon, ExclamationTriangleIcon, StarIcon, ArrowsRightLeftIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  tab:         { type: String, default: 'users' },
  stats:       { type: Object, required: true },
  selfService: { type: Array, default: () => [] },
  canDelegate: { type: Boolean, default: false },
  delegationModules: { type: Array, default: () => [] },
})

const TABS = [
  { key: 'users',     label: 'People',          icon: UsersIcon },
  { key: 'roles',     label: 'Roles',           icon: ShieldCheckIcon },
  { key: 'matrix',    label: 'Roles × Permissions', icon: TableCellsIcon },
  { key: 'delegations', label: 'Delegations',   icon: ArrowsRightLeftIcon },
  { key: 'simulator', label: 'Simulator',       icon: BeakerIcon },
  { key: 'audit',     label: 'Audit',           icon: ClockIcon },
]

const active = ref(props.tab)
const stats = ref({ ...props.stats })
const focusRoleId = ref(null)
const visited = ref(new Set([props.tab]))   // keep visited tabs mounted so edits/filters survive tab switches

function go(key) {
  active.value = key
  visited.value = new Set([...visited.value, key])
  // Keep the URL shareable without a full Inertia visit.
  window.history.replaceState({}, '', `${route('admin.access')}?tab=${key}`)
}

function openMatrix(roleId) {
  focusRoleId.value = roleId
  go('matrix')
}

// Refresh the headline numbers after any change made inside a tab.
function refreshStats() {
  router.reload({ only: ['stats'], onSuccess: (page) => { stats.value = { ...page.props.stats } } })
}

const tiles = computed(() => [
  { label: 'Active employees', value: stats.value.users, icon: UserGroupIcon, tone: 'indigo' },
  { label: 'Roles', value: stats.value.roles, icon: ShieldCheckIcon, tone: 'indigo' },
  { label: 'Permissions', value: stats.value.permissions, icon: KeyIcon, tone: 'indigo' },
  { label: 'Administrators', value: stats.value.admins, icon: StarIcon, tone: 'rose' },
  { label: 'Active delegations', value: stats.value.delegations ?? 0, icon: ArrowsRightLeftIcon, tone: 'indigo', hint: 'People currently covering someone else\'s work' },
  { label: 'Without any role', value: stats.value.noRole, icon: ExclamationTriangleIcon, tone: stats.value.noRole ? 'amber' : 'emerald', hint: 'Can still file their own requests' },
])
const tone = {
  indigo: 'bg-indigo-50 text-indigo-600', rose: 'bg-rose-50 text-rose-600',
  amber: 'bg-amber-50 text-amber-600', emerald: 'bg-emerald-50 text-emerald-600',
}
</script>

<template>
  <Head title="Access Control" />
  <AdminLayout title="Access Control">
    <AppPageHeader title="Access Control" subtitle="Who can do what — people, roles and the permissions each role grants.">
      <template #actions>
        <Link :href="route('admin.permissions')" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <KeyIcon class="h-4 w-4" aria-hidden="true" /> Permission catalog
        </Link>
      </template>
    </AppPageHeader>

    <!-- Headline numbers -->
    <dl class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-6">
      <div v-for="t in tiles" :key="t.label" class="flex items-center gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70" :title="t.hint">
        <span :class="['flex h-10 w-10 shrink-0 items-center justify-center rounded-lg', tone[t.tone]]"><component :is="t.icon" class="h-5 w-5" aria-hidden="true" /></span>
        <div class="min-w-0">
          <dd class="text-xl font-semibold tabular-nums text-slate-900">{{ t.value }}</dd>
          <dt class="truncate text-xs text-slate-500">{{ t.label }}</dt>
        </div>
      </div>
    </dl>

    <!-- Tabs -->
    <div class="mb-5 overflow-x-auto border-b border-slate-200">
      <nav class="-mb-px flex min-w-max gap-1" role="tablist" aria-label="Access control sections">
        <button
          v-for="t in TABS" :key="t.key" type="button" role="tab" :id="`tab-${t.key}`" :aria-selected="active === t.key" :aria-controls="`panel-${t.key}`"
          :class="['flex items-center gap-2 rounded-t-lg border-b-2 px-4 py-2.5 text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500', active === t.key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500 hover:border-slate-300 hover:bg-slate-50 hover:text-slate-700']"
          @click="go(t.key)"
        >
          <component :is="t.icon" class="h-4 w-4" aria-hidden="true" /> {{ t.label }}
        </button>
      </nav>
    </div>

    <section v-if="visited.has('users')" v-show="active === 'users'" id="panel-users" role="tabpanel" aria-labelledby="tab-users">
      <UsersTab :initial-no-role="false" @changed="refreshStats" />
    </section>
    <section v-if="visited.has('roles')" v-show="active === 'roles'" id="panel-roles" role="tabpanel" aria-labelledby="tab-roles">
      <RolesTab @open-matrix="openMatrix" @changed="refreshStats" />
    </section>
    <section v-if="visited.has('matrix')" v-show="active === 'matrix'" id="panel-matrix" role="tabpanel" aria-labelledby="tab-matrix">
      <MatrixTab :focus-role-id="focusRoleId" @clear-focus="focusRoleId = null" @changed="refreshStats" />
    </section>
    <section v-if="visited.has('delegations')" v-show="active === 'delegations'" id="panel-delegations" role="tabpanel" aria-labelledby="tab-delegations">
      <DelegationsTab :modules="delegationModules" :can-delegate="canDelegate" @changed="refreshStats" />
    </section>
    <section v-if="visited.has('simulator')" v-show="active === 'simulator'" id="panel-simulator" role="tabpanel" aria-labelledby="tab-simulator">
      <SimulatorTab />
    </section>
    <section v-if="visited.has('audit')" v-show="active === 'audit'" id="panel-audit" role="tabpanel" aria-labelledby="tab-audit">
      <AuditTab />
    </section>
  </AdminLayout>
</template>
