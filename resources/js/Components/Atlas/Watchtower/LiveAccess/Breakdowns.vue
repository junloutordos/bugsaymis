<script setup>
import { computed } from 'vue'
import AppCard from '@/Components/AppCard.vue'

const props = defineProps({
  breakdown: { type: Object, default: () => ({}) },
  device: { type: String, default: null },
  module: { type: String, default: null },
})
const emit = defineEmits(['update:device', 'update:module'])

const groups = computed(() => [
  { key: 'devices', title: 'Devices', filter: 'device' },
  { key: 'os', title: 'Operating system' },
  { key: 'browsers', title: 'Browser' },
  { key: 'modules', title: 'Modules in use', filter: 'module' },
].map((g) => {
  const entries = Object.entries(props.breakdown?.[g.key] ?? {}).slice(0, 6)
  const max = Math.max(1, ...entries.map(([, n]) => n))
  return { ...g, rows: entries.map(([name, count]) => ({ name, count, pct: Math.round((count / max) * 100) })) }
}))

const active = (group, name) => (group.filter === 'device' ? props.device : group.filter === 'module' ? props.module : null) === name
const toggle = (group, name) => group.filter && emit(`update:${group.filter}`, active(group, name) ? null : name)
</script>

<template>
  <div class="space-y-4">
    <AppCard v-for="g in groups" :key="g.key" :title="g.title" padding="sm">
      <p v-if="!g.rows.length" class="text-xs text-slate-400">Nothing yet.</p>
      <component
        :is="g.filter ? 'button' : 'div'" v-for="row in g.rows" :key="row.name" :type="g.filter ? 'button' : undefined"
        class="mb-1.5 block w-full rounded text-left last:mb-0" :class="active(g, row.name) ? 'ring-2 ring-indigo-500' : ''"
        @click="toggle(g, row.name)"
      >
        <span class="flex justify-between gap-2 text-xs">
          <span class="truncate text-slate-600" :class="g.key === 'devices' ? 'capitalize' : ''">{{ row.name }}</span>
          <span class="font-semibold tabular-nums text-slate-900">{{ row.count }}</span>
        </span>
        <span class="mt-0.5 block h-1.5 rounded-full bg-slate-100"><span class="block h-1.5 rounded-full bg-indigo-500" :style="{ width: `${row.pct}%` }" /></span>
      </component>
    </AppCard>
  </div>
</template>
