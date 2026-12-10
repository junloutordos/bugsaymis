<script setup>
import { fmtDateTime } from '@/Utils/delegation'

defineProps({ rows: { type: Array, default: () => [] } })
</script>

<template>
  <div>
    <p v-if="!rows.length" class="text-sm text-slate-500">Nothing has been decided under this delegation yet.</p>
    <template v-else>
      <!-- phone: stacked -->
      <ul class="divide-y divide-slate-100 sm:hidden">
        <li v-for="r in rows" :key="r.id" class="py-3">
          <p class="text-sm font-medium text-slate-900">{{ r.subject }}</p>
          <p class="text-xs text-slate-500">{{ r.action }}{{ r.stage ? ` · ${r.stage}` : '' }} · {{ r.by }}</p>
          <p class="text-xs text-slate-400">{{ fmtDateTime(r.at) }}</p>
        </li>
      </ul>
      <!-- tablet and up -->
      <table class="hidden w-full text-sm sm:table">
        <thead>
          <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <th class="pb-2 pr-4">When</th><th class="pb-2 pr-4">Action</th><th class="pb-2 pr-4">Item</th><th class="pb-2">Done by</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in rows" :key="r.id">
            <td class="whitespace-nowrap py-2.5 pr-4 text-slate-500">{{ fmtDateTime(r.at) }}</td>
            <td class="py-2.5 pr-4 text-slate-800">{{ r.action }}<span v-if="r.stage" class="text-slate-400"> · {{ r.stage }}</span></td>
            <td class="py-2.5 pr-4 text-slate-800">{{ r.subject }}</td>
            <td class="py-2.5 text-slate-700">{{ r.by }}</td>
          </tr>
        </tbody>
      </table>
    </template>
  </div>
</template>
