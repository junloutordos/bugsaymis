<script setup>
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { CheckCircleIcon, ClockIcon, ClipboardDocumentCheckIcon, WifiIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object, tasks: Array, campus_blocked: Boolean })

const isDone = (t) => t.status === 'submitted' || t.status === 'excused'
const isLink = (t) => !isDone(t) && !props.campus_blocked

const total = computed(() => props.tasks.length)
const done = computed(() => props.tasks.filter((t) => t.status === 'submitted' || t.status === 'excused').length)
const pct = computed(() => (total.value ? Math.round((done.value / total.value) * 100) : 0))
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' }) : null)

const CHIP = {
  pending: ['Not started', 'bg-slate-100 text-slate-600'],
  in_progress: ['In progress', 'bg-amber-50 text-amber-700'],
  submitted: ['Submitted', 'bg-emerald-50 text-emerald-700'],
  excused: ['Excused', 'bg-slate-100 text-slate-500'],
}
</script>

<template>
  <Head title="Teacher Evaluation" />
  <StudentPortalLayout title="Teacher Evaluation">
    <div class="mx-auto max-w-2xl space-y-6 py-6 px-4">
      <template v-if="period">
        <header>
          <p class="text-xs font-semibold uppercase tracking-wide text-indigo-600">Teacher Evaluation</p>
          <h1 class="mt-1 font-heading text-2xl font-semibold text-indigo-900">{{ period.name }}</h1>
          <p v-if="period.opens_on" class="mt-1 text-sm text-slate-500">
            Scheduled {{ fmt(period.opens_on) }}<span v-if="period.closes_on"> – {{ fmt(period.closes_on) }}</span>
          </p>
        </header>

        <div v-if="campus_blocked" class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <WifiIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
          <p>Teacher evaluation can only be completed while connected to the campus network. Connect to the campus Wi-Fi or use a computer lab PC to continue.</p>
        </div>

        <div v-if="total" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-5 shadow-sm">
          <div class="flex items-baseline justify-between">
            <span class="text-sm text-slate-600">{{ done }} of {{ total }} teachers evaluated</span>
            <span class="text-sm font-semibold text-indigo-600">{{ pct }}%</span>
          </div>
          <div class="mt-3 h-2 rounded-full bg-slate-100">
            <div class="h-2 rounded-full transition-all duration-500" :class="pct === 100 ? 'bg-emerald-500' : 'bg-indigo-500'" :style="{ width: pct + '%' }" />
          </div>
          <p v-if="pct === 100" class="mt-3 text-sm text-emerald-700">All done. Thank you for your honest feedback.</p>
        </div>

        <ul class="space-y-3">
          <li v-for="t in tasks" :key="t.id">
            <component
              :is="isLink(t) ? Link : 'div'"
              :href="isLink(t) ? route('student-portal.teacher-evaluations.show', t.id) : undefined"
              class="flex items-center gap-4 rounded-xl border border-slate-200 bg-white p-4"
              :class="isLink(t) ? 'hover:border-indigo-300' : 'opacity-80'"
            >
              <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full" :class="t.status === 'submitted' ? 'bg-emerald-50 text-emerald-600' : 'bg-indigo-50 text-indigo-600'">
                <CheckCircleIcon v-if="t.status === 'submitted'" class="h-6 w-6" />
                <ClockIcon v-else-if="t.status === 'in_progress'" class="h-6 w-6" />
                <ClipboardDocumentCheckIcon v-else class="h-6 w-6" />
              </div>
              <div class="min-w-0 flex-1">
                <p class="truncate font-medium text-slate-900">{{ t.teacher }}</p>
                <p class="truncate text-sm text-slate-500">{{ t.subject }}</p>
              </div>
              <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-medium" :class="CHIP[t.status][1]">{{ CHIP[t.status][0] }}</span>
            </component>
          </li>
        </ul>
        <p v-if="!tasks.length" class="rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">
          You have no teachers to evaluate in this period.
        </p>
      </template>

      <div v-else class="rounded-xl border border-dashed border-slate-300 p-10 text-center">
        <p class="font-medium text-slate-800">No evaluation is open right now</p>
        <p class="mt-1 text-sm text-slate-500">The CID will open the evaluation when your class is scheduled.</p>
      </div>
    </div>
  </StudentPortalLayout>
</template>
