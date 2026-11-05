<script setup>
/**
 * ProgressReportsPanel — the ratee's "Reports" tab. Cycles come from the rating period's cadence; the employee
 * writes a short narrative, the system adds a snapshot of what was logged, and the supervisor answers with a flag
 * per target. Submission goes to IPCRV2\ProgressReportController@store.
 */
import { computed, ref } from "vue"
import { router } from "@inertiajs/vue3"
import AppModal from "@/Components/AppModal.vue"
import AppTextarea from "@/Components/AppTextarea.vue"
import AppButton from "@/Components/AppButton.vue"
import EmptyState from "@/Components/EmptyState.vue"
import { DocumentChartBarIcon, ChevronDownIcon } from "@heroicons/vue/24/outline"

const props = defineProps({ reports: { type: Array, default: () => [] } })

const STATE = {
  open:         { label: "Open",             pill: "bg-slate-100 text-slate-600" },
  due:          { label: "Due",              pill: "bg-warning-50 text-warning-700" },
  overdue:      { label: "Overdue",          pill: "bg-danger-50 text-danger-600" },
  submitted:    { label: "Awaiting review",  pill: "bg-indigo-50 text-indigo-700" },
  reviewed:     { label: "Reviewed",         pill: "bg-success-50 text-success-700" },
  needs_action: { label: "Action requested", pill: "bg-warning-50 text-warning-700" },
}
const FLAG = {
  on_track: { label: "On track", pill: "bg-success-50 text-success-700" },
  at_risk:  { label: "At risk",  pill: "bg-warning-50 text-warning-700" },
  behind:   { label: "Behind",   pill: "bg-danger-50 text-danger-600" },
}

const fmtDate = (d) =>
  d ? new Date(d.slice(0, 10) + "T00:00:00").toLocaleDateString("en-PH", { month: "short", day: "numeric", year: "numeric" }) : ""

const expanded = ref({})
const toggle = (k) => (expanded.value = { ...expanded.value, [k]: !expanded.value[k] })

const canSubmit = (c) => c.state !== "reviewed"
const actionLabel = (c) => (c.report ? (c.state === "needs_action" ? "Resubmit" : "Edit") : "Write report")

// ── Submit modal ────────────────────────────────────────────────────────────
const active = ref(null) // { recordId, cycle }
const narrative = ref("")
const errors = ref({})
const busy = ref(false)

function openForm(recordId, cycle) {
  active.value = { recordId, cycle }
  narrative.value = cycle.report?.narrative ?? ""
  errors.value = {}
}

function submit() {
  busy.value = true
  router.post(
    route("ipcr-v2-progress.store", active.value.recordId),
    { cycle_key: active.value.cycle.key, narrative: narrative.value },
    {
      preserveScroll: true,
      onSuccess: () => (active.value = null),
      onError: (e) => (errors.value = e),
      onFinish: () => (busy.value = false),
    },
  )
}

const labelOf = (cycle) => Object.fromEntries((cycle.report?.snapshot?.items ?? []).map((i) => [i.kind + ":" + i.id, i.label]))
const preview = computed(() => active.value?.cycle.preview ?? null)
</script>

<template>
  <EmptyState
    v-if="!reports.length"
    :icon="DocumentChartBarIcon"
    title="No progress reports yet"
    subtitle="Reports open once your targets are approved."
  />

  <div v-else class="space-y-6">
    <section v-for="rec in reports" :key="rec.record_id">
      <div class="mb-2.5 flex items-baseline justify-between gap-3">
        <h2 class="font-heading text-sm font-semibold text-indigo-900">{{ rec.period }}</h2>
        <span class="text-xs text-slate-500">{{ rec.cadence === "off" ? "Reporting is off for this period" : rec.cadence === "quarterly" ? "Quarterly reports" : "Monthly reports" }}</span>
      </div>

      <div v-if="!rec.cycles.length" class="rounded-xl bg-white px-5 py-6 text-sm text-slate-500 shadow-sm ring-1 ring-slate-200/70">
        {{ rec.cadence === "off" ? "No reports are required for this period." : "Your first report opens once your targets are approved." }}
      </div>

      <ul v-else class="divide-y divide-slate-100 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <li v-for="c in rec.cycles" :key="c.key">
          <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3.5">
            <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left focus:outline-none focus-visible:underline" :aria-expanded="!!expanded[c.key]" @click="toggle(c.key)">
              <ChevronDownIcon class="h-4 w-4 shrink-0 text-slate-400 transition-transform" :class="expanded[c.key] ? '' : '-rotate-90'" />
              <span class="min-w-0">
                <span class="block text-sm font-semibold text-indigo-900">{{ c.label }}</span>
                <span class="block text-xs text-slate-500">{{ fmtDate(c.start) }} – {{ fmtDate(c.end) }}</span>
              </span>
            </button>
            <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="STATE[c.state].pill">{{ STATE[c.state].label }}</span>
            <AppButton v-if="canSubmit(c)" size="sm" :variant="c.report ? 'secondary' : 'primary'" @click="openForm(rec.record_id, c)">{{ actionLabel(c) }}</AppButton>
          </div>

          <div v-if="expanded[c.key]" class="space-y-4 border-t border-slate-100 bg-slate-50/50 px-5 py-4">
            <template v-if="c.report">
              <div>
                <p class="text-xs font-medium text-slate-500">Your report · submitted {{ fmtDate(c.report.submitted_at) }}</p>
                <p class="mt-1 text-sm text-slate-800 whitespace-pre-line">{{ c.report.narrative }}</p>
              </div>

              <div v-if="c.report.reviewer_comment" class="rounded-lg bg-white px-4 py-3 ring-1 ring-slate-200/70">
                <p class="text-xs font-medium text-slate-500">Supervisor's comment</p>
                <p class="mt-1 text-sm text-slate-800 whitespace-pre-line">{{ c.report.reviewer_comment }}</p>
              </div>

              <ul v-if="c.report.reviews.length" class="space-y-2">
                <li v-for="v in c.report.reviews" :key="v.item_key" class="flex flex-wrap items-start gap-x-3 gap-y-1">
                  <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="FLAG[v.flag].pill">{{ FLAG[v.flag].label }}</span>
                  <div class="min-w-0 flex-1">
                    <p class="text-sm text-slate-800">{{ labelOf(c)[v.item_key] ?? "Target" }}</p>
                    <p v-if="v.comment" class="text-xs text-slate-600">{{ v.comment }}</p>
                  </div>
                </li>
              </ul>
            </template>
            <p v-else class="text-sm text-slate-600">Nothing submitted for {{ c.label }} yet.</p>
          </div>
        </li>
      </ul>
    </section>

    <AppModal :show="!!active" :title="active ? `Progress report — ${active.cycle.label}` : ''" @close="active = null">
      <div v-if="active" class="space-y-5">
        <div v-if="preview">
          <p class="text-xs font-medium text-slate-500 mb-2">Added automatically from your diary and milestones</p>
          <div class="overflow-x-auto rounded-lg ring-1 ring-slate-200/70">
            <table class="w-full text-left">
              <thead>
                <tr class="text-xs font-semibold text-slate-500 uppercase tracking-wide">
                  <th class="px-3 py-2">Target</th>
                  <th class="px-3 py-2 text-right">Entries</th>
                  <th class="px-3 py-2 text-right">Done this cycle</th>
                  <th class="px-3 py-2 text-right">Overdue</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 text-sm">
                <tr v-for="i in preview.items" :key="i.kind + i.id">
                  <td class="px-3 py-2 text-slate-800">{{ i.label }}</td>
                  <td class="px-3 py-2 text-right tabular-nums text-slate-700">{{ i.entries }}</td>
                  <td class="px-3 py-2 text-right tabular-nums text-slate-700">{{ i.milestones_done_in_cycle }}</td>
                  <td class="px-3 py-2 text-right tabular-nums" :class="i.milestones_overdue ? 'text-danger-600 font-medium' : 'text-slate-700'">{{ i.milestones_overdue }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <AppTextarea
          v-model="narrative"
          label="What did you accomplish, and what is getting in the way?"
          :rows="5"
          required
          placeholder="A few sentences is enough."
          :error="errors.narrative || errors.cycle_key"
        />
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="active = null">Cancel</AppButton>
        <AppButton :loading="busy" :disabled="busy || narrative.trim().length < 10" @click="submit">Submit report</AppButton>
      </template>
    </AppModal>
  </div>
</template>
