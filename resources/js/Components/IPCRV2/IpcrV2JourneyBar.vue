<script setup>
/**
 * IpcrV2JourneyBar — "where is this IPCR, whose turn is it, what happens next" for every role. Display only: it reads
 * the status through ipcrJourney.js and emits `action` keys; each page maps them onto the handlers it already has.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue"
import AppButton from "@/Components/AppButton.vue"
import { CheckIcon, CheckBadgeIcon, ClockIcon, ExclamationTriangleIcon, ArrowRightCircleIcon, ChevronDownIcon } from "@heroicons/vue/24/outline"
import { journeyFor } from "@/Utils/ipcrJourney.js"
import { guideFor } from "@/Utils/ipcrJourneyGuide.js"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"

const props = defineProps({
  status: { type: String, required: true },
  viewer: { type: String, required: true }, // employee | myunit | division_chief | hr | pmt | admin
  isOwner: { type: Boolean, default: false },
  isMutable: { type: Boolean, default: true },
  employeeName: { type: String, default: "the employee" },
  supervisorName: { type: String, default: null },
  items: { type: Array, default: () => [] },
  statusLogs: { type: Array, default: () => [] },
  signedAt: { type: String, default: null },
  busy: { type: Boolean, default: false },
  canApprove: { type: Boolean, default: true },
  canDirectorSign: { type: Boolean, default: true },
})

const emit = defineEmits(["action"])

const journey = computed(() => journeyFor({
  status: props.status, viewer: props.viewer, isOwner: props.isOwner, isMutable: props.isMutable,
  employeeName: props.employeeName, supervisorName: props.supervisorName, items: props.items,
  statusLogs: props.statusLogs, signedAt: props.signedAt,
  canApprove: props.canApprove, canDirectorSign: props.canDirectorSign,
}))
const guide = computed(() => guideFor({ status: props.status, viewer: props.viewer, isOwner: props.isOwner }))

const returned = computed(() => journey.value.returned)
const stepText = computed(() => (journey.value.stageIndex === null ? null : `Step ${journey.value.stageIndex + 1} of ${journey.value.stages.length}`))
const currentLabel = computed(() => journey.value.stages.find((s) => s.state === "current")?.label ?? null)

// Remembered per browser; storage can be unavailable (private mode), which must never break the page.
const GUIDE_KEY = "ipcr-journey-guide-open"
const COLLAPSED_KEY = "ipcr-journey-collapsed"
const readFlag = (key) => { try { return window.localStorage.getItem(key) === "1" } catch { return false } }
const writeFlag = (key, on) => { try { window.localStorage.setItem(key, on ? "1" : "0") } catch { /* storage unavailable */ } }

const guideOpen = ref(readFlag(GUIDE_KEY))
const collapsed = ref(readFlag(COLLAPSED_KEY))
watch(guideOpen, (v) => writeFlag(GUIDE_KEY, v))
watch(collapsed, (v) => writeFlag(COLLAPSED_KEY, v))

// A 1px sentinel at the card's bottom edge: once it has scrolled above the top bar, the card is out of view and the
// slim bar takes over so "where we are" stays visible while the long document is read.
const sentinel = ref(null)
const pinned = ref(false)
let observer = null
onMounted(() => {
  if (!sentinel.value || typeof IntersectionObserver === "undefined") return
  observer = new IntersectionObserver(
    ([entry]) => { pinned.value = !entry.isIntersecting && entry.boundingClientRect.top < 0 },
    { rootMargin: "-56px 0px 0px 0px" },
  )
  observer.observe(sentinel.value)
})
onBeforeUnmount(() => { observer?.disconnect(); observer = null })

const primaryAction = computed(() => journey.value.actions.find((a) => a.tone === "primary") ?? null)

function dotClass(stage) {
  if (stage.state === "done") return "bg-indigo-600 text-white"
  if (stage.state === "current") {
    return returned.value
      ? "bg-white border-2 border-danger-600 text-danger-600 ring-4 ring-danger-100"
      : "bg-white border-2 border-indigo-600 text-indigo-600 ring-4 ring-indigo-100"
  }
  return "bg-slate-200 text-slate-500"
}
function labelClass(stage) {
  if (stage.state === "current") return returned.value ? "font-semibold text-danger-700" : "font-semibold text-indigo-800"
  return stage.state === "done" ? "text-slate-700" : "text-slate-400"
}
function stateText(stage) {
  if (stage.state === "done") return "done"
  if (stage.state === "current") return returned.value ? "returned, current stage" : "current stage"
  return "not started"
}

const box = computed(() => {
  if (returned.value) return { cls: "border-danger-600 bg-danger-50", icon: ExclamationTriangleIcon, iconCls: "text-danger-600" }
  if (journey.value.finished) return { cls: "border-success-600 bg-success-50", icon: CheckBadgeIcon, iconCls: "text-success-600" }
  if (journey.value.turn === "you") return { cls: "border-indigo-600 bg-indigo-50", icon: ArrowRightCircleIcon, iconCls: "text-indigo-600" }
  return { cls: "border-slate-300 bg-slate-50", icon: ClockIcon, iconCls: "text-slate-500" }
})
</script>

<template>
  <section class="mb-4 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" aria-labelledby="ipcr-journey-title">
    <div class="flex flex-wrap items-center justify-between gap-2 px-4 pt-4 sm:px-5">
      <div class="flex min-w-0 items-center gap-2">
        <h2 id="ipcr-journey-title" class="text-sm font-semibold text-slate-800">IPCR progress</h2>
        <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="ipcrStatusClass(status)">{{ status }}</span>
      </div>
      <div class="flex items-center gap-3">
        <p v-if="stepText" class="text-xs text-slate-500 tabular-nums">{{ stepText }}</p>
        <button
          type="button"
          class="rounded text-xs font-medium text-slate-500 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          :aria-expanded="!collapsed"
          @click="collapsed = !collapsed"
        >{{ collapsed ? "Show details" : "Hide details" }}</button>
      </div>
    </div>

    <ol class="mt-4 flex px-4 sm:px-5" aria-label="IPCR progress">
      <li
        v-for="(stage, i) in journey.stages"
        :key="stage.key"
        class="relative flex-1 text-center"
        :aria-current="stage.state === 'current' ? 'step' : undefined"
      >
        <span
          v-if="i < journey.stages.length - 1"
          class="absolute left-1/2 top-[11px] h-0.5 w-full"
          :class="stage.state === 'done' ? 'bg-indigo-600' : 'bg-slate-200'"
          aria-hidden="true"
        />
        <span class="relative z-[1] mx-auto flex h-6 w-6 items-center justify-center rounded-full text-[11px] font-semibold" :class="dotClass(stage)">
          <CheckIcon v-if="stage.state === 'done'" class="h-3.5 w-3.5" aria-hidden="true" />
          <template v-else>{{ i + 1 }}</template>
        </span>
        <span class="mt-1.5 hidden px-0.5 text-[11px] leading-tight sm:block" :class="labelClass(stage)" aria-hidden="true">{{ stage.label }}</span>
        <span class="sr-only">{{ stage.label }}: {{ stateText(stage) }}</span>
      </li>
    </ol>
    <p v-if="currentLabel" class="mt-2 px-4 text-xs font-medium sm:hidden" :class="returned ? 'text-danger-700' : 'text-indigo-800'">{{ currentLabel }}</p>

    <div class="mx-4 mt-4 rounded-lg border-l-4 px-3 py-3 sm:mx-5" :class="box.cls">
      <div class="flex items-start gap-2.5">
        <component :is="box.icon" class="mt-0.5 h-5 w-5 shrink-0" :class="box.iconCls" aria-hidden="true" />
        <div class="min-w-0 flex-1">
          <p class="break-words text-sm font-semibold text-slate-900">{{ journey.headline }}</p>
          <p v-if="returned" class="mt-1 break-words text-xs text-slate-700">
            <span class="font-medium">Returned for revision</span><template v-if="returned.by"> by {{ returned.by }}</template><template v-if="returned.reason">: {{ returned.reason }}</template>
          </p>
          <p v-if="journey.detail && !collapsed" class="mt-0.5 text-xs text-slate-600">{{ journey.detail }}</p>
          <p v-if="journey.checklist && !collapsed" class="mt-1 text-xs text-slate-700 tabular-nums">{{ journey.checklist.text }}</p>
        </div>
      </div>
      <div v-if="journey.actions.length" class="mt-3 flex flex-wrap gap-2 pl-7">
        <AppButton
          v-for="a in journey.actions"
          :key="a.key"
          size="sm"
          :variant="a.tone === 'primary' ? 'primary' : 'secondary'"
          :disabled="busy"
          @click="emit('action', a.key)"
        >{{ a.label }}</AppButton>
      </div>
    </div>

    <div v-if="!collapsed" class="px-4 pb-4 pt-2 sm:px-5">
      <button
        type="button"
        class="inline-flex items-center gap-1 rounded text-xs font-semibold text-indigo-600 hover:text-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        :aria-expanded="guideOpen"
        aria-controls="ipcr-journey-guide"
        @click="guideOpen = !guideOpen"
      >
        How this page works
        <ChevronDownIcon class="h-3.5 w-3.5 transition-transform" :class="guideOpen ? 'rotate-180' : ''" aria-hidden="true" />
      </button>
      <div v-show="guideOpen" id="ipcr-journey-guide" class="mt-2 rounded-lg bg-slate-50 px-4 py-3 text-xs text-slate-700">
        <p class="font-semibold text-slate-800">{{ guide.title }}</p>
        <ol class="mt-1.5 list-decimal space-y-1 pl-4">
          <li v-for="(s, i) in guide.steps" :key="'s' + i">{{ s }}</li>
        </ol>
        <ul v-if="guide.tips.length" class="mt-2 list-disc space-y-1 pl-4 text-slate-600">
          <li v-for="(t, i) in guide.tips" :key="'t' + i">{{ t }}</li>
        </ul>
      </div>
    </div>
    <div v-else class="pb-4" />
    <span ref="sentinel" class="block h-px" aria-hidden="true" />
  </section>

  <!-- Zero-height sticky wrapper: the slim bar overlays the page without shifting it when it appears. -->
  <div class="sticky top-[calc(var(--imp-banner-h,0px)+3.5rem)] z-10 h-0">
    <div
      v-show="pinned"
      role="status"
      class="absolute inset-x-0 top-0 flex items-center gap-3 rounded-b-xl bg-white/95 px-4 py-2 shadow-md ring-1 ring-slate-200/70"
    >
      <span class="flex shrink-0 items-center gap-1" aria-hidden="true">
        <span v-for="stage in journey.stages" :key="'p-' + stage.key" class="h-2 w-2 rounded-full" :class="stage.state === 'done' ? 'bg-indigo-600' : stage.state === 'current' ? (returned ? 'bg-danger-600' : 'bg-indigo-600 ring-2 ring-indigo-200') : 'bg-slate-300'" />
      </span>
      <p class="min-w-0 flex-1 truncate text-xs text-slate-700">
        <span v-if="currentLabel" class="font-semibold" :class="returned ? 'text-danger-700' : 'text-indigo-800'">{{ currentLabel }}</span>
        <span v-if="currentLabel"> · </span>{{ journey.headline }}
      </p>
      <AppButton v-if="primaryAction" size="sm" :disabled="busy" @click="emit('action', primaryAction.key)">{{ primaryAction.label }}</AppButton>
    </div>
  </div>
</template>
