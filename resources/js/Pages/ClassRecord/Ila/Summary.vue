<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import WatSignModal from '@/Pages/ClassRecord/Wat/components/WatSignModal.vue'
import { DocumentArrowDownIcon, PaperAirplaneIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  schoolYear: String,
  sections: Array,
  sectionId: Number,
  quarter: Number,
  data: Object,
  workflow: Object,
})

const QUARTERS = [1, 2, 3, 4]
const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'

function go(section, quarter) {
  router.get(route('class-records.ila-summary.index'), { section, quarter }, { preserveScroll: true, preserveState: false })
}

const pct = v => (v === null || v === undefined ? '—' : `${Number(v).toLocaleString('en-PH', { maximumFractionDigits: 1 })}%`)

const statusTone = computed(() => ({
  draft: 'bg-slate-100 text-slate-600',
  awaiting_cid: 'bg-amber-100 text-amber-700',
  awaiting_director: 'bg-amber-100 text-amber-700',
  approved: 'bg-emerald-100 text-emerald-700',
}[props.workflow.status] ?? 'bg-slate-100 text-slate-600'))

const signing = ref(false)
const showSign = ref(false)
const signError = ref('')

function confirmSign({ pin }) {
  signing.value = true
  signError.value = ''
  router.post(route('class-records.ila-summary.submit'), { section_id: props.sectionId, quarter: props.quarter, pin }, {
    preserveScroll: true,
    onSuccess: () => { showSign.value = false },
    onError: e => { signError.value = Object.values(e)[0] || 'Could not submit.' },
    onFinish: () => { signing.value = false },
  })
}
</script>

<template>
  <Head title="Summary of ILA Compliance" />
  <AdminLayout title="Summary of ILA Compliance">
    <div class="space-y-6">
      <div class="flex flex-wrap items-end gap-3">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Summary of ILA Compliance</h1>
          <p class="text-sm text-slate-500">SY {{ schoolYear }}</p>
        </div>
        <div class="ml-auto flex flex-wrap items-center gap-2">
          <select :class="input" :value="sectionId" @change="go($event.target.value, quarter)">
            <option v-for="s in sections" :key="s.id" :value="s.id">{{ s.label }}</option>
          </select>
          <select :class="input" :value="quarter" @change="go(sectionId, $event.target.value)">
            <option v-for="q in QUARTERS" :key="q" :value="q">Quarter {{ q }}</option>
          </select>
        </div>
      </div>

      <div v-if="!data" class="rounded-xl border border-slate-100 bg-white p-6 text-sm text-slate-500">
        No section has an ILP subject this school year.
      </div>

      <template v-else>
        <div class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-100 bg-white p-4">
          <span :class="['rounded-full px-3 py-1 text-xs font-semibold', statusTone]">{{ workflow.status_label }}</span>
          <span class="text-sm text-slate-500">
            {{ data.totals.students }} scholars · {{ data.totals.compliant }} compliant · {{ data.totals.noncompliant }} noncompliant
          </span>
          <div class="ml-auto flex gap-2">
            <a :href="workflow.pdf_url" target="_blank"
               class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
              <DocumentArrowDownIcon class="h-4 w-4" /> PDF
            </a>
            <button v-if="workflow.can_submit" type="button"
                    class="inline-flex items-center gap-1.5 bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium"
                    @click="showSign = true">
              <PaperAirplaneIcon class="h-4 w-4" /> Sign &amp; send to CID Chief
            </button>
          </div>
        </div>

        <div v-if="workflow.returned" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
          <strong>Returned by {{ workflow.returned.by }}.</strong> {{ workflow.returned.reason }}
        </div>

        <div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
          <table v-stack-table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th class="px-3 py-2.5 w-12">No.</th>
                <th class="px-3 py-2.5">Name of Student</th>
                <th v-for="s in data.subjects" :key="s.class_record_id" class="px-3 py-2.5 text-center">{{ s.name }}</th>
                <th class="px-3 py-2.5 text-center">Percentage</th>
                <th class="px-3 py-2.5 text-center">Remarks</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="r in data.rows" :key="r.no">
                <td class="px-3 py-2 text-slate-500">{{ r.no }}.</td>
                <td class="px-3 py-2 font-medium text-slate-800">{{ r.name }}</td>
                <td v-for="(c, i) in r.cells" :key="i" class="px-3 py-2 text-center tabular-nums">{{ c ? `${c[0]}/${c[1]}` : '—' }}</td>
                <td class="px-3 py-2 text-center tabular-nums">{{ pct(r.percentage) }}</td>
                <td class="px-3 py-2 text-center">
                  <span v-if="r.remark" :class="['rounded-full px-2 py-0.5 text-xs font-semibold', r.remark === 'Compliant' ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700']">{{ r.remark }}</span>
                  <span v-else class="text-slate-400">—</span>
                </td>
              </tr>
              <tr v-if="!data.rows.length">
                <td :colspan="data.subjects.length + 4" class="px-3 py-6 text-center text-slate-500">No scholars on the quarter's rosters yet.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </div>

    <WatSignModal
      :show="showSign"
      title="Sign the Summary of ILA Compliance"
      subtitle="Your e-signature will be affixed"
      :summary="data ? [{ label: 'Section', value: data.section_label }, { label: 'Quarter', value: `Q${quarter}` }, { label: 'Scholars', value: String(data.totals.students) }] : []"
      consequence="The numbers are frozen as shown and sent to the CID Chief, then the Campus Director. They can return it to you."
      :has-pin="workflow.has_pin"
      :signature-uri="workflow.signature_uri"
      :loading="signing"
      :server-error="signError"
      confirm-label="Sign & send"
      @confirm="confirmSign"
      @cancel="showSign = false"
    />
  </AdminLayout>
</template>
