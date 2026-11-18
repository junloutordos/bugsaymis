<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'
import MonitoringTab from './Partials/MonitoringTab.vue'
import ResultsTab from './Partials/ResultsTab.vue'
import FollowUpTab from './Partials/FollowUpTab.vue'
import FilingTab from './Partials/FilingTab.vue'

const props = defineProps({ period: Object, counts: Object })

const tab = ref('overview')
const busy = ref(false)

function setCampusOnly(value) {
  router.put(route('cid.teacher-evaluations.campus-only', props.period.id), { campus_only: value }, { preserveScroll: true })
}
const error = ref('')
const gate = ref(null) // { incomplete: n } when close is blocked

const TABS = [{ key: 'overview', label: 'Overview' }, { key: 'monitoring', label: 'Monitoring' }, { key: 'results', label: 'Results' }, { key: 'followup', label: 'Follow-up' }, { key: 'filing', label: 'Filing' }]
const STATUS = {
  draft: 'bg-slate-100 text-slate-600', open: 'bg-emerald-50 text-emerald-700',
  closed: 'bg-amber-50 text-amber-700', finalized: 'bg-sky-50 text-sky-700',
}

const n = (k) => Number(props.counts?.[k] ?? 0)
const total = computed(() => ['pending', 'in_progress', 'submitted', 'excused'].reduce((s, k) => s + n(k), 0))
const done = computed(() => n('submitted') + n('excused'))
const pct = computed(() => (total.value ? Math.round((done.value / total.value) * 100) : 0))
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—')

async function act(name, payload = {}) {
  busy.value = true
  error.value = ''
  try {
    await axios.post(route(`cid.teacher-evaluations.${name}`, props.period.id), payload)
    gate.value = null
    router.reload()
  } catch (e) {
    if (name === 'close' && e.response?.data?.incomplete !== undefined) gate.value = e.response.data
    else error.value = e.response?.data?.message ?? 'Something went wrong.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Head :title="period.name" />
  <AdminLayout :title="period.name">
    <div class="mx-auto max-w-6xl space-y-6">
      <Link :href="route('cid.teacher-evaluations.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700">
        <ArrowLeftIcon class="h-4 w-4" /> All periods
      </Link>

      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div class="flex items-center gap-2">
            <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ period.name }}</h1>
            <span class="rounded-full px-2 py-0.5 text-xs font-medium capitalize" :class="STATUS[period.status]">{{ period.status }}</span>
          </div>
          <p class="mt-1 text-sm text-slate-500">{{ period.school_year }} · {{ period.term }} · {{ period.form }} · Scheduled {{ fmt(period.opens_on) }} – {{ fmt(period.closes_on) }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button v-if="period.status === 'draft'" :disabled="busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="act('open')">Open evaluation</button>
          <button v-if="period.status === 'open'" :disabled="busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="act('sync')">Sync students</button>
          <button v-if="period.status === 'open'" :disabled="busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-60" @click="act('close')">Close evaluation</button>
          <button v-if="period.status === 'closed'" :disabled="busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="act('reopen')">Reopen</button>
          <button v-if="period.status === 'closed'" :disabled="busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="act('finalize')">Finalize results</button>
        </div>
      </div>

      <label v-if="period.status !== 'finalized'" class="flex items-start gap-3 rounded-lg border border-slate-200 bg-white p-4 text-sm">
        <input
          type="checkbox"
          class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
          :checked="period.campus_only"
          @change="setCampusOnly($event.target.checked)"
        />
        <span>
          <span class="font-medium text-slate-800">Students must evaluate on the campus network</span>
          <span class="mt-0.5 block text-slate-500">Keeps parents from answering for their child. Turn this off only if students on campus are being blocked, for example when the campus internet address has changed.</span>
        </span>
      </label>

      <div v-if="period.status !== 'draft'" class="flex flex-wrap gap-2 text-sm">
        <a :href="route('cid.teacher-evaluations.reports.completion', [period.id, 'pdf'])" target="_blank" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Completion PDF</a>
        <a :href="route('cid.teacher-evaluations.reports.completion', [period.id, 'xlsx'])" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Completion Excel</a>
        <template v-if="period.status === 'finalized'">
          <a :href="route('cid.teacher-evaluations.reports.consolidated', [period.id, 'pdf'])" target="_blank" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Consolidated PDF</a>
          <a :href="route('cid.teacher-evaluations.reports.consolidated', [period.id, 'pdf']) + '?comments=1'" target="_blank" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Consolidated PDF + comments</a>
          <a :href="route('cid.teacher-evaluations.reports.consolidated', [period.id, 'xlsx'])" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Consolidated Excel</a>
          <a :href="route('cid.teacher-evaluations.reports.summary-xlsx', period.id)" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Summary Excel</a>
        </template>
      </div>

      <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

      <nav class="flex gap-1 border-b border-slate-200">
        <button v-for="t in TABS" :key="t.key" class="-mb-px border-b-2 px-4 py-2 text-sm font-medium" :class="tab === t.key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'" @click="tab = t.key">{{ t.label }}</button>
      </nav>

      <section v-if="tab === 'overview'" class="space-y-4">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Evaluations</div><div class="mt-1 text-2xl font-semibold text-slate-900">{{ total.toLocaleString('en-PH') }}</div></div>
          <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Submitted</div><div class="mt-1 text-2xl font-semibold text-emerald-700">{{ n('submitted').toLocaleString('en-PH') }}</div></div>
          <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pending</div><div class="mt-1 text-2xl font-semibold text-amber-700">{{ (n('pending') + n('in_progress')).toLocaleString('en-PH') }}</div></div>
          <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Excused</div><div class="mt-1 text-2xl font-semibold text-slate-700">{{ n('excused').toLocaleString('en-PH') }}</div></div>
        </div>
        <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
          <div class="flex justify-between text-sm text-slate-600"><span>Overall completion</span><span class="font-medium">{{ pct }}%</span></div>
          <div class="mt-2 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-indigo-600 transition-all" :style="{ width: pct + '%' }" /></div>
        </div>
      </section>
      <MonitoringTab v-else-if="tab === 'monitoring'" :period="period" :key="period.status" />
      <ResultsTab v-else-if="tab === 'results'" :period="period" :key="period.status" />
      <template v-else-if="tab === 'followup' || tab === 'filing'">
        <p v-if="period.status !== 'finalized'" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">Follow-up starts once results are finalized and released.</p>
        <FollowUpTab v-else-if="tab === 'followup'" :period="period" />
        <FilingTab v-else :period="period" />
      </template>
    </div>

    <div v-if="gate" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4" @click.self="gate = null">
      <div class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl">
        <h2 class="font-heading text-lg font-semibold text-slate-900">Some evaluations are incomplete</h2>
        <p class="text-sm text-slate-600">{{ gate.incomplete.toLocaleString('en-PH') }} student evaluation(s) have not been submitted. Closing now leaves them as missed. You can still reopen the period before results are finalized.</p>
        <div class="flex justify-end gap-2">
          <button class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="gate = null">Keep open</button>
          <button :disabled="busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-60" @click="act('close', { force: true })">Close anyway</button>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
