<script setup>
/**
 * "Where is my IPCR, what do I do next, and by when" for one open rating period. Display only: the stage and headline
 * come from ipcrJourney.js, so this card and the record page always agree. Submitting and signing stay on that page.
 */
import { computed } from "vue"
import AppButton from "@/Components/AppButton.vue"
import { ArrowRightIcon, CheckIcon, PlusIcon } from "@heroicons/vue/24/outline"
import { journeyFor } from "@/Utils/ipcrJourney.js"
import { progressCounts } from "@/Utils/ipcrIndex.js"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"

const props = defineProps({
  period: { type: Object, default: null },
  record: { type: Object, default: null },
  readiness: { type: Object, default: null },
  supervisorName: { type: String, default: null },
  busy: { type: Boolean, default: false },
})

defineEmits(["generate", "open"])

const journey = computed(() => (props.record ? journeyFor({
  status: props.record.status,
  viewer: "employee",
  isOwner: true,
  supervisorName: props.supervisorName,
  items: [...(props.record.core_items ?? []), ...(props.record.support_items ?? [])],
  statusLogs: props.record.status_logs,
  signedAt: props.record.director_signed_at,
}) : null))

const counts = computed(() => progressCounts(props.record))
// Accomplishments only mean something once the targets are approved.
const bars = computed(() => [
  ["Targets written", counts.value.targets],
  ...(journey.value?.stageIndex >= 2 ? [["Accomplishments recorded", counts.value.accomplishments]] : []),
])
const currentStage = computed(() => journey.value?.stages.find((s) => s.state === "current") ?? null)
const yourTurn = computed(() => journey.value?.turn === "you")

const longDate = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString("en-PH", { year: "numeric", month: "long", day: "numeric" }) : null)
const dates = computed(() => [
  ["Period", props.period?.start_date && props.period?.end_date ? `${longDate(props.period.start_date)} to ${longDate(props.period.end_date)}` : null],
  ["IPCR due to HR", longDate(props.period?.hr_deadline)],
  ["Reviewer", props.supervisorName],
].filter(([, value]) => value))

function dotClass(stage) {
  if (stage.state === "done") return "bg-indigo-600 text-white"
  if (stage.state !== "current") return "bg-slate-200 text-slate-500"
  return journey.value.returned
    ? "border-2 border-danger-600 bg-white text-danger-600 ring-4 ring-danger-100"
    : "border-2 border-indigo-600 bg-white text-indigo-600 ring-4 ring-indigo-100"
}
</script>

<template>
  <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70 sm:p-5" aria-label="Current rating period">
    <p v-if="!period" class="text-sm text-slate-600">
      <span class="font-semibold text-indigo-900">No rating period is open.</span>
      Your past IPCRs are listed below. You can start a new one once a period opens.
    </p>

    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-base font-semibold text-indigo-900">{{ period.label }}</h2>
        <span v-if="record" class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="ipcrStatusClass(record.status)">{{ record.status }}</span>
        <span v-else class="inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">Not started</span>
      </div>

      <template v-if="record">
        <ol class="mt-4 flex" aria-label="IPCR progress">
          <li v-for="(stage, i) in journey.stages" :key="stage.key" class="relative flex-1 text-center" :aria-current="stage.state === 'current' ? 'step' : undefined">
            <span v-if="i < journey.stages.length - 1" class="absolute left-1/2 top-[11px] h-0.5 w-full" :class="stage.state === 'done' ? 'bg-indigo-600' : 'bg-slate-200'" aria-hidden="true" />
            <span class="relative z-[1] mx-auto flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-semibold" :class="dotClass(stage)">
              <CheckIcon v-if="stage.state === 'done'" class="h-3.5 w-3.5" aria-hidden="true" />
              <template v-else>{{ i + 1 }}</template>
            </span>
            <span class="mt-1.5 hidden px-0.5 text-[11px] leading-tight sm:block" :class="stage.state === 'current' ? 'font-semibold text-indigo-900' : 'text-slate-500'">{{ stage.label }}</span>
          </li>
        </ol>
        <p v-if="currentStage" class="mt-2 text-xs font-medium text-indigo-900 sm:hidden">Step {{ journey.stageIndex + 1 }} of {{ journey.stages.length }}: {{ currentStage.label }}</p>

        <p class="mt-4 text-sm font-semibold text-indigo-900">{{ journey.headline }}</p>
        <p v-if="journey.returned" class="mt-2 whitespace-pre-line break-words rounded-lg border-l-4 border-danger-600 bg-danger-50 px-3 py-2 text-sm text-slate-700">
          <span class="font-medium">Returned<template v-if="journey.returned.by"> by {{ journey.returned.by }}</template></span><template v-if="journey.returned.reason">: {{ journey.returned.reason }}</template>
        </p>

        <p v-if="!counts.total" class="mt-2 text-xs text-slate-600">No rows yet</p>
        <dl v-else class="mt-3 grid gap-3 sm:grid-cols-2">
          <div v-for="[label, done] in bars" :key="label">
            <div class="flex justify-between text-xs text-slate-600">
              <dt>{{ label }}</dt>
              <dd class="font-semibold tabular-nums text-indigo-900">{{ done }} of {{ counts.total }}</dd>
            </div>
            <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-200" aria-hidden="true">
              <div class="h-full rounded-full bg-indigo-600" :style="{ width: `${(done / counts.total) * 100}%` }" />
            </div>
          </div>
        </dl>
        <p v-if="record.pending_requests_count" class="mt-2 text-xs text-slate-600">
          {{ record.pending_requests_count }} function request{{ record.pending_requests_count > 1 ? "s" : "" }} waiting for a decision.
        </p>
      </template>

      <template v-else-if="readiness">
        <p class="mt-3 text-sm font-semibold text-indigo-900">
          {{ readiness.blocker ? "You can't generate targets yet." : "Start by generating your targets." }}
        </p>
        <p v-if="readiness.blocker" class="mt-1 text-sm text-slate-700">{{ readiness.blocker }}</p>
        <p class="mt-1 text-xs tabular-nums text-slate-600">
          Core functions: {{ readiness.core }} · Support functions: {{ readiness.support }}
        </p>
      </template>

      <div class="mt-4 flex flex-col gap-3 border-t border-slate-100 pt-3 sm:flex-row sm:items-end sm:justify-between">
        <dl class="flex flex-wrap gap-x-6 gap-y-2">
          <div v-for="[label, value] in dates" :key="label">
            <dt class="text-[11px] text-slate-500">{{ label }}</dt>
            <dd class="text-xs font-medium text-slate-700">{{ value }}</dd>
          </div>
        </dl>
        <AppButton v-if="record" :variant="yourTurn ? 'primary' : 'secondary'" class="justify-center" @click="$emit('open', record)">
          {{ yourTurn ? "Continue" : "View IPCR" }} <ArrowRightIcon class="h-4 w-4" />
        </AppButton>
        <AppButton v-else class="justify-center" :disabled="busy || !!readiness?.blocker" data-help="ipcr-generate" @click="$emit('generate')">
          <PlusIcon class="h-4 w-4" /> Generate targets
        </AppButton>
      </div>
    </template>
  </section>
</template>
