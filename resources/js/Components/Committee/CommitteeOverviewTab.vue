<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import CommitteeTimeline from '@/Components/Committee/CommitteeTimeline.vue'
import { CalendarDaysIcon, CheckCircleIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import { scopeLabel, formatDate, formatDateTime, relativeDay } from '@/Composables/useCommitteeUi'

const props = defineProps({
  committee: { type: Object, required: true },
  insights: { type: Object, default: () => ({}) },
  subCommittees: { type: Array, default: () => [] },
  recentActivity: { type: Array, default: () => [] },
})
const emit = defineEmits(['go-tab'])

const STATUS_META = [
  { key: 'not_started',    label: 'Not started', bar: 'bg-slate-300',    dot: 'bg-slate-300' },
  { key: 'working_on_it',  label: 'Working on it', bar: 'bg-indigo-500', dot: 'bg-indigo-500' },
  { key: 'stuck',          label: 'Stuck',       bar: 'bg-danger-500',   dot: 'bg-danger-500' },
  { key: 'done',           label: 'Done',        bar: 'bg-success-500',  dot: 'bg-success-500' },
]

const taskInfo = computed(() => props.insights?.tasks ?? { total: 0, done: 0, overdue: 0, by_status: {}, completion_rate: null })
const segments = computed(() => {
  const total = taskInfo.value.total || 0
  return STATUS_META.map((s) => {
    const count = taskInfo.value.by_status?.[s.key] ?? 0
    return { ...s, count, pct: total ? (count / total) * 100 : 0 }
  })
})

const nextMeeting = computed(() => props.insights?.meetings?.next ?? null)

const attention = computed(() => {
  const i = props.insights ?? {}
  const list = []
  if (i.tasks?.overdue > 0) list.push({ key: 'overdue', text: `${i.tasks.overdue} overdue task${i.tasks.overdue === 1 ? '' : 's'}`, tab: 'board', tone: 'red' })
  if (i.terms_expiring > 0) list.push({ key: 'terms', text: `${i.terms_expiring} member term${i.terms_expiring === 1 ? '' : 's'} ending within 30 days`, tab: 'members', tone: 'amber' })
  if (i.vacancies > 0) list.push({ key: 'vacancies', text: `${i.vacancies} vacanc${i.vacancies === 1 ? 'y' : 'ies'} to fill`, tab: 'members', tone: 'amber' })
  if (i.issuances?.pending > 0) list.push({ key: 'pending', text: `${i.issuances.pending} issuance${i.issuances.pending === 1 ? '' : 's'} awaiting OCD approval`, tab: 'issuances', tone: 'amber' })
  if (i.issuances?.drafts > 0) list.push({ key: 'drafts', text: `${i.issuances.drafts} draft or returned issuance${i.issuances.drafts === 1 ? '' : 's'}`, tab: 'issuances', tone: 'slate' })
  return list
})

const DOT = { red: 'bg-danger-500', amber: 'bg-warning-500', slate: 'bg-slate-400' }
const fmtLong = { year: 'numeric', month: 'long', day: 'numeric' }
</script>

<template>
  <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
    <!-- Left -->
    <div class="space-y-6 lg:col-span-2">
      <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <h2 class="font-heading text-base font-semibold text-slate-900">At a glance</h2>
        <p v-if="committee.description" class="mt-2 text-sm leading-relaxed text-slate-600">{{ committee.description }}</p>
        <dl class="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
          <div>
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Lifecycle</dt>
            <dd class="mt-0.5 text-slate-700">
              {{ scopeLabel(committee.scope_type) }}
              <span v-if="committee.scope_type === 'seasonal' && (committee.season_starts_at || committee.season_ends_at)" class="text-slate-500">
                · {{ formatDate(committee.season_starts_at, fmtLong) }} – {{ formatDate(committee.season_ends_at, fmtLong) }}
              </span>
            </dd>
          </div>
          <div>
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Load rates</dt>
            <dd class="mt-0.5 tabular-nums text-slate-700">
              Chair <strong>{{ committee.chairperson_load_units }}</strong> · Member <strong>{{ committee.member_load_units }}</strong> units
            </dd>
          </div>
          <div>
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Capacity</dt>
            <dd class="mt-0.5 tabular-nums text-slate-700">
              {{ committee.max_members ? `Up to ${committee.max_members} members` : 'No member cap' }}
            </dd>
          </div>
          <div>
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">SO / Issuance</dt>
            <dd class="mt-0.5 text-slate-700">
              <template v-if="committee.issuance">{{ committee.issuance.label }}</template>
              <template v-else-if="committee.so_number">SO {{ committee.so_number }}</template>
              <template v-else>—</template>
            </dd>
          </div>
          <div v-if="committee.fiscal_year">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Fiscal year</dt>
            <dd class="mt-0.5 text-slate-700">{{ committee.fiscal_year }}</dd>
          </div>
        </dl>
      </section>

      <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <div class="flex items-center justify-between">
          <h2 class="font-heading text-base font-semibold text-slate-900">Task progress</h2>
          <button type="button" class="text-xs font-medium text-indigo-600 hover:underline" @click="emit('go-tab', 'board')">Open board</button>
        </div>
        <p v-if="!taskInfo.total" class="mt-3 text-sm italic text-slate-400">No tasks on the board yet.</p>
        <template v-else>
          <p class="mt-1 text-sm text-slate-500 tabular-nums">
            {{ taskInfo.done }} of {{ taskInfo.total }} done<span v-if="taskInfo.completion_rate !== null"> · {{ taskInfo.completion_rate }}%</span>
          </p>
          <div class="mt-3 flex h-3 w-full overflow-hidden rounded-full bg-slate-100" role="img"
            :aria-label="`Task progress: ${taskInfo.done} of ${taskInfo.total} done`">
            <span v-for="s in segments" :key="s.key" :class="[s.bar, 'transition-all']" :style="{ width: s.pct + '%' }"
              :title="`${s.label}: ${s.count}`"></span>
          </div>
          <ul class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-slate-600">
            <li v-for="s in segments" :key="s.key" class="flex items-center gap-1.5">
              <span :class="['h-2.5 w-2.5 rounded-full', s.dot]"></span>
              {{ s.label }} <strong class="tabular-nums">{{ s.count }}</strong>
            </li>
          </ul>
        </template>
      </section>

      <section v-if="subCommittees.length" class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <h2 class="font-heading text-base font-semibold text-slate-900">Sub-committees</h2>
        <ul class="mt-3 divide-y divide-slate-100">
          <li v-for="sc in subCommittees" :key="sc.id">
            <Link :href="route('pm-committees.show', sc.id)"
              class="group -mx-2 flex items-center justify-between gap-3 rounded-lg px-2 py-2.5 transition-colors hover:bg-slate-50">
              <span class="min-w-0">
                <span class="block truncate text-sm font-medium text-slate-800">{{ sc.name }}</span>
                <span class="block text-xs text-slate-500">{{ sc.head ? `Chair: ${sc.head}` : 'No chairperson' }}</span>
              </span>
              <span class="flex items-center gap-2">
                <AppBadge color="slate">{{ sc.members_count }} member{{ sc.members_count === 1 ? '' : 's' }}</AppBadge>
                <ChevronRightIcon class="h-4 w-4 text-slate-400 group-hover:text-slate-600" />
              </span>
            </Link>
          </li>
        </ul>
      </section>

      <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <div class="flex items-center justify-between">
          <h2 class="font-heading text-base font-semibold text-slate-900">Recent activity</h2>
          <button type="button" class="text-xs font-medium text-indigo-600 hover:underline" @click="emit('go-tab', 'history')">View all</button>
        </div>
        <div class="mt-4">
          <CommitteeTimeline :items="recentActivity" empty-text="No activity recorded yet." />
        </div>
      </section>
    </div>

    <!-- Right -->
    <div class="space-y-6">
      <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <h2 class="font-heading text-base font-semibold text-slate-900">Next meeting</h2>
        <div v-if="nextMeeting" class="mt-3 flex items-start gap-3">
          <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
            <CalendarDaysIcon class="h-5 w-5" />
          </span>
          <div class="min-w-0">
            <p class="truncate text-sm font-medium text-slate-800">{{ nextMeeting.title }}</p>
            <p class="text-xs tabular-nums text-slate-500">{{ formatDateTime(nextMeeting.scheduled_at) }}</p>
            <p class="text-xs font-medium text-indigo-600">{{ relativeDay(nextMeeting.scheduled_at) }}</p>
          </div>
        </div>
        <p v-else class="mt-3 text-sm italic text-slate-400">No meeting scheduled.</p>
        <div class="mt-4">
          <AppButton size="sm" variant="secondary" @click="emit('go-tab', 'meetings')">
            {{ nextMeeting ? 'Open meetings' : 'Go to meetings' }}
          </AppButton>
        </div>
      </section>

      <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
        <h2 class="font-heading text-base font-semibold text-slate-900">Needs attention</h2>
        <div v-if="!attention.length" class="mt-3 flex items-center gap-2 rounded-lg bg-success-50 px-3 py-2.5 text-sm text-success-700">
          <CheckCircleIcon class="h-5 w-5 shrink-0" /> All clear. Nothing needs action right now.
        </div>
        <ul v-else class="mt-3 space-y-1">
          <li v-for="a in attention" :key="a.key">
            <button type="button"
              class="group flex w-full items-center gap-2.5 rounded-lg px-2 py-2 text-left text-sm text-slate-700 transition-colors hover:bg-slate-50"
              @click="emit('go-tab', a.tab)">
              <span :class="['h-2 w-2 shrink-0 rounded-full', DOT[a.tone]]"></span>
              <span class="flex-1">{{ a.text }}</span>
              <ChevronRightIcon class="h-4 w-4 text-slate-400 group-hover:text-slate-600" />
            </button>
          </li>
        </ul>
      </section>
    </div>
  </div>
</template>
