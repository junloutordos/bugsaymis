<script setup>
import { computed } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { confirmThen } from '@/Composables/useConfirm.js'
import { ArrowDownTrayIcon, EyeIcon, EyeSlashIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  canManage: Boolean,
  canViewAll: Boolean,
  period: { type: Object, required: true },
  result: { type: Object, required: true },
})

const page = usePage()
const args = computed(() => [props.period.id, props.result.cycle_id, props.result.adviser_id])
const moderating = computed(() => props.canManage && !props.result.released_at)
const rate = computed(() => (props.result.eligible ? Math.round((props.result.respondents / props.result.eligible) * 100) : 0))
const score = (v) => (v === null || v === undefined ? '—' : Number(v).toFixed(2))
const width = (v) => `${((v ?? 0) / 5) * 100}%`
const count = (item, s) => item.distribution.find((d) => d.score === s)?.count ?? 0

const QUESTIONS = [
  ['strengths', 'Strong points of the adviser'],
  ['suggestions', 'Suggestions to improve the handling of the club'],
]

const toggle = (comment, field) => router.put(route('alp.seaap.moderate', [props.period.id, comment.id]), { field, hidden: !comment.hidden }, { preserveScroll: true })
const release = () => confirmThen({ title: 'Release this result?', text: `${props.result.adviser} is notified and can see it, without the hidden comments.`, confirmText: 'Release' },
  () => router.post(route('alp.seaap.release', args.value), {}, { preserveScroll: true }))
const withdraw = () => confirmThen({ title: 'Withdraw this result?', text: 'The adviser can no longer see it until you release it again.', confirmText: 'Withdraw' },
  () => router.delete(route('alp.seaap.unrelease', args.value), { preserveScroll: true }))

const crumbs = computed(() => [
  { label: 'Alternative Learning Program', href: route('alp.index') },
  { label: 'Adviser evaluation', href: route('alp.seaap.index') },
  ...(props.canViewAll ? [{ label: props.period.term, href: route('alp.seaap.show', props.period.id) }] : []),
  { label: props.result.club },
])
</script>

<template>
  <Head :title="`${result.club} evaluation`" />
  <AdminLayout title="ALP Adviser Evaluation">
    <div class="mx-auto max-w-5xl space-y-6">
      <AppPageHeader hero :title="result.adviser" :subtitle="`${result.club} · ${period.term}, S.Y. ${period.school_year}`" :breadcrumb="crumbs">
        <template #actions>
          <AppBadge v-if="canViewAll" :color="result.released_at ? 'green' : 'amber'">{{ result.released_at ? 'Released' : 'Not released' }}</AppBadge>
          <AppButton as="a" variant="secondary" :href="route('alp.seaap.result.pdf', args)" target="_blank"><ArrowDownTrayIcon class="h-4 w-4" /> PDF</AppButton>
          <template v-if="canManage">
            <AppButton v-if="result.released_at" variant="secondary" @click="withdraw">Withdraw</AppButton>
            <AppButton v-else-if="result.respondents" @click="release">Release to adviser</AppButton>
          </template>
        </template>
      </AppPageHeader>

      <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error" />

      <AppCard v-if="!result.respondents" :padded="false">
        <EmptyState title="No student answered for this club" subtitle="There is no rating to show." />
      </AppCard>

      <template v-else>
        <AppCard padding="lg">
          <div class="grid gap-6 md:grid-cols-[13rem_1fr] md:items-center">
            <div class="text-center md:border-r md:border-slate-100 md:pr-6">
              <p class="text-xs font-medium text-slate-500">Overall rating</p>
              <p class="mt-1 font-heading text-5xl font-semibold tabular-nums text-indigo-700">{{ score(result.overall) }}</p>
              <p class="text-sm text-slate-400">out of 5</p>
              <p class="mt-3 text-xs text-slate-500">{{ result.respondents }} of {{ result.eligible }} members answered ({{ rate }}%)</p>
            </div>
            <dl class="space-y-3.5">
              <div v-for="d in result.dimensions" :key="d.key">
                <div class="flex items-baseline justify-between gap-3 text-sm">
                  <dt class="text-slate-700">{{ d.title }}</dt>
                  <dd class="font-semibold tabular-nums text-slate-900">{{ score(d.mean) }}</dd>
                </div>
                <div class="mt-1.5 h-2 rounded-full bg-slate-100" aria-hidden="true"><div class="h-2 rounded-full bg-indigo-500" :style="{ width: width(d.mean) }" /></div>
              </div>
            </dl>
          </div>
        </AppCard>

        <AppCard v-for="d in result.dimensions" :key="d.key" :title="d.title" :padded="false">
          <template #header>
            <span class="font-heading text-sm font-semibold tabular-nums text-indigo-700">{{ score(d.mean) }}</span>
          </template>
          <ul class="divide-y divide-slate-100">
            <li v-for="item in d.items" :key="item.number" class="flex flex-col gap-2 px-5 py-3.5 sm:flex-row sm:items-center sm:gap-5">
              <p class="min-w-0 flex-1 text-sm leading-relaxed text-slate-700"><span class="text-slate-400">{{ item.number }}.</span> {{ item.text }}</p>
              <div class="flex shrink-0 items-center gap-4">
                <div class="flex gap-1" :aria-label="`Ratings given: ${[5, 4, 3, 2, 1].map((s) => `${count(item, s)} gave ${s}`).join(', ')}`">
                  <span v-for="s in [5, 4, 3, 2, 1]" :key="s" class="w-8 rounded-md py-1 text-center" :class="count(item, s) ? 'bg-indigo-50' : 'bg-slate-50'" aria-hidden="true">
                    <span class="block text-[10px] leading-none text-slate-400">{{ s }}</span>
                    <span class="mt-0.5 block text-xs font-semibold leading-none tabular-nums" :class="count(item, s) ? 'text-indigo-700' : 'text-slate-300'">{{ count(item, s) }}</span>
                  </span>
                </div>
                <span class="w-10 text-right font-heading text-sm font-semibold tabular-nums text-slate-900">{{ score(item.mean) }}</span>
              </div>
            </li>
          </ul>
        </AppCard>

        <div v-if="result.comments_withheld" class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">
          <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0" />
          <p>Written comments are shown only when at least {{ result.minimum_for_comments }} students have answered, to protect their identities.</p>
        </div>
        <div v-else class="grid gap-4 lg:grid-cols-2">
          <AppCard v-for="[field, title] in QUESTIONS" :key="field" :title="title" :padded="false">
            <ul v-if="result.comments[field].length" class="divide-y divide-slate-100">
              <li v-for="(c, i) in result.comments[field]" :key="c.id ?? i" class="flex items-start gap-3 px-5 py-3">
                <p class="min-w-0 flex-1 whitespace-pre-line break-words text-sm leading-relaxed" :class="c.hidden ? 'text-slate-400 line-through' : 'text-slate-700'">{{ c.text }}</p>
                <button v-if="moderating" type="button" class="shrink-0 rounded-lg p-2 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600"
                  :aria-label="c.hidden ? 'Show this comment to the adviser' : 'Hide this comment from the adviser'" :title="c.hidden ? 'Hidden from the adviser' : 'Hide from the adviser'" @click="toggle(c, field)">
                  <EyeSlashIcon v-if="c.hidden" class="h-4 w-4" />
                  <EyeIcon v-else class="h-4 w-4" />
                </button>
                <AppBadge v-else-if="c.hidden" color="slate">Hidden</AppBadge>
              </li>
            </ul>
            <EmptyState v-else title="No comments to show" />
          </AppCard>
        </div>
      </template>
    </div>
  </AdminLayout>
</template>
