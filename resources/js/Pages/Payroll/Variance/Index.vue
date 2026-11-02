<script setup>
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { ArrowUpTrayIcon, DocumentArrowDownIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periods: Array, runs: Array })

const periodId = ref(props.periods[0]?.id ?? null)
const filename = ref('')
const fileData = ref(null)
const sheets = ref([])
const chosen = ref('')
const busy = ref(false)
const error = ref('')
const runId = ref(null)
const result = ref(null)
const kind = ref('all')

const KIND = {
  real: ['Real difference', 'red'], rounding: ['Rounding', 'slate'], missing_in_mis: ['Only in Excel', 'amber'], missing_in_excel: ['Only in MIS', 'amber'],
}
const peso = (v) => (v === null || v === undefined ? '—' : (Number(v) < 0 ? '-' : '') + '₱' + Math.abs(Number(v)).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const when = (iso) => new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })

const summary = computed(() => result.value?.summary)
const shown = computed(() => (result.value?.details ?? []).filter((d) => kind.value === 'all' || d.kind === kind.value))
const tiles = computed(() => !summary.value ? [] : [
  { label: 'Matched employees', value: summary.value.matched },
  { label: 'Real differences', value: summary.value.real, tone: summary.value.real ? 'text-danger-600' : '' },
  { label: 'Rounding only', value: summary.value.rounding },
  { label: 'Missing on one side', value: summary.value.missing_in_mis + summary.value.missing_in_excel },
])

function pick(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (!file) return
  if (file.size > 10 * 1024 * 1024) { error.value = 'The file is larger than 10 MB.'; return }
  const reader = new FileReader()
  reader.onload = () => { fileData.value = reader.result; filename.value = file.name; sheets.value = []; chosen.value = ''; error.value = '' }
  reader.readAsDataURL(file)
}

async function compare(sheet = null) {
  busy.value = true
  error.value = ''
  try {
    const { data } = await axios.post(route('payroll.variance.compare', periodId.value), { file_base64: fileData.value, filename: filename.value, sheet: sheet || undefined })
    if (data.choose_sheet) { sheets.value = data.sheets; return }
    sheets.value = []
    runId.value = data.run_id
    const detail = await axios.get(route('payroll.variance.show', data.run_id))
    result.value = detail.data.run
    kind.value = 'all'
  } catch (e) {
    error.value = e.response?.data?.errors?.file_base64?.[0] ?? e.response?.data?.message ?? 'The comparison failed.'
  } finally {
    busy.value = false
  }
}

async function openRun(id) {
  const { data } = await axios.get(route('payroll.variance.show', id))
  runId.value = id
  result.value = data.run
  kind.value = 'all'
}
</script>

<template>
  <Head title="MIS vs Excel" />
  <AdminLayout title="MIS vs Excel">
    <div class="space-y-5">
      <AppPageHeader data-help="var-header" title="MIS vs Excel" subtitle="Compare the payroll computed in the MIS with Accounting's Excel for the same month. Differences of ₱0.05 or less are shown as rounding." />

      <EmptyState v-if="!periods.length" title="No payroll yet" subtitle="Start a payroll period first, then compare it here." />
      <template v-else>
        <section data-help="var-upload" class="space-y-3 rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
          <div class="flex flex-wrap items-end gap-3">
            <label class="text-sm"><span class="mb-1 block font-medium text-slate-700">Payroll month</span>
              <select v-model="periodId" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.label }} — {{ p.payroll_no }}</option>
              </select></label>
            <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-slate-700 hover:border-indigo-300">
              <ArrowUpTrayIcon class="h-4 w-4" /> {{ filename || 'Choose Accounting’s Excel (.xlsx)' }}
              <input type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="sr-only" @change="pick" />
            </label>
            <AppButton :disabled="!fileData || !!sheets.length" :loading="busy" @click="compare()">Compare</AppButton>
          </div>
          <div v-if="sheets.length" class="flex flex-wrap items-end gap-3 rounded-lg bg-warning-50/60 p-3 text-sm">
            <p class="text-warning-700">No sheet for that month was found. Which sheet should be used?</p>
            <select v-model="chosen" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"><option value="" disabled>Choose a sheet…</option><option v-for="s in sheets" :key="s" :value="s">{{ s }}</option></select>
            <AppButton size="sm" :disabled="!chosen" :loading="busy" @click="compare(chosen)">Use this sheet</AppButton>
          </div>
          <p v-if="error" class="text-sm text-danger-600">{{ error }}</p>
        </section>

        <template v-if="result">
          <div data-help="var-tiles" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div v-for="t in tiles" :key="t.label" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
              <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t.label }}</p>
              <p :class="['mt-1 text-xl font-semibold tabular-nums', t.tone || 'text-slate-900']">{{ t.value }}</p>
            </div>
          </div>
          <div class="rounded-xl bg-white p-4 text-sm ring-1 ring-slate-200/70">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Net pay</p>
            <p class="mt-1 tabular-nums text-slate-700">Excel {{ peso(summary.totals.excel.net) }} · MIS {{ peso(summary.totals.mis.net) }} ·
              <span :class="summary.totals.diff.net ? 'font-semibold text-danger-600' : 'font-semibold text-success-700'">difference {{ peso(summary.totals.diff.net) }}</span></p>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <button v-for="k in ['all', 'real', 'rounding', 'missing_in_mis', 'missing_in_excel']" :key="k" type="button"
              :class="['rounded-full px-3 py-1 text-sm', kind === k ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:ring-indigo-300']" @click="kind = k">{{ k === 'all' ? 'All' : KIND[k][0] }}</button>
            <AppButton as="a" :href="route('payroll.variance.export', runId)" variant="secondary" size="sm" class="sm:ml-auto"><DocumentArrowDownIcon class="h-4 w-4" /> Download as Excel</AppButton>
          </div>

          <EmptyState v-if="!shown.length" title="Nothing to show" :subtitle="result.details.length ? 'No differences of this kind.' : 'The MIS matches Accounting’s Excel.'" />
          <div v-else class="overflow-x-auto rounded-xl bg-white ring-1 ring-slate-200/70">
            <table class="min-w-full text-sm">
              <thead><tr class="bg-slate-50 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500"><th class="px-4 py-2.5">Employee</th><th class="px-4 py-2.5">Item</th><th class="px-4 py-2.5 text-right">Excel</th><th class="px-4 py-2.5 text-right">MIS</th><th class="px-4 py-2.5 text-right">Difference</th><th class="px-4 py-2.5">Kind</th></tr></thead>
              <tbody>
                <tr v-for="(d, i) in shown" :key="i" class="border-t border-slate-100">
                  <td class="px-4 py-2 font-medium text-slate-800">{{ d.name }}</td>
                  <td class="px-4 py-2 text-slate-600">{{ d.label || '—' }}</td>
                  <td class="px-4 py-2 text-right tabular-nums">{{ peso(d.excel) }}</td>
                  <td class="px-4 py-2 text-right tabular-nums">{{ peso(d.mis) }}</td>
                  <td :class="['px-4 py-2 text-right tabular-nums', d.kind === 'real' ? 'font-semibold text-danger-600' : 'text-slate-600']">{{ d.diff === null ? '—' : peso(d.diff) }}</td>
                  <td class="px-4 py-2"><AppBadge :color="KIND[d.kind][1]">{{ KIND[d.kind][0] }}</AppBadge></td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <section v-if="runs.length" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
          <h2 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Earlier comparisons</h2>
          <ul class="mt-2 divide-y divide-slate-100 text-sm">
            <li v-for="r in runs" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
              <span class="text-slate-800">{{ r.period }} <span class="text-xs text-slate-400">· {{ r.filename }} · sheet {{ r.sheet }}</span></span>
              <span class="text-xs text-slate-500">{{ r.summary.real }} real · {{ r.summary.rounding }} rounding · {{ r.by }}, {{ when(r.at) }}</span>
              <AppButton size="sm" variant="secondary" @click="openRun(r.id)">Open</AppButton>
            </li>
          </ul>
        </section>
      </template>
    </div>
  </AdminLayout>
</template>
