<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowDownTrayIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ schoolYears: Array, report: Object })

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
const head = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
const COLUMNS = [
  ['students', 'Number of Students'], ['directors_list', "Students in the Director's List"], ['good_standing', 'In Good Standing'],
  ['substandard_gwa', 'Substandard GWA'], ['substandard_smct', 'Substandard SMCT (lower than 2.25)'], ['low_grade', 'With Low Grade'],
  ['best', 'Highest GWA'], ['worst', 'Lowest GWA'], ['problems', 'Academic and Behavioral Problems and Sanctions'],
]
const SEX_ROWS = [{ key: 'male', label: 'M' }, { key: 'female', label: 'F' }, { key: 'total', label: 'Total' }]
const chip = {
  null: ['Not started', 'bg-slate-100 text-slate-600'],
  draft: ['Draft', 'bg-amber-100 text-amber-800'],
  submitted: ['Submitted', 'bg-sky-100 text-sky-800'],
  checked: ['Checked', 'bg-indigo-100 text-indigo-800'],
  locked: ['Locked', 'bg-emerald-100 text-emerald-800'],
}

const finalOnly = ref(props.report.final_only)
const params = computed(() => ({ school_year_id: props.report.school_year.id, quarter: props.report.quarter, final: finalOnly.value ? 1 : 0 }))
const cell = (v, k) => (v === null || v === undefined ? '—' : ['best', 'worst'].includes(k) ? Number(v).toFixed(2) : v)
const missing = computed(() => props.report.coverage.filter((c) => !c.counted))

function go(extra) {
  router.get(route('scm.summary-report.index'), { ...params.value, ...extra }, { preserveState: false })
}
const pdfHref = computed(() => route('scm.summary-report.pdf', params.value))
const xlsxHref = computed(() => route('scm.summary-report.xlsx', params.value))
</script>

<template>
  <Head title="SCM Summary Report" />
  <AdminLayout title="SCM Summary Report">
    <div class="mx-auto max-w-6xl space-y-6">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <Link :href="route('scm.index', { school_year_id: report.school_year.id, quarter: report.quarter })" class="text-xs font-medium text-indigo-700 hover:underline">← SCM Documents</Link>
          <h1 class="mt-1 font-heading text-xl sm:text-2xl font-semibold tracking-tight text-slate-900">Summary Report for the {{ report.ordinal }} Scholarship Committee Meeting</h1>
          <p class="text-sm text-slate-500">{{ report.ordinal }} Quarter, Academic Year {{ report.school_year.name }} · built from the advisers' SCM packets</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <select :class="input" :value="report.school_year.id" @change="go({ school_year_id: $event.target.value })">
            <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">S.Y. {{ sy.name }}</option>
          </select>
          <select :class="input" :value="report.quarter" @change="go({ quarter: $event.target.value })">
            <option v-for="q in 4" :key="q" :value="q">Quarter {{ q }}</option>
          </select>
          <a :href="pdfHref" target="_blank" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">
            <DocumentTextIcon class="h-4 w-4" /> PDF
          </a>
          <a :href="xlsxHref" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
            <ArrowDownTrayIcon class="h-4 w-4" /> Excel
          </a>
        </div>
      </div>

      <label class="flex items-center gap-2 text-sm text-slate-600">
        <input v-model="finalOnly" type="checkbox" class="rounded border-slate-300" @change="go({ final: finalOnly ? 1 : 0 })" />
        Final packets only (leave out drafts the advisers have not submitted yet)
      </label>

      <p v-if="report.tentative" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <span class="font-semibold">TENTATIVE</span> — {{ report.total.sections_final }} of {{ report.total.sections }} sections are final<template v-if="report.total.sections_draft">, {{ report.total.sections_draft }} counted from drafts</template><template v-if="missing.length">, {{ missing.length }} not counted</template>.
        The numbers change as the advisers finalize their packets; the PDF and Excel are marked tentative too.
      </p>

      <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table v-stack-table class="w-full text-sm">
          <thead class="bg-slate-50/80">
            <tr>
              <th :class="[head, 'px-3 py-2.5 text-left']">Grade Level</th>
              <th :class="[head, 'px-2 py-2.5 text-center']">Sex</th>
              <th v-for="c in COLUMNS" :key="c[0]" :class="[head, 'px-3 py-2.5 text-center normal-case']">{{ c[1] }}</th>
              <th :class="[head, 'px-3 py-2.5 text-center']">Sections</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="r in [...report.rows, { ...report.total, level: null }]" :key="r.level ?? 'total'">
              <tr v-for="(s, i) in SEX_ROWS" :key="s.key" :class="[i === 0 ? (r.level === null ? 'border-t-2 border-slate-300' : 'border-t border-slate-200') : 'border-t border-slate-100', r.level === null ? 'bg-slate-50' : '']">
                <td v-if="i === 0" rowspan="3" class="px-3 py-2 align-middle font-medium text-slate-800" :class="{ 'font-semibold': r.level === null }">{{ r.level === null ? 'TOTAL' : 'Grade ' + r.level }}</td>
                <td class="px-2 py-1.5 text-center text-xs" :class="s.key === 'total' ? 'font-semibold text-slate-800' : 'text-slate-500'">{{ s.label }}</td>
                <td v-for="c in COLUMNS" :key="c[0]" class="px-3 py-1.5 text-center tabular-nums" :class="{ 'font-semibold': s.key === 'total' }">{{ cell(s.key === 'total' ? r[c[0]] : r[s.key][c[0]], c[0]) }}</td>
                <td v-if="i === 0" rowspan="3" class="px-3 py-2 text-center align-middle text-xs text-slate-500">{{ r.sections_final }} final<template v-if="r.sections_draft"> · {{ r.sections_draft }} draft</template> / {{ r.sections }}</td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
      <p class="text-xs text-slate-500">Highest GWA is the best (lowest) average and Lowest GWA the weakest (highest) among the counted students; grades are truncated, never rounded, to two decimals. Each grade level is split into M (male), F (female) and Total rows; Highest/Lowest GWA are taken within each row.</p>

      <div v-if="missing.length" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
        <p :class="[head, 'mb-2']">Sections not counted</p>
        <div class="flex flex-wrap gap-2">
          <span v-for="c in missing" :key="c.level + c.section" class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs" :class="chip[c.status][1]">
            G{{ c.level }} {{ c.section }} · {{ chip[c.status][0] }}
          </span>
        </div>
      </div>

      <div class="grid gap-4 rounded-xl ring-1 ring-slate-200/70 bg-white p-4 text-sm sm:grid-cols-2 shadow-sm">
        <div>
          <p :class="head">Prepared by</p>
          <p v-for="p in report.signatories.prepared" :key="p.name" class="mt-1"><span class="font-semibold uppercase text-slate-800">{{ p.name }}</span><br /><span class="text-slate-500">{{ p.title }}</span></p>
        </div>
        <div>
          <p :class="head">Verified and checked by</p>
          <p v-for="p in report.signatories.verified" :key="p.name" class="mt-1"><span class="font-semibold uppercase text-slate-800">{{ p.name }}</span><br /><span class="text-slate-500">{{ p.title }}</span></p>
          <p :class="[head, 'mt-3']">Noted by</p>
          <p v-for="p in report.signatories.noted" :key="p.name" class="mt-1"><span class="font-semibold uppercase text-slate-800">{{ p.name }}</span><br /><span class="text-slate-500">{{ p.title }}</span></p>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
