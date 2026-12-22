<script setup>
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({ users: { type: Array, required: true } })

const FLAGS = {
  no_rule: 'No rule yet',
  self_escalated: 'Passed up: ratee holds the position',
  vacant_escalated: 'Passed up: vacant',
  two_holders: 'Two holders',
  no_rater: 'No rater found',
}

const search = ref('')
const userId = ref('')
const rows = ref([])
const loading = ref(false)
const failed = ref(false)

const matches = computed(() => {
  const term = search.value.trim().toLowerCase()
  return term ? props.users.filter((u) => u.name.toLowerCase().includes(term)) : props.users
})

watch(userId, async (id) => {
  rows.value = []
  failed.value = false
  if (!id) return
  loading.value = true
  try {
    const { data } = await axios.get(route('ipcr-v2.rating-chain.check', id))
    if (userId.value === id) rows.value = data.rows
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="space-y-4">
    <div class="grid gap-3 sm:grid-cols-2">
      <AppInput v-model="search" label="Search by name" placeholder="Type a name" />
      <AppSelect v-model="userId" label="Person" placeholder="Choose a person">
        <option v-for="user in matches" :key="user.id" :value="String(user.id)">{{ user.name }}</option>
      </AppSelect>
    </div>

    <p v-if="loading" class="text-sm text-slate-500">Checking…</p>
    <p v-else-if="failed" class="text-sm text-red-600">Could not check this person. Try again.</p>
    <EmptyState v-else-if="!userId" title="Choose a person" subtitle="See everything they are rated on, who rates each row, and why." />
    <EmptyState v-else-if="!rows.length" title="Nothing to rate this term" subtitle="No loads, committee seats or assigned work plans were found." />
    <AppTable v-else>
      <template #head>
        <tr>
          <th class="px-4 py-3 text-left">Row</th>
          <th class="px-4 py-3 text-left">Rater</th>
          <th class="px-4 py-3 text-left">Why</th>
        </tr>
      </template>
      <tr v-for="(row, i) in rows" :key="i" class="border-t border-slate-100 align-top">
        <td class="px-4 py-3 text-sm">
          <span class="font-medium text-slate-900">{{ row.label }}</span>
          <span v-if="row.indicator && row.indicator !== row.label" class="mt-0.5 block text-xs text-slate-500">{{ row.indicator }}</span>
        </td>
        <td class="px-4 py-3 text-sm text-slate-800">{{ row.rater_name ?? 'No rater found' }}</td>
        <td class="px-4 py-3 text-sm text-slate-500">
          {{ row.reason }}
          <span v-if="row.flags.length" class="mt-1 flex flex-wrap gap-1">
            <AppBadge v-for="flag in row.flags" :key="flag" color="amber">{{ FLAGS[flag] ?? flag }}</AppBadge>
          </span>
        </td>
      </tr>
    </AppTable>
  </div>
</template>
