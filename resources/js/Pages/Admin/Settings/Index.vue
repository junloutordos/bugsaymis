<script setup>
import { ref, computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import MaintenanceGroup from '@/Components/Settings/MaintenanceGroup.vue'
import BannerGroup from '@/Components/Settings/BannerGroup.vue'
import SecurityGroup from '@/Components/Settings/SecurityGroup.vue'
import NotificationsGroup from '@/Components/Settings/NotificationsGroup.vue'

const props = defineProps({
  groups: { type: Array, default: () => [] },
  canManage: { type: Boolean, default: false },
})

const components = {
  maintenance: MaintenanceGroup,
  banner: BannerGroup,
  security: SecurityGroup,
  notifications: NotificationsGroup,
}

function initialTab() {
  try {
    const t = new URLSearchParams(window.location.search).get('tab')
    if (t && props.groups.some((g) => g.key === t)) return t
  } catch {}
  return props.groups[0]?.key
}
const tab = ref(initialTab())
const current = computed(() => props.groups.find((g) => g.key === tab.value))

function select(key) {
  tab.value = key
  try {
    const url = new URL(window.location.href)
    url.searchParams.set('tab', key)
    window.history.replaceState(window.history.state, '', url)
  } catch {}
}
</script>

<template>
  <Head title="System Settings" />
  <AdminLayout title="System Settings">
    <div class="mx-auto max-w-3xl space-y-4">
      <div class="overflow-x-auto border-b border-slate-200">
        <nav class="flex min-w-max gap-1" role="tablist" aria-label="Settings groups">
          <button
            v-for="g in groups" :key="g.key" type="button" role="tab" :aria-selected="tab === g.key"
            :class="['whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium', tab === g.key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500 hover:text-slate-700']"
            @click="select(g.key)"
          >{{ g.label }}</button>
        </nav>
      </div>
      <div v-if="current" class="rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
        <h2 class="mb-4 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ current.label }}</h2>
        <component :is="components[current.key]" :key="current.key" :group="current" />
      </div>
    </div>
  </AdminLayout>
</template>
