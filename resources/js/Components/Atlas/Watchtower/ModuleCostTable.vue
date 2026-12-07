<script setup>
import { ref } from 'vue'
import { InformationCircleIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import AppCard from '@/Components/AppCard.vue'
import { usd } from '@/Utils/watchtowerFormat'

defineProps({ modules: { type: Object, default: null } }) // { ready, rows, unallocated, method }
const showMethod = ref(false)
</script>

<template>
  <AppCard>
    <template #header>
      <div class="flex w-full items-center justify-between gap-3">
        <div class="flex items-center gap-2">
          <h3 class="font-heading text-sm font-semibold text-slate-900">Cost by module</h3>
          <AppBadge color="amber">Estimated</AppBadge>
        </div>
        <button type="button" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="showMethod = !showMethod">
          <InformationCircleIcon class="h-4 w-4" /> How is this estimated?
        </button>
      </div>
    </template>

    <ul v-if="showMethod && modules?.method?.length" class="mb-4 list-disc space-y-1 rounded-lg bg-slate-50 py-3 pl-8 pr-4 text-xs text-slate-600 ring-1 ring-slate-200/70">
      <li v-for="(rule, i) in modules.method" :key="i">{{ rule }}</li>
    </ul>

    <p v-if="!modules?.ready" class="py-6 text-center text-sm text-slate-500">
      Module estimates appear after a few days of usage.
    </p>
    <div v-else class="overflow-x-auto">
      <table v-stack-table class="w-full text-sm">
        <thead>
          <tr class="border-b border-slate-100 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">
            <th class="py-2 pr-4">Module</th>
            <th class="py-2 pr-4 text-right">Direct</th>
            <th class="py-2 pr-4 text-right">Shared</th>
            <th class="py-2 pr-4 text-right">Database</th>
            <th class="py-2 pr-4 text-right">Estimated total</th>
            <th class="py-2 text-right">Share</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in modules.rows" :key="r.module_key" class="border-b border-slate-50 last:border-0">
            <td class="py-2.5 pr-4 font-medium text-slate-800">{{ r.module_name }}</td>
            <td class="py-2.5 pr-4 text-right tabular-nums text-slate-600">{{ usd(r.direct) }}</td>
            <td class="py-2.5 pr-4 text-right tabular-nums text-slate-600">{{ usd(r.shared) }}</td>
            <td class="py-2.5 pr-4 text-right tabular-nums text-slate-600">{{ usd(r.database) }}</td>
            <td class="py-2.5 pr-4 text-right font-semibold tabular-nums text-slate-900">{{ usd(r.total) }}</td>
            <td class="py-2.5 text-right">
              <div class="flex items-center justify-end gap-2">
                <div class="h-1.5 w-16 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-indigo-500" :style="{ width: r.sharePct + '%' }" /></div>
                <span class="w-10 text-right text-xs tabular-nums text-slate-500">{{ r.sharePct }}%</span>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </AppCard>
</template>
