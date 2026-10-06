<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon, ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

defineProps({ period: Object, summary: Object, sheets: Array })
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
</script>

<template>
  <Head :title="period.name" />
  <AdminLayout title="My Evaluations">
    <div class="mx-auto max-w-4xl space-y-6 p-4 sm:p-6">
      <Link :href="route('my-evaluations.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeftIcon class="h-4 w-4" /> All evaluations</Link>

      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">{{ period.name }}</h1>
          <p class="text-sm text-slate-500">{{ period.range }}</p>
        </div>
        <div class="flex items-center gap-4">
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">Overall mean</div><div class="text-3xl font-semibold text-slate-900">{{ fmt(summary.overall) }}</div></div>
          <a :href="route('my-evaluations.pdf', period.id)" target="_blank" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700"><ArrowDownTrayIcon class="h-4 w-4" /> PDF</a>
        </div>
      </div>

      <article v-for="s in sheets" :key="s.result_id" class="space-y-5 rounded-xl border border-slate-200 bg-white p-5">
        <header class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold text-slate-900">{{ s.subject }}</h2>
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
    </div>
  </AdminLayout>
</template>
