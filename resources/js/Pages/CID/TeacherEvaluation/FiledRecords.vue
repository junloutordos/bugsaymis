<script setup>
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

defineProps({ filings: Array })

const fmt = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')
</script>

<template>
  <Head title="Filed Records" />
  <AdminLayout title="Filed Records">
    <div class="mx-auto max-w-6xl space-y-6">
      <div>
        <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Filed Records</h1>
        <p class="mt-1 text-sm text-slate-500">Teacher evaluation packets filed under R-13-CID-206, with the signed copy once attached.</p>
      </div>

      <p v-if="!filings.length" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">No evaluation period has been filed yet.</p>

      <div v-else class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table v-stack-table class="w-full text-sm">
          <thead class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <tr>
              <th class="px-4 py-2">Evaluation period</th>
              <th class="px-4 py-2">File code</th>
              <th class="px-4 py-2">Filed</th>
              <th class="px-4 py-2">Filed by</th>
              <th class="px-4 py-2">Signed copy</th>
              <th class="px-4 py-2" />
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="f in filings" :key="f.period_id">
              <td class="px-4 py-2.5 font-medium text-slate-800">{{ f.period }}</td>
              <td class="px-4 py-2.5 text-slate-600">{{ f.file_code }} v{{ f.version }}</td>
              <td class="px-4 py-2.5 text-slate-600">
                {{ fmt(f.filed_at) }}
                <span v-if="f.incomplete_count" class="block text-xs text-amber-700">{{ f.incomplete_count }} incomplete teacher(s)</span>
              </td>
              <td class="px-4 py-2.5 text-slate-600">{{ f.filed_by ?? '—' }}</td>
              <td class="px-4 py-2.5" :class="f.has_scan ? 'text-emerald-700' : 'text-slate-500'">{{ f.has_scan ? 'Attached' : 'Not yet attached' }}</td>
              <td class="whitespace-nowrap px-4 py-2.5 text-right">
                <AppActionCell>
                  <AppIconButton intent="open" label="Open packet PDF" external :href="route('cid.teacher-evaluations.filing.packet', f.period_id)" />
                  <AppIconButton intent="open" label="Open signed copy" external v-if="f.has_scan" :href="route('cid.teacher-evaluations.filing.scan.download', f.period_id)" />
                </AppActionCell>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </AdminLayout>
</template>
