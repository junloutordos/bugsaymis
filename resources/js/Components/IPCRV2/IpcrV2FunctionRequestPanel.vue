<script setup>
// "Your function requests": what the employee asked for, where each request is, and a plain guide.
// The request form is mounted by the page (it is also opened from a row's "Request removal").
import { computed, ref } from "vue"
import { router } from "@inertiajs/vue3"
import AppButton from "@/Components/AppButton.vue"
import { CheckIcon, ClockIcon, XMarkIcon, MinusIcon, ChevronDownIcon, PlusIcon } from "@heroicons/vue/24/outline"
import { confirmAction } from "@/Composables/useConfirm.js"
import { useSubmit } from "@/Composables/useSubmit"
import { statusView, trackerSteps, guideSteps, removalNote, planLabel } from "@/Utils/ipcrFunctionRequests.js"

const props = defineProps({
  requests: { type: Array, default: () => [] },
  meta: { type: Object, default: () => ({ canRequest: false, approverName: null }) },
})
const emit = defineEmits(["new-request"])

const { submit } = useSubmit()
const guideOpen = ref(false)
const waiting = computed(() => props.requests.filter((r) => r.status === "pending").length)

const ICONS = { check: CheckIcon, clock: ClockIcon, x: XMarkIcon, minus: MinusIcon }
const TONE = {
  amber: "bg-amber-50 text-amber-800 border-amber-200",
  green: "bg-success-50 text-success-700 border-success-100",
  red: "bg-danger-50 text-danger-700 border-danger-100",
  slate: "bg-slate-100 text-slate-600 border-slate-200",
}
const DOT = {
  done: "bg-indigo-600 text-white",
  current: "bg-white text-indigo-700 ring-2 ring-indigo-600",
  stopped: "bg-slate-300 text-white",
  upcoming: "bg-slate-100 text-slate-400",
}

function fmt(d) {
  if (!d) return ""
  const dt = new Date(d)
  return isNaN(dt) ? "" : dt.toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" })
}

async function withdraw(request) {
  if (!(await confirmAction({ title: "Withdraw this request?", text: "Your rater will no longer see it. You can send a new one any time your targets are still being prepared.", confirmText: "Withdraw" }))) return
  submit((opts) => router.post(route("employee-ipcr-v2.function-requests.withdraw", request.id), {}, opts))
}
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white" aria-labelledby="fr-title">
    <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5">
      <div class="flex items-center gap-2">
        <h2 id="fr-title" class="text-sm font-semibold text-slate-800">Your function requests</h2>
        <span v-if="waiting" class="inline-flex items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
          <ClockIcon class="h-3 w-3" aria-hidden="true" />{{ waiting }} waiting
        </span>
      </div>
      <AppButton v-if="meta.canRequest" size="sm" @click="emit('new-request')">
        <PlusIcon class="h-4 w-4" aria-hidden="true" />Request a function
      </AppButton>
    </div>

    <p v-if="!meta.canRequest" class="border-t border-slate-100 px-4 py-3 text-sm text-slate-500 sm:px-5">
      Functions can only be changed while your targets are still being prepared. To ask for a change now, ask your rater to return the IPCR first.
    </p>
    <p v-else class="border-t border-slate-100 px-4 py-3 text-sm text-slate-500 sm:px-5">
      Missing a function, or carrying one that is not yours? Ask {{ meta.approverName ?? "your rater" }} to add or remove it.
    </p>

    <ul v-if="requests.length" class="divide-y divide-slate-100 border-t border-slate-100">
      <li v-for="r in requests" :key="r.id" class="px-4 py-3 sm:px-5">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="text-sm text-slate-800">
              <span class="font-semibold">{{ r.action === "add" ? "Add" : "Remove" }}</span> · {{ r.label }}
              <span class="text-xs text-slate-400">({{ r.function_type }})</span>
            </p>
            <p class="mt-0.5 text-xs text-slate-400">Sent {{ fmt(r.created_at) }}</p>
          </div>
          <span :class="TONE[statusView(r.status).tone]" class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold">
            <component :is="ICONS[statusView(r.status).icon]" class="h-3 w-3" aria-hidden="true" />{{ statusView(r.status).label }}
          </span>
        </div>

        <ol class="mt-2 flex items-center gap-2 text-[11px] text-slate-500" :aria-label="`Progress of the request to ${r.action} ${r.label}`">
          <li v-for="(s, i) in trackerSteps(r)" :key="s.key" class="flex items-center gap-2">
            <span :class="DOT[s.state]" class="inline-flex h-5 w-5 items-center justify-center rounded-full text-[11px] font-semibold">
              <CheckIcon v-if="s.state === 'done'" class="h-3 w-3" aria-hidden="true" /><XMarkIcon v-else-if="s.state === 'stopped'" class="h-3 w-3" aria-hidden="true" /><template v-else>{{ i + 1 }}</template>
            </span>
            <span :class="s.state === 'current' ? 'font-semibold text-slate-800' : ''">{{ s.label }}</span>
            <span v-if="i < 2" class="hidden h-px w-4 bg-slate-200 sm:inline-block" aria-hidden="true" />
          </li>
        </ol>

        <ul v-if="r.plans?.length && r.action === 'add'" class="mt-2 space-y-0.5 text-xs text-slate-500">
          <li v-for="p in r.plans" :key="p.id">{{ planLabel(p) }}</li>
        </ul>
        <p class="mt-2 text-xs text-slate-500"><span class="font-medium text-slate-600">Your reason:</span> {{ r.reason }}</p>
        <p v-if="removalNote(r) && r.status === 'pending'" class="mt-1 text-xs text-slate-400">{{ removalNote(r) }}</p>
        <p v-if="r.status === 'declined' && r.decision_note" class="mt-2 rounded-lg border border-danger-100 bg-danger-50 px-3 py-2 text-xs text-danger-700">
          <span class="font-semibold">{{ r.decided_by_name ?? "Your rater" }} declined:</span> {{ r.decision_note }}
        </p>
        <p v-if="r.status === 'approved'" class="mt-2 text-xs text-success-700">Approved{{ r.decided_by_name ? ` by ${r.decided_by_name}` : "" }} on {{ fmt(r.decided_at) }}.</p>
        <button v-if="r.status === 'pending'" type="button" class="mt-2 text-xs font-medium text-indigo-600 hover:underline" @click="withdraw(r)">Withdraw this request</button>
      </li>
    </ul>
    <p v-else class="border-t border-slate-100 px-4 py-4 text-center text-sm text-slate-400 sm:px-5">No requests yet.</p>

    <div class="border-t border-slate-100">
      <button type="button" class="flex w-full items-center justify-between px-4 py-2.5 text-left text-xs font-semibold text-slate-600 hover:bg-slate-50 sm:px-5" :aria-expanded="guideOpen" aria-controls="fr-guide" @click="guideOpen = !guideOpen">
        How function requests work
        <ChevronDownIcon class="h-4 w-4 transition-transform" :class="guideOpen ? 'rotate-180' : ''" aria-hidden="true" />
      </button>
      <ol v-show="guideOpen" id="fr-guide" class="list-decimal space-y-1.5 px-9 pb-4 pr-5 text-sm text-slate-600">
        <li v-for="line in guideSteps()" :key="line">{{ line }}</li>
      </ol>
    </div>
  </section>
</template>
