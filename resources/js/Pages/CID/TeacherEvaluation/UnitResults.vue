<script setup>
import { ref } from 'vue'
import { router, Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'
import UnitFollowUpPanel from './Partials/UnitFollowUpPanel.vue'

const props = defineProps({ periods: Array, selected: Object, data: Object, unit_mean: Number, stats: Object, release_signature: Object, followups: Object })
const panel = ref(null)
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const choose = (e) => e.target.value && router.get(route('unit-evaluations.show', e.target.value))
const barWidth = (gwa) => `${Math.max(0, Math.min(100, ((gwa ?? 0) / 5) * 100))}%`
const label = (s) => (s ? s.replace('_', ' ') : 'not started')
const confChip = (s) => (s === 'held' ? 'bg-emerald-50 text-emerald-700' : s === 'to_schedule' ? 'bg-rose-50 text-rose-700' : 'bg-slate-100 text-slate-600')
</script>

<template>
  <Head title="Unit Evaluation Results" />
  <AdminLayout title="Unit Evaluation Results">
    <div class="mx-auto max-w-6xl space-y-6">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">Unit Evaluation Results</h1>
          <p class="mt-1 text-sm text-slate-500">Released student evaluations of the teachers in your academic unit.</p>
        </div>
        <select class="max-sm:w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" :value="selected?.id ?? ''" @change="choose">
          <option value="" disabled>Choose a period…</option>
          <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <p v-if="!selected" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">Choose an evaluation period to see your unit's released results.</p>

      <template v-else>
        <p v-if="release_signature" class="text-xs text-slate-500">Released and signed by {{ release_signature.name }} · {{ release_signature.signed_at }}</p>
        <div v-if="stats" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Unit mean</div>
            <div class="mt-1 text-2xl font-semibold text-slate-900">{{ fmt(unit_mean) }}</div>
            <div class="text-xs text-slate-500">weighted by respondents</div>
          </div>
          <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Teachers</div>
            <div class="mt-1 text-2xl font-semibold text-slate-900">{{ stats.teachers }}</div>
            <div class="text-xs text-slate-500">{{ stats.results }} result{{ stats.results === 1 ? '' : 's' }} released</div>
          </div>
          <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Below 4.00</div>
            <div class="mt-1 text-2xl font-semibold" :class="stats.below_threshold ? 'text-rose-600' : 'text-slate-900'">{{ stats.below_threshold }}</div>
            <div class="text-xs text-slate-500">{{ stats.below_threshold ? 'needs attention' : 'none' }}</div>
          </div>
          <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
            <div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Conferences held</div>
            <div class="mt-1 text-2xl font-semibold text-slate-900">{{ stats.followup_held }} / {{ stats.followup_total }}</div>
            <div class="text-xs text-slate-500">follow-up</div>
          </div>
        </div>

        <div class="flex flex-wrap gap-2">
          <a :href="route('unit-evaluations.consolidated', selected.id)" target="_blank" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50"><ArrowDownTrayIcon class="h-4 w-4" /> Unit summary PDF</a>
          <a :href="route('unit-evaluations.consolidated', selected.id) + '?comments=1'" target="_blank" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50"><ArrowDownTrayIcon class="h-4 w-4" /> Summary + comments</a>
        </div>

        <section v-for="u in data.units" :key="u.name" class="space-y-3">
          <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ u.name }}</h2>
          <div class="grid gap-3 md:grid-cols-2">
            <article v-for="r in u.rows" :key="r.result_id" class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <p class="truncate text-sm font-semibold text-slate-900">{{ r.teacher }}</p>
                  <p class="text-xs text-slate-500">{{ r.subject }} · Grade {{ r.grade_level }} · {{ r.respondents }} respondents</p>
                </div>
                <p class="text-xl font-semibold" :class="r.low ? 'text-rose-600' : 'text-slate-900'">{{ fmt(r.gwa) }}</p>
              </div>
              <div class="my-3 h-1.5 rounded-full bg-slate-100" role="img" :aria-label="`GWA ${fmt(r.gwa)} of 5`"><div class="h-full rounded-full" :class="r.low ? 'bg-rose-500' : 'bg-indigo-500'" :style="{ width: barWidth(r.gwa) }" /></div>
              <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="rounded-full px-2 py-0.5 font-medium capitalize" :class="confChip(followups?.[r.teacher_id]?.conference_status)">Conference: {{ label(followups?.[r.teacher_id]?.conference_status) }}</span>
                <span class="rounded-full bg-slate-100 px-2 py-0.5 font-medium capitalize text-slate-600">Plan: {{ label(followups?.[r.teacher_id]?.plan_status) }}</span>
              </div>
              <div class="mt-3 flex gap-4 text-xs font-medium">
                <a :href="route('unit-evaluations.result', [selected.id, r.result_id])" target="_blank" class="text-indigo-600 hover:underline">Result sheet</a>
                <button class="text-indigo-600 hover:underline" @click="panel = { id: r.teacher_id, name: r.teacher }">Open follow-up</button>
              </div>
            </article>
          </div>
        </section>
        <p v-if="!data.units.length" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">No results for your unit have been released for this period.</p>
      </template>
      <UnitFollowUpPanel v-if="panel" :period-id="selected.id" :teacher-id="panel.id" :name="panel.name" @close="panel = null" />
    </div>
  </AdminLayout>
</template>
