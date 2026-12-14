<script setup>
import { computed, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { Head } from '@inertiajs/vue3'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import StatementHero from './Partials/StatementHero.vue'
import DayHeatStrip from './Partials/DayHeatStrip.vue'
import FeedbackThread from './Partials/FeedbackThread.vue'
import ConcernModal from './Partials/ConcernModal.vue'
import { CheckCircleIcon, ExclamationTriangleIcon, ChatBubbleLeftRightIcon, ShieldExclamationIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  statement: { type: Object, default: null },
  messages:  { type: Array, default: () => [] },
  history:   { type: Array, default: () => [] },
})

const periodLabel = computed(() => {
  if (!props.statement) return ''
  const a = new Date(`${props.statement.period_from}T00:00:00`)
  const b = new Date(`${props.statement.period_to}T00:00:00`)
  return a.getDate() === 1 && a.getMonth() === b.getMonth()
    ? a.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
    : `${a.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })} – ${b.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })}`
})
const monthOf = (h) => new Date(`${h.period_from}T00:00:00`).toLocaleDateString('en-PH', { month: 'short', year: 'numeric' })

const STATUS = {
  sent:        { label: 'Awaiting your review', color: 'amber' },
  viewed:      { label: 'Awaiting your review', color: 'amber' },
  confirmed:   { label: 'Confirmed', color: 'green' },
  concern:     { label: 'Concern with HR', color: 'orange' },
  resolved:    { label: 'HR responded', color: 'blue' },
  no_response: { label: 'Window closed', color: 'slate' },
}
const status = computed(() => STATUS[props.statement?.status] ?? STATUS.sent)

const open = computed(() => props.statement?.window_open)
const needsAction = computed(() => open.value && ['sent', 'viewed', 'resolved'].includes(props.statement.status))

// ── day selection / table ────────────────────────────────────────────────
const selected = ref(null)
const daily = computed(() => props.statement?.row.daily ?? [])
const selectedDay = computed(() => daily.value.find((d) => d.date === selected.value) ?? null)
const dayText = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })
const creditText = (c) => (c >= 1 ? 'Full day' : c > 0 ? 'Half day' : 'Not counted')

// ── actions ──────────────────────────────────────────────────────────────
const confirming = ref(false)
function confirmStatement() {
  confirming.value = true
  router.post(route('my-hazard.confirm', props.statement.id), {}, { preserveScroll: true, onFinish: () => (confirming.value = false) })
}

const concernOpen = ref(false)
const concernDay = ref(null)
function openConcern(day = null) {
  concernDay.value = day
  concernOpen.value = true
}
const reload = () => router.reload({ preserveScroll: true })

const replyForm = useForm({ body: '' })
function sendReply() {
  replyForm.post(route('my-hazard.reply', props.statement.id), { preserveScroll: true, onSuccess: () => replyForm.reset() })
}

const evidenceHref = (m) => route('my-hazard.evidence', [props.statement.id, m.id])

const LOW = [['Below 8 days', '10%'], ['8 to 14.5 days', '12%'], ['15 days or more', '15%']]
const HIGH = [['Below 8 days', '15%'], ['8 to 14.5 days', '23%'], ['15 days or more', '30%']]
</script>

<template>
  <Head title="My Hazard Pay" />
  <AdminLayout title="My Hazard Pay">
    <div class="mx-auto max-w-4xl space-y-6 pb-28 sm:pb-6">
      <AppPageHeader title="My Hazard Pay" :subtitle="statement ? `Your ${statement.basis === 'advance' ? 'advance ' : ''}computation for ${periodLabel}` : 'Your monthly hazard pay computation'">
        <template v-if="statement" #actions><AppBadge :color="status.color">{{ status.label }}</AppBadge></template>
      </AppPageHeader>

      <!-- Empty state -->
      <div v-if="!statement" class="rounded-xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center">
        <ShieldExclamationIcon class="mx-auto h-10 w-10 text-slate-300" />
        <p class="mt-3 text-sm font-medium text-slate-800">No hazard pay statement yet</p>
        <p class="mt-1 text-sm text-slate-500">When HR sends your monthly computation for review, it will appear here and in your notifications.</p>
      </div>

      <template v-else>
        <!-- Period switcher -->
        <nav v-if="history.length > 1" class="-mt-2 flex gap-1.5 overflow-x-auto pb-1" aria-label="Earlier statements">
          <Link v-for="h in history" :key="h.id" :href="route('my-hazard.show', h.id)"
            class="shrink-0 rounded-full border px-3 py-1 text-xs font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="h.id === statement.id ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'">
            {{ monthOf(h) }}{{ h.basis === 'advance' ? ' · Advance' : '' }}
          </Link>
        </nav>

        <!-- Status banner -->
        <div v-if="needsAction" class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" />
          <p>
            <span v-if="statement.revision > 1" class="font-medium">HR sent you a revised statement (revision {{ statement.revision }}). </span>
            Review the computation below, then confirm it or tell HR what looks wrong. It goes to the committee after the deadline.
          </p>
        </div>
        <div v-else-if="statement.status === 'confirmed'" class="flex items-start gap-3 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900">
          <CheckCircleIcon class="mt-0.5 h-5 w-5 shrink-0 text-green-600" />
          <p>You confirmed this statement. <span v-if="open">You can still raise a concern until the deadline.</span></p>
        </div>
        <div v-else-if="!open" class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
          The feedback window for this period is closed. You can still read your statement and the conversation below.
        </div>

        <div v-if="statement.basis === 'advance'" class="rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900">
          This is an advance computation made before the month ended<template v-if="statement.cut_off">, using your DTR up to {{ dayText(statement.cut_off) }}</template>. Approved leaves are already left out; your other working days are counted as present. The actual figures are computed afterwards.
        </div>

        <div data-help="hazard-summary"><StatementHero :row="statement.row" :deadline="statement.deadline" :open="open" /></div>

        <!-- Calendar + day detail -->
        <section data-help="hazard-calendar" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="cal-h">
          <h2 id="cal-h" class="text-sm font-semibold text-slate-900">Day by day</h2>
          <p class="mt-0.5 text-xs text-slate-500">Tap a day to see the details.</p>
          <div class="mt-4 grid gap-6 md:grid-cols-[minmax(0,320px)_1fr]">
            <DayHeatStrip :daily="daily" :period-from="statement.period_from" :period-to="statement.period_to" :selected="selected" @select="selected = $event" />

            <div>
              <div v-if="selectedDay" class="rounded-lg border border-slate-200 p-4">
                <div class="flex items-start justify-between gap-2">
                  <p class="text-sm font-semibold text-slate-900">{{ dayText(selectedDay.date) }}</p>
                  <AppBadge :color="selectedDay.credit >= 1 ? 'indigo' : selectedDay.credit > 0 ? 'blue' : 'slate'">{{ creditText(selectedDay.credit) }}</AppBadge>
                </div>
                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                  <div><dt class="text-xs text-slate-500">Status</dt><dd class="text-slate-800">{{ selectedDay.status }}</dd></div>
                  <div><dt class="text-xs text-slate-500">In campus</dt><dd class="tabular-nums text-slate-800">{{ selectedDay.in_campus ?? '—' }}</dd></div>
                  <div><dt class="text-xs text-slate-500">Time in</dt><dd class="tabular-nums text-slate-800">{{ selectedDay.time_in ?? '—' }}</dd></div>
                  <div><dt class="text-xs text-slate-500">Time out</dt><dd class="tabular-nums text-slate-800">{{ selectedDay.time_out ?? '—' }}</dd></div>
                  <div v-if="selectedDay.official_time" class="col-span-2"><dt class="text-xs text-slate-500">Official time</dt><dd class="text-slate-800">{{ selectedDay.official_time }}</dd></div>
                  <div v-if="selectedDay.gatepasses?.length" class="col-span-2"><dt class="text-xs text-slate-500">Gate pass out</dt><dd class="text-slate-800">{{ selectedDay.gatepasses.join(', ') }}</dd></div>
                </dl>
                <p v-if="selectedDay.incomplete" class="mt-3 text-xs text-amber-700">Incomplete punches on this day.</p>
                <AppButton v-if="open" variant="secondary" size="sm" class="mt-4" @click="openConcern(selectedDay.date)">This looks wrong</AppButton>
              </div>
              <p v-else class="rounded-lg border border-dashed border-slate-200 px-4 py-8 text-center text-sm text-slate-400">Select a day on the calendar.</p>

              <p v-if="statement.row.remarks" class="mt-4 text-xs leading-relaxed text-slate-500"><span class="font-medium text-slate-700">Remarks:</span> {{ statement.row.remarks }}</p>
              <p v-if="statement.row.note" class="mt-2 text-xs leading-relaxed text-slate-500"><span class="font-medium text-slate-700">HR note:</span> {{ statement.row.note }}</p>
            </div>
          </div>
        </section>

        <!-- How it is computed -->
        <details data-help="hazard-computed" class="group rounded-xl border border-slate-200 bg-white shadow-sm">
          <summary class="cursor-pointer list-none px-5 py-4 text-sm font-semibold text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
            How this was computed
            <span class="ml-1 text-xs font-normal text-slate-400 group-open:hidden">Show</span>
          </summary>
          <div class="space-y-4 border-t border-slate-100 px-5 py-4 text-sm text-slate-600">
            <ul class="list-disc space-y-1 pl-5">
              <li>Hours in campus count from your punches within your official time, minus lunch and any time you were out on a gate pass, up to 8 hours.</li>
              <li>6 hours or more is a full day (1). 4 to under 6 hours is a half day (0.5). Under 4 hours is not counted.</li>
              <li>Work-from-home and official-travel days are not counted as exposure.</li>
            </ul>
            <div class="grid gap-3 sm:grid-cols-2">
              <div v-for="t in [{ n: 'Low risk', rows: LOW, k: 'low' }, { n: 'High risk', rows: HIGH, k: 'high' }]" :key="t.k"
                class="rounded-lg border p-3" :class="statement.row.risk_level === t.k || (t.k === 'low' && !statement.row.risk_level) ? 'border-indigo-300 bg-indigo-50/40' : 'border-slate-200'">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t.n }}</p>
                <table class="mt-2 w-full text-sm"><tbody>
                  <tr v-for="r in t.rows" :key="r[0]"><td class="py-0.5 text-slate-600">{{ r[0] }}</td><td class="py-0.5 text-right font-medium tabular-nums text-slate-900">{{ r[1] }}</td></tr>
                </tbody></table>
              </div>
            </div>
          </div>
        </details>

        <!-- Conversation -->
        <section data-help="hazard-thread" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="conv-h">
          <h2 id="conv-h" class="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <ChatBubbleLeftRightIcon class="h-4 w-4 text-slate-400" />Conversation with HR
          </h2>
          <div class="mt-4"><FeedbackThread :messages="messages" :evidence-href="evidenceHref" /></div>
          <form v-if="messages.length" class="mt-4 space-y-2" @submit.prevent="sendReply">
            <AppTextarea v-model="replyForm.body" :rows="2" placeholder="Write a reply…" :error="replyForm.errors.body" />
            <div class="flex justify-end"><AppButton type="submit" size="sm" :loading="replyForm.processing" :disabled="replyForm.body.trim().length < 2">Send reply</AppButton></div>
          </form>
        </section>
      </template>
    </div>

    <!-- Sticky action bar (bottom sheet on phones) -->
    <div v-if="statement && open"
      data-help="hazard-actions"
      class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 px-4 py-3 backdrop-blur sm:static sm:z-auto sm:mx-auto sm:max-w-4xl sm:border-0 sm:bg-transparent sm:px-0 sm:py-0 sm:backdrop-blur-none">
      <div class="mx-auto flex max-w-4xl gap-2 sm:justify-end">
        <AppButton variant="secondary" class="flex-1 sm:flex-none" @click="openConcern()">Raise a concern</AppButton>
        <AppButton v-if="!(['confirmed', 'concern'].includes(statement.status))" class="flex-1 sm:flex-none" :loading="confirming" @click="confirmStatement">Confirm statement</AppButton>
      </div>
    </div>

    <ConcernModal v-if="statement" :show="concernOpen" :statement-id="statement.id" :daily="daily" :preselected="concernDay" @close="concernOpen = false" @submitted="reload" />
  </AdminLayout>
</template>
