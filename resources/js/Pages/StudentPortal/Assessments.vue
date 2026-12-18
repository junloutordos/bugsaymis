<script setup>
import { computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { ChevronLeftIcon, ChevronRightIcon, ClockIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  // StudentWeeklyAssessmentView payload: week, state, approved_at, counts, days, prev, next
  week: { type: Object, required: true },
})

const isApproved = computed(() => props.week.state !== 'not_approved')
const isPending = computed(() => props.week.state === 'pending_update')

const today = (() => {
  const d = new Date()
  const p = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
})()

const thisMonday = (() => {
  const d = new Date()
  d.setDate(d.getDate() - ((d.getDay() + 6) % 7))
  const p = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
})()
const onThisWeek = computed(() => props.week.week.start === thisMonday)

const approvedOn = computed(() => {
  if (!props.week.approved_at) return null
  return new Date(props.week.approved_at).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
})

const dayName = (d) => d.label.split(',')[0]
const dayDate = (d) => new Date(d.date + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

function go(start) {
  router.get(route('student-portal.assessments'), start ? { week: start } : {}, {
    preserveScroll: true,
    preserveState: false,
  })
}
</script>

<template>
  <Head title="My Assessments" />
  <StudentPortalLayout>
    <div class="mx-auto max-w-4xl space-y-5">

      <!-- Header + week navigator -->
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
          <h1 class="font-heading text-xl font-semibold text-slate-900 sm:text-2xl">My Assessments</h1>
          <p class="mt-0.5 text-sm text-slate-500">
            <template v-if="week.section_label">{{ week.section_label }}</template>
            <template v-if="week.school_year"> · S.Y. {{ week.school_year }}</template>
          </p>
        </div>

        <nav class="flex items-center gap-2" aria-label="Choose week">
          <button
            type="button" :disabled="!week.prev" aria-label="Previous week"
            class="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-700 transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-[#0867DB] disabled:cursor-not-allowed disabled:text-slate-300 disabled:hover:bg-white"
            @click="go(week.prev)"
          ><ChevronLeftIcon class="h-4 w-4" /></button>
          <div class="flex h-10 min-w-[9.5rem] items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-sm font-semibold tabular-nums text-slate-900">
            {{ week.week.label }}
          </div>
          <button
            type="button" :disabled="!week.next" aria-label="Next week"
            class="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-700 transition hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-[#0867DB] disabled:cursor-not-allowed disabled:text-slate-300 disabled:hover:bg-white"
            @click="go(week.next)"
          ><ChevronRightIcon class="h-4 w-4" /></button>
          <button
            v-if="!onThisWeek" type="button"
            class="h-10 rounded-xl bg-[#EAF2FD] px-3.5 text-sm font-semibold text-[#0054B0] transition hover:bg-[#dbe9fb] focus:outline-none focus:ring-2 focus:ring-[#0867DB]"
            @click="go(null)"
          >This week</button>
        </nav>
      </div>

      <!-- Reschedule in progress -->
      <div v-if="isPending" class="flex items-start gap-2.5 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800" role="status">
        <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <p><span class="font-semibold">Update in progress.</span> A reschedule for this week is being confirmed. Dates may still change.</p>
      </div>

      <!-- Not approved yet -->
      <div v-if="!isApproved" class="rounded-2xl bg-white px-6 py-14 text-center shadow-sm ring-1 ring-slate-200/70">
        <div class="mx-auto mb-3 grid h-12 w-12 place-items-center rounded-full bg-[#EAF2FD] text-[#0867DB]">
          <ClockIcon class="h-6 w-6" />
        </div>
        <p class="text-base font-semibold text-slate-900">Nothing approved for this week yet</p>
        <p class="mx-auto mt-1 max-w-sm text-sm text-slate-500">
          Your assessments appear here once the CID Chief approves your section's weekly tracker. You'll get an email and an AtlasGo notification.
        </p>
      </div>

      <template v-else>
        <!-- Summary -->
        <section>
          <div class="grid grid-cols-3 divide-x divide-slate-100 rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
            <div class="px-4 py-4 sm:px-5">
              <p class="text-2xl font-semibold tabular-nums text-slate-900">{{ week.counts.total }}</p>
              <p class="text-xs font-medium text-slate-500">{{ week.counts.total === 1 ? 'Assessment' : 'Assessments' }}</p>
            </div>
            <div class="px-4 py-4 sm:px-5">
              <p class="text-2xl font-semibold tabular-nums text-amber-700">{{ week.counts.major }}</p>
              <p class="text-xs font-medium text-slate-500">Major</p>
            </div>
            <div class="px-4 py-4 sm:px-5">
              <p class="text-2xl font-semibold tabular-nums text-emerald-700">{{ week.counts.graded }}</p>
              <p class="text-xs font-medium text-slate-500">Graded</p>
            </div>
          </div>
          <p v-if="approvedOn" class="mt-2 flex items-center gap-1.5 px-1 text-xs font-semibold text-emerald-700">
            <span class="h-1.5 w-1.5 rounded-full bg-emerald-600"></span>
            Approved by the CID Chief · {{ approvedOn }}
          </p>
        </section>

        <!-- Day by day -->
        <section v-for="day in week.days" :key="day.date" class="space-y-2">
          <div class="flex items-baseline gap-2.5 px-0.5">
            <h2 class="text-[15px] font-semibold text-slate-900">{{ dayName(day) }}</h2>
            <span class="text-xs text-slate-500">
              {{ dayDate(day) }}<template v-if="day.items.length"> · {{ day.items.length }} {{ day.items.length === 1 ? 'assessment' : 'assessments' }}</template>
            </span>
            <span v-if="day.date === today" class="rounded-full bg-[#0867DB] px-2 py-px text-[11px] font-semibold text-white">Today</span>
          </div>

          <div v-if="day.items.length" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
            <article
              v-for="(item, i) in day.items" :key="i"
              class="flex" :class="i ? 'border-t border-slate-100' : ''"
            >
              <div class="w-[5.5rem] shrink-0 bg-slate-50 px-3 py-3.5 text-xs font-semibold leading-5 tabular-nums text-slate-800 sm:w-24 sm:px-4">
                {{ item.time || '—' }}
              </div>
              <div class="min-w-0 flex-1 border-l-[3px] px-4 py-3" :class="item.is_major ? 'border-amber-400' : 'border-[#0867DB]'">
                <h3 class="text-[15px] font-semibold leading-snug text-slate-900">{{ item.title }}</h3>
                <p class="mb-2 text-[13px] text-slate-500">{{ item.subject }}<template v-if="item.teacher"> · {{ item.teacher }}</template></p>
                <div class="flex flex-wrap gap-1.5">
                  <span v-if="item.type" class="rounded-full bg-[#EAF2FD] px-2.5 py-px text-[11px] font-semibold text-[#0054B0]">{{ item.type }}</span>
                  <span v-if="item.is_major" class="rounded-full bg-amber-50 px-2.5 py-px text-[11px] font-semibold text-amber-800">Major</span>
                  <span v-if="item.is_graded" class="rounded-full bg-emerald-50 px-2.5 py-px text-[11px] font-semibold text-emerald-700">Graded</span>
                  <span v-else class="rounded-full bg-slate-100 px-2.5 py-px text-[11px] font-semibold text-slate-600">Not graded</span>
                </div>
              </div>
            </article>
          </div>
          <div v-else class="rounded-xl border border-dashed border-slate-300 bg-white/60 px-4 py-3 text-[13px] text-slate-400">
            No assessments scheduled.
          </div>
        </section>
      </template>
    </div>
  </StudentPortalLayout>
</template>
