<script setup>
import { ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon, ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object, summary: Object, sheets: Array, followup: Object, release_signature: Object })
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

const busy = ref('')
const error = ref('')
const comment = ref('')
const returnNote = ref('')
const showReturn = ref(false)
const PLAN = { draft: 'Being drafted by your Academic Unit Head', awaiting_teacher: 'Waiting for your agreement', awaiting_auh: 'Waiting for the Academic Unit Head', awaiting_chief: 'Waiting for the CID Chief', approved: 'Approved — in progress', completed: 'Completed' }
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

async function call(label, fn) {
  busy.value = label
  error.value = ''
  try { await fn(); router.reload({ preserveScroll: true }) }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
  finally { busy.value = '' }
}
const ack = () => call('ack', () => axios.post(route('my-evaluations.conference.acknowledge', props.period.id), { comment: comment.value }))
const agree = () => call('agree', () => axios.post(route('my-evaluations.plan.agree', props.period.id)))
const sendBack = () => call('return', async () => { await axios.post(route('my-evaluations.plan.return', props.period.id), { note: returnNote.value }); showReturn.value = false })
const progress = (a, status) => call('progress', () => axios.put(route('my-evaluations.plan.progress', [props.period.id, a.id]), { status }))
</script>

<template>
  <Head :title="period.name" />
  <AdminLayout title="My Evaluations">
    <div class="mx-auto max-w-4xl space-y-6">
      <Link :href="route('my-evaluations.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeftIcon class="h-4 w-4" /> All evaluations</Link>

      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ period.name }}</h1>
          <p class="text-sm text-slate-500">{{ period.range }}</p>
          <p v-if="release_signature" class="mt-0.5 text-xs text-slate-500">Released and signed by {{ release_signature.name }} · {{ release_signature.signed_at }}</p>
        </div>
        <div class="flex items-center gap-4">
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">Overall mean</div><div class="text-3xl font-semibold text-slate-900">{{ fmt(summary.overall) }}</div></div>
          <a :href="route('my-evaluations.pdf', period.id)" target="_blank" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700"><ArrowDownTrayIcon class="h-4 w-4" /> PDF</a>
        </div>
      </div>

      <article v-for="s in sheets" :key="s.result_id" class="space-y-5 rounded-xl border border-slate-200 bg-white p-5">
        <header class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="font-heading text-lg font-semibold text-slate-900">{{ s.subject }}</h2>
            <p class="text-sm text-slate-500">Grade {{ s.grade_level }} · {{ s.respondents }} respondent{{ s.respondents === 1 ? '' : 's' }}</p>
          </div>
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">GWA</div><div class="text-2xl font-semibold text-slate-900">{{ fmt(s.gwa) }}</div></div>
        </header>

        <div v-for="sec in s.sections" :key="sec.id" class="rounded-lg border border-slate-200">
          <div class="flex items-center justify-between bg-slate-50 px-4 py-2 text-sm"><span class="font-medium text-slate-800">{{ sec.number }}. {{ sec.title }}</span><span class="font-semibold">{{ fmt(sec.mean) }}</span></div>
          <ul class="divide-y divide-slate-100">
            <li v-for="i in sec.items" :key="i.id" class="flex items-center gap-3 px-4 py-2 text-sm">
              <span class="flex-1 text-slate-600">{{ i.number }}. {{ i.text }}</span>
              <div class="h-1.5 w-20 shrink-0 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: ((i.mean ?? 0) / 5) * 100 + '%' }" /></div>
              <span class="w-10 shrink-0 text-right text-slate-800">{{ fmt(i.mean) }}</span>
            </li>
          </ul>
        </div>

        <div v-if="s.remarks" class="space-y-2 rounded-lg bg-slate-50 p-4 text-sm text-slate-700">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Summary of remarks</h3>
          <p v-if="s.remarks.positive"><span class="font-medium">Strengths:</span> {{ s.remarks.positive }}</p>
          <p v-if="s.remarks.suggestions"><span class="font-medium">Suggestions:</span> {{ s.remarks.suggestions }}</p>
        </div>

        <div v-if="s.comments_withheld" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Individual comments are not shown because too few students evaluated this subject to keep responses anonymous.</div>
        <div v-else class="grid gap-4 sm:grid-cols-2">
          <div><h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Strong points</h3>
            <ul class="space-y-1.5 text-sm text-slate-700"><li v-for="(c, i) in s.comments.strengths" :key="i" class="rounded-lg border border-slate-200 px-3 py-2">{{ c }}</li><li v-if="!s.comments.strengths.length" class="text-slate-400">None.</li></ul></div>
          <div><h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Suggestions</h3>
            <ul class="space-y-1.5 text-sm text-slate-700"><li v-for="(c, i) in s.comments.suggestions" :key="i" class="rounded-lg border border-slate-200 px-3 py-2">{{ c }}</li><li v-if="!s.comments.suggestions.length" class="text-slate-400">None.</li></ul></div>
        </div>
      </article>

      <section v-if="followup?.conference" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-heading text-lg font-semibold text-slate-900">Post-evaluation conference</h2>
        <p v-if="followup.conference.status === 'to_schedule'" class="text-sm text-slate-500">The CID will schedule a conference with you and your Academic Unit Head.</p>
        <p v-else-if="followup.conference.status === 'scheduled'" class="text-sm text-slate-700">Scheduled for <strong>{{ when(followup.conference.scheduled_at) }}</strong><span v-if="followup.conference.venue"> at {{ followup.conference.venue }}</span>.</p>
        <p v-else-if="followup.conference.status === 'cancelled'" class="text-sm text-slate-500">The conference was cancelled and will be rescheduled.</p>
        <template v-else>
          <p class="text-sm text-slate-700">Held {{ when(followup.conference.held_at) }}.</p>
          <div v-if="followup.conference.notes" class="whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Conference notes (visible only to you, your Academic Unit Head and the CID)</span>{{ followup.conference.notes }}</div>
          <div v-if="!followup.conference.acknowledged" class="space-y-2">
            <textarea v-model="comment" rows="2" maxlength="2000" placeholder="Optional comment…" class="app-input" />
            <button :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="ack">I acknowledge this conference</button>
          </div>
          <p v-else class="text-sm text-emerald-700">You acknowledged this conference.</p>
        </template>
      </section>

      <section v-if="followup?.plan" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-heading text-lg font-semibold text-slate-900">Improvement plan</h2>
        <p class="text-sm text-slate-600">{{ PLAN[followup.plan.status] }}</p>
        <p v-if="followup.plan.return_note && followup.plan.status === 'draft'" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Returned: {{ followup.plan.return_note }}</p>
        <ul v-if="followup.plan.status !== 'draft'" class="space-y-2">
          <li v-for="a in followup.plan.actions" :key="a.id" class="rounded-lg border border-slate-200 p-3 text-sm">
            <div class="font-medium text-slate-800">{{ a.focus }}</div><div class="text-slate-600">{{ a.action }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ a.timeline }}<span v-if="a.due_date"> · due {{ a.due_date }}</span> · {{ a.status.replace('_', ' ') }}</div>
            <div v-if="followup.plan.status === 'approved'" class="mt-2 flex gap-2">
              <button v-for="s in ['in_progress', 'done']" :key="s" :disabled="!!busy || a.status === s" class="rounded-lg border border-slate-200 bg-white px-3 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="progress(a, s)">{{ s === 'done' ? 'Mark done' : 'Mark in progress' }}</button>
            </div>
          </li>
        </ul>
        <div v-if="followup.plan.status === 'awaiting_teacher'" class="space-y-2">
          <div class="flex gap-2">
            <button :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="agree">I agree to this plan</button>
            <button :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="showReturn = !showReturn">Ask for changes</button>
          </div>
          <div v-if="showReturn" class="space-y-2">
            <textarea v-model="returnNote" rows="2" placeholder="What should change?" class="app-input" />
            <button :disabled="!returnNote || !!busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-50" @click="sendBack">Send back to the Academic Unit Head</button>
          </div>
        </div>
        <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>
      </section>
    </div>
  </AdminLayout>
</template>
