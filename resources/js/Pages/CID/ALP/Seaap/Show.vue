<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppModal from '@/Components/AppModal.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { confirmThen } from '@/Composables/useConfirm.js'
import {
  ArrowPathIcon, CheckBadgeIcon, CheckCircleIcon, ClipboardDocumentCheckIcon, ExclamationTriangleIcon, UserGroupIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  canManage: Boolean,
  period: { type: Object, required: true },
  units: { type: Array, default: () => [] },
  coverage: { type: Object, default: () => ({ unassigned: 0, clubs_without_adviser: [] }) },
})

const page = usePage()
const STATUS = { draft: ['Draft', 'slate'], open: ['Open', 'green'], closed: ['Closed', 'amber'] }
const DIMENSIONS = [['instruction', 'Instruction'], ['engagement', 'Engagement'], ['assessment', 'Assessment'], ['environment', 'Environment']]

const eligible = computed(() => props.units.reduce((n, u) => n + u.eligible, 0))
const respondents = computed(() => props.units.reduce((n, u) => n + u.respondents, 0))
const released = computed(() => props.units.filter((u) => u.released_at).length)
const releasable = computed(() => props.units.filter((u) => u.respondents && !u.released_at).length)
const closed = computed(() => props.period.status === 'closed')

const stats = computed(() => [
  { label: 'Members to answer', value: eligible.value, icon: UserGroupIcon, tone: 'bg-indigo-50 text-indigo-600' },
  { label: 'Answered', value: respondents.value, icon: CheckCircleIcon, tone: 'bg-success-50 text-success-600' },
  { label: 'Response rate', value: eligible.value ? `${Math.round((respondents.value / eligible.value) * 100)}%` : '—', icon: ClipboardDocumentCheckIcon, tone: 'bg-indigo-50 text-indigo-600' },
  { label: 'Results released', value: `${released.value} of ${props.units.length}`, icon: CheckBadgeIcon, tone: 'bg-indigo-50 text-indigo-600' },
])

const busy = ref(false)
const send = (method, name, args = props.period.id, data = {}) => router[method](route(name, args), method === 'delete' ? { data } : data, {
  preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false),
})
const open = () => confirmThen({ title: 'Open this evaluation?', text: 'Every current club member gets an evaluation in the Student Portal, and their club adviser clearance item is held until they submit.', confirmText: 'Open' },
  () => send('post', 'alp.seaap.open'))
const close = () => confirmThen({
  title: 'Close this evaluation?',
  text: eligible.value > respondents.value ? `${eligible.value - respondents.value} member(s) have not answered. They will not be able to after closing.` : 'Every member has answered.',
  confirmText: 'Close',
}, () => send('post', 'alp.seaap.close'))
const releaseAll = () => confirmThen({ title: `Release ${releasable.value} result(s)?`, text: 'Each adviser is notified and can see their own result. Review the comments first.', confirmText: 'Release' },
  () => send('post', 'alp.seaap.release-all'))
const remove = () => confirmThen({ title: 'Delete this draft?', text: 'Nobody has answered it.', confirmText: 'Delete', destructive: true }, () => send('delete', 'alp.seaap.destroy'))
const setCampus = (value) => send('put', 'alp.seaap.update', props.period.id, { campus_only: value })
const releaseOne = (u) => confirmThen({ title: `Release ${u.adviser}'s result?`, text: 'The adviser is notified and can see it.', confirmText: 'Release' },
  () => send('post', 'alp.seaap.release', [props.period.id, u.cycle_id, u.adviser_id]))

const pendingOf = ref(null)
const resultUrl = (u) => route('alp.seaap.result', [props.period.id, u.cycle_id, u.adviser_id])
const score = (v) => (v === null || v === undefined ? '—' : Number(v).toFixed(2))
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : null)

const TH = 'px-4 py-3 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-500 whitespace-nowrap'
const TD = 'px-4 py-3 text-sm text-slate-600'
const subtitle = computed(() => [`${props.period.term}, S.Y. ${props.period.school_year}`,
  props.period.opens_on ? `scheduled ${fmt(props.period.opens_on)}${props.period.closes_on ? ` to ${fmt(props.period.closes_on)}` : ''}` : null].filter(Boolean).join(' · '))
</script>

<template>
  <Head :title="period.name" />
  <AdminLayout :title="period.name">
    <div class="space-y-6">
      <AppPageHeader hero :title="period.name" :subtitle="subtitle"
        :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: 'Adviser evaluation', href: route('alp.seaap.index') }, { label: period.term }]">
        <template #actions>
          <AppBadge data-help="alp-eval-status" :color="STATUS[period.status][1]">{{ STATUS[period.status][0] }}</AppBadge>
          <template v-if="closed">
            <AppButton as="a" variant="secondary" :href="route('alp.seaap.summary.pdf', period.id)" target="_blank">Summary PDF</AppButton>
            <AppButton as="a" variant="secondary" :href="route('alp.seaap.summary.xlsx', period.id)">Excel</AppButton>
          </template>
          <template v-if="canManage">
            <template v-if="period.status === 'draft'">
              <AppButton variant="ghost" :disabled="busy" @click="remove">Delete</AppButton>
              <AppButton :disabled="busy" @click="open">Open evaluation</AppButton>
            </template>
            <template v-else-if="period.status === 'open'">
              <AppButton variant="secondary" :disabled="busy" title="Apply changes made to the club member lists" @click="send('post', 'alp.seaap.sync')">
                <ArrowPathIcon class="h-4 w-4" /> Update from rosters
              </AppButton>
              <AppButton :disabled="busy" @click="close">Close evaluation</AppButton>
            </template>
            <template v-else>
              <AppButton v-if="!released" variant="secondary" :disabled="busy" @click="send('post', 'alp.seaap.reopen')">Reopen</AppButton>
              <AppButton v-if="releasable" :disabled="busy" @click="releaseAll">Release all ({{ releasable }})</AppButton>
            </template>
          </template>
        </template>
      </AppPageHeader>

      <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error" />

      <div v-if="canManage && period.status !== 'closed'" data-help="alp-eval-network" class="flex items-start justify-between gap-4 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
        <div class="text-sm">
          <p class="font-medium text-slate-800">Students must answer on the campus network</p>
          <p class="mt-0.5 text-slate-500">Turn this off only if students on campus are being blocked.</p>
        </div>
        <AppSwitch :model-value="period.campus_only" label="Students must answer on the campus network" :disabled="busy" @update:model-value="setCampus" />
      </div>

      <div v-if="coverage.unassigned || coverage.clubs_without_adviser.length" data-help="alp-eval-coverage" class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
        <div class="space-y-1">
          <p v-if="coverage.unassigned">
            {{ coverage.unassigned }} Grade 7–10 student(s) are on no club's member list, so they get no evaluation.
            <Link :href="route('alp.unassigned.index')" class="font-medium underline">See who</Link>
          </p>
          <p v-if="coverage.clubs_without_adviser.length">No adviser is set for {{ coverage.clubs_without_adviser.join(', ') }}. Their members are left out.</p>
        </div>
      </div>

      <section v-if="period.status !== 'draft'" class="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4" aria-label="Evaluation summary" data-help="alp-eval-stats">
        <AppCard v-for="s in stats" :key="s.label" padding="sm">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-xs font-medium text-slate-500">{{ s.label }}</p>
              <p class="mt-2 font-heading text-2xl font-semibold tabular-nums text-slate-900">{{ s.value }}</p>
            </div>
            <span :class="['hidden h-10 w-10 items-center justify-center rounded-xl sm:flex', s.tone]"><component :is="s.icon" class="h-5 w-5" /></span>
          </div>
        </AppCard>
      </section>

      <AppCard v-if="period.status === 'draft'" :padded="false">
        <EmptyState :icon="ClipboardDocumentCheckIcon" title="Not open yet" subtitle="Opening it takes the current member list of every club that has an adviser." />
      </AppCard>

      <!-- While open: who has answered. Scores stay hidden so nobody can watch them move one student at a time. -->
      <AppCard v-else-if="!closed" data-help="alp-eval-progress" class="overflow-hidden" title="Completion by club" subtitle="Scores appear after you close the evaluation." :padded="false">
        <AppTable :is-empty="!units.length" :skeleton-cols="4" :card="false">
          <template #head>
            <tr><th :class="TH">Club</th><th :class="TH">Adviser</th><th :class="TH">Progress</th><th :class="TH"><span class="sr-only">Pending</span></th></tr>
          </template>
          <tr v-for="u in units" :key="`${u.cycle_id}-${u.adviser_id}`">
            <td :class="TD" class="font-medium text-slate-800">{{ u.club }}</td>
            <td :class="TD">{{ u.adviser }}</td>
            <td :class="TD">
              <div class="flex items-center gap-3">
                <div class="h-1.5 w-32 rounded-full bg-slate-100"><div class="h-1.5 rounded-full" :class="u.rate === 100 ? 'bg-success-500' : 'bg-indigo-500'" :style="{ width: u.rate + '%' }" /></div>
                <span class="text-xs tabular-nums text-slate-500">{{ u.respondents }}/{{ u.eligible }}</span>
              </div>
            </td>
            <td class="px-4 py-3 text-right">
              <AppButton v-if="u.pending_students.length" variant="ghost" size="sm" @click="pendingOf = u">{{ u.pending_students.length }} pending</AppButton>
              <AppBadge v-else color="green">Complete</AppBadge>
            </td>
          </tr>
          <template #mobileCard>
            <button v-for="u in units" :key="`${u.cycle_id}-${u.adviser_id}`" type="button" class="block w-full p-4 text-left" :disabled="!u.pending_students.length" @click="pendingOf = u">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <p class="font-heading text-sm font-semibold text-slate-800">{{ u.club }}</p>
                  <p class="text-xs text-slate-500">{{ u.adviser }}</p>
                </div>
                <span class="text-xs font-semibold tabular-nums text-slate-700">{{ u.respondents }}/{{ u.eligible }}</span>
              </div>
              <div class="mt-2 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full" :class="u.rate === 100 ? 'bg-success-500' : 'bg-indigo-500'" :style="{ width: u.rate + '%' }" /></div>
              <p v-if="u.pending_students.length" class="mt-2 text-xs font-medium text-indigo-700">{{ u.pending_students.length }} pending, tap to see names</p>
            </button>
          </template>
          <template #empty><EmptyState title="No club members" subtitle="Add members to the clubs, then use Update from rosters." /></template>
        </AppTable>
      </AppCard>

      <!-- Closed: results -->
      <AppCard v-else data-help="alp-eval-results" class="overflow-hidden" title="Results by club" subtitle="Ratings are out of 5. Open a result to review its comments before releasing it." :padded="false">
        <AppTable :is-empty="!units.length" :skeleton-cols="9" :card="false">
          <template #head>
            <tr>
              <th :class="TH">Club and adviser</th>
              <th :class="TH">Answered</th>
              <th v-for="[key, short] in DIMENSIONS" :key="key" :class="TH" class="text-right">{{ short }}</th>
              <th :class="TH" class="text-right">Overall</th>
              <th :class="TH">Adviser sees it</th>
              <th :class="TH"><span class="sr-only">Actions</span></th>
            </tr>
          </template>
          <tr v-for="u in units" :key="`${u.cycle_id}-${u.adviser_id}`" class="transition-colors hover:bg-indigo-50/40">
            <td :class="TD">
              <Link :href="resultUrl(u)" class="font-medium text-slate-800 hover:text-indigo-700">{{ u.club }}</Link>
              <p class="text-xs text-slate-400">{{ u.adviser }}</p>
            </td>
            <td :class="TD" class="tabular-nums">{{ u.respondents }}/{{ u.eligible }}</td>
            <td v-for="[key] in DIMENSIONS" :key="key" :class="TD" class="text-right tabular-nums">{{ score(u.dimension_means[key]) }}</td>
            <td :class="TD" class="text-right font-heading text-base font-semibold tabular-nums text-slate-900">{{ score(u.overall) }}</td>
            <td :class="TD">
              <AppBadge v-if="u.released_at" color="green">Released</AppBadge>
              <AppBadge v-else-if="!u.respondents" color="slate">No answers</AppBadge>
              <AppBadge v-else color="amber">Not yet</AppBadge>
            </td>
            <td class="whitespace-nowrap px-4 py-3 text-right">
              <AppButton as="link" variant="ghost" size="sm" :href="resultUrl(u)">Review</AppButton>
              <AppButton v-if="canManage && u.respondents && !u.released_at" variant="secondary" size="sm" class="ml-1" :disabled="busy" @click="releaseOne(u)">Release</AppButton>
            </td>
          </tr>
          <template #mobileCard>
            <Link v-for="u in units" :key="`${u.cycle_id}-${u.adviser_id}`" :href="resultUrl(u)" class="flex items-center gap-3 p-4 hover:bg-slate-50">
              <div class="min-w-0 flex-1">
                <p class="font-heading text-sm font-semibold text-slate-800">{{ u.club }}</p>
                <p class="text-xs text-slate-500">{{ u.adviser }}</p>
                <p class="mt-1.5 flex items-center gap-2 text-xs text-slate-500">
                  {{ u.respondents }}/{{ u.eligible }} answered
                  <AppBadge v-if="u.released_at" color="green">Released</AppBadge>
                </p>
              </div>
              <span class="font-heading text-xl font-semibold tabular-nums text-indigo-700">{{ score(u.overall) }}</span>
            </Link>
          </template>
          <template #empty><EmptyState title="No club members were included" /></template>
        </AppTable>
      </AppCard>
    </div>

    <AppModal :show="!!pendingOf" :title="pendingOf ? `Not yet answered: ${pendingOf.club}` : ''" subtitle="Names show only who has not submitted, never what anyone answered." @close="pendingOf = null">
      <ul v-if="pendingOf" class="divide-y divide-slate-100 text-sm text-slate-700">
        <li v-for="(name, i) in pendingOf.pending_students" :key="i" class="py-2">{{ name }}</li>
      </ul>
    </AppModal>
  </AdminLayout>
</template>
