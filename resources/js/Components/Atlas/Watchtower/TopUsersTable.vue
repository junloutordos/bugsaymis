<script setup>
import { computed, ref } from 'vue'
import { ChevronDownIcon, ChevronUpIcon } from '@heroicons/vue/24/outline'
import { num, dateTime } from '@/Utils/watchtowerFormat'

const props = defineProps({ users: { type: Array, default: () => [] } })

const sortKey = ref('requests')
const dir = ref(-1)
function sortBy(key) {
  if (sortKey.value === key) dir.value *= -1
  else { sortKey.value = key; dir.value = -1 }
}
const rows = computed(() => [...props.users].sort((a, b) => {
  const av = a[sortKey.value], bv = b[sortKey.value]
  return (typeof av === 'string' ? av.localeCompare(bv) : av - bv) * dir.value
}))
const COLS = [
  { key: 'name', label: 'User' }, { key: 'role', label: 'Role' }, { key: 'requests', label: 'Requests', right: true },
  { key: 'modules', label: 'Modules', right: true }, { key: 'lastSeen', label: 'Last active', right: true },
]
</script>

<template>
  <p v-if="!users.length" class="py-6 text-center text-sm text-slate-500">No usage recorded yet.</p>
  <div v-else class="overflow-x-auto">
    <table v-stack-table class="w-full text-sm">
      <thead>
        <tr class="border-b border-slate-100 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
          <th v-for="c in COLS" :key="c.key" class="py-2 pr-4" :class="c.right ? 'text-right' : ''">
            <button type="button" class="inline-flex items-center gap-1 uppercase hover:text-slate-800" @click="sortBy(c.key)">
              {{ c.label }}
              <component :is="dir === 1 ? ChevronUpIcon : ChevronDownIcon" v-if="sortKey === c.key" class="h-3 w-3" />
            </button>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="u in rows" :key="u.user_id ?? 'aggregate'" class="border-b border-slate-50 last:border-0">
          <td class="py-2.5 pr-4 font-medium" :class="u.user_id ? 'text-slate-800' : 'text-slate-500 italic'">{{ u.name }}</td>
          <td class="py-2.5 pr-4 text-slate-600">{{ u.role }}</td>
          <td class="py-2.5 pr-4 text-right tabular-nums text-slate-800">{{ num(u.requests) }}</td>
          <td class="py-2.5 pr-4 text-right tabular-nums text-slate-600">{{ u.modules }}</td>
          <td class="whitespace-nowrap py-2.5 text-right text-xs tabular-nums text-slate-500">{{ dateTime(u.lastSeen) }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
