<script setup>
import { computed, defineAsyncComponent, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import LegacyWatchTower from '@/Components/Atlas/Watchtower/LegacyWatchTower.vue'
import WatchHeaderBand from '@/Components/Atlas/Watchtower/WatchHeaderBand.vue'
import CommandTab from '@/Components/Atlas/Watchtower/CommandTab.vue'
import CostTab from '@/Components/Atlas/Watchtower/CostTab.vue'
import UsageTab from '@/Components/Atlas/Watchtower/UsageTab.vue'
import InfraTab from '@/Components/Atlas/Watchtower/InfraTab.vue'
import AppHealthTab from '@/Components/Atlas/Watchtower/AppHealthTab.vue'
import SecurityFleetTab from '@/Components/Atlas/Watchtower/SecurityFleetTab.vue'
import { useWatchData } from '@/Composables/useWatchData'

// The map and its boundary data load only when the tab is opened.
const LiveAccessTab = defineAsyncComponent(() => import('@/Components/Atlas/Watchtower/LiveAccess/LiveAccessTab.vue'))
import {
  MapPinIcon,
  BanknotesIcon, ChartBarIcon, CommandLineIcon, ServerStackIcon, ShieldCheckIcon, SquaresPlusIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  commandCenter: { type: Boolean, default: false },
  can: { type: Object, default: () => ({ cost: false, usage: false }) },
  budgetConfigured: { type: Boolean, default: false },
  enabled: { type: Boolean, default: false },
  windowHours: { type: Number, default: 24 },
  slowRequests: { type: Array, default: () => [] },
  exceptions: { type: Array, default: () => [] },
  slowQueries: { type: Array, default: () => [] },
  queueThroughput: { type: Object, default: () => ({}) },
  infra: { type: Object, default: () => ({}) },
  mfa: { type: Object, default: null },
})

// ── Command-center mode (flag on). With the flag off the previous single-page layout renders untouched. ──
const tabs = computed(() => [
  { key: 'command', label: 'Command', icon: CommandLineIcon },
  ...(props.can.cost ? [{ key: 'cost', label: 'Cost', icon: BanknotesIcon }] : []),
  ...(props.can.usage ? [{ key: 'usage', label: 'Usage', icon: ChartBarIcon }] : []),
  ...(props.can.liveAccess ? [{ key: 'live', label: 'Live Access', icon: MapPinIcon }] : []),
  { key: 'infra', label: 'Infrastructure', icon: ServerStackIcon },
  { key: 'app', label: 'Application', icon: SquaresPlusIcon, count: props.exceptions.length || null, countTone: 'amber' },
  { key: 'security', label: 'Security & Fleet', icon: ShieldCheckIcon, count: props.mfa?.notEnrolled || null, countTone: 'amber' },
])

const initial = typeof window !== 'undefined' ? window.location.hash.replace('#', '') : ''
const tab = ref(tabs.value.some((t) => t.key === initial) ? initial : 'command')
const visited = ref(new Set([tab.value])) // a tab mounts on first visit, then stays mounted (keeps its filters)

function openTab(key) {
  tab.value = key
  visited.value = new Set([...visited.value, key])
  history.replaceState(null, '', `#${key}`)
}

const command = props.commandCenter ? useWatchData(() => route('atlas.watchtower.command'), () => ({}), { every: 60000 }) : null
const live = props.commandCenter ? useWatchData(() => route('atlas.watchtower.active-users'), () => ({}), { every: 60000 }) : null

function refreshAll() {
  command?.refresh()
  live?.refresh()
}
</script>

<template>
  <LegacyWatchTower
    v-if="!commandCenter"
    :enabled="enabled" :window-hours="windowHours" :slow-requests="slowRequests" :exceptions="exceptions"
    :slow-queries="slowQueries" :queue-throughput="queueThroughput" :infra="infra" :mfa="mfa"
  />

  <template v-else>
    <Head title="Atlas WatchTower" />
    <AdminLayout title="Atlas WatchTower">
      <div class="space-y-6">
        <AppPageHeader hero title="Atlas WatchTower" subtitle="Command center — health, AWS cost, usage and security in one place." />

        <WatchHeaderBand
          :health="command.data.value?.health ?? null"
          :live-users="live.data.value?.counts?.now ?? null"
          :spend="can.cost ? (command.data.value?.spend ?? { hasData: false, monthToDate: 0 }) : null"
          :alert-count="command.data.value?.attention?.length ?? 0"
          :updated-at="command.updatedAt.value"
          :loading="command.loading.value"
          :recording="enabled"
          @refresh="refreshAll"
        />

        <div v-if="!enabled" class="rounded-lg border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">
          Telemetry recording is disabled (<code>PULSE_ENABLED=false</code>). Application cards will not update.
        </div>

        <AppTabs :tabs="tabs" :model-value="tab" variant="pills" @update:model-value="openTab" />

        <CommandTab v-if="visited.has('command')" v-show="tab === 'command'" :command="command.data.value" :can="can" :window-hours="windowHours" />
        <CostTab v-if="can.cost && visited.has('cost')" v-show="tab === 'cost'" />
        <UsageTab v-if="can.usage && visited.has('usage')" v-show="tab === 'usage'" />
        <LiveAccessTab v-if="can.liveAccess && visited.has('live')" v-show="tab === 'live'" :active="tab === 'live'" :can-threats="!!can.security" />
        <InfraTab v-if="visited.has('infra')" v-show="tab === 'infra'" :infra="infra" />
        <AppHealthTab
          v-if="visited.has('app')" v-show="tab === 'app'"
          :window-hours="windowHours" :slow-requests="slowRequests" :exceptions="exceptions"
          :slow-queries="slowQueries" :queue-throughput="queueThroughput"
        />
        <SecurityFleetTab v-if="visited.has('security')" v-show="tab === 'security'" :mfa="mfa" />
      </div>
    </AdminLayout>
  </template>
</template>
