<script setup>
/**
 * MonitoringReports — the rater's side of progress reports: read each submitted report with its automatic snapshot,
 * and (immediate supervisor / OCD / Administrator only) answer with a flag per target and an overall response.
 * Everyone else with access sees the same content read-only.
 */
import { ref } from "vue"
import { router } from "@inertiajs/vue3"
import AppButton from "@/Components/AppButton.vue"
import { ChevronDownIcon } from "@heroicons/vue/24/outline"

const props = defineProps({
  cycles: { type: Array, default: () => [] },
  canReview: Boolean,
})

const STATE = {
  open:         { label: "Open",             pill: "bg-slate-100 text-slate-600" },
  due:          { label: "Due",              pill: "bg-warning-50 text-warning-700" },
  overdue:      { label: "Not submitted",    pill: "bg-danger-50 text-danger-600" },
  submitted:    { label: "Awaiting review",  pill: "bg-indigo-50 text-indigo-700" },
  reviewed:     { label: "Reviewed",         pill: "bg-success-50 text-success-700" },
  needs_action: { label: "Action requested", pill: "bg-warning-50 text-warning-700" },
}
const FLAGS = [
  { k: "on_track", l: "On track", on: "bg-success-50 text-success-700 ring-success-600/40" },
  { k: "at_risk",  l: "At risk",  on: "bg-warning-50 text-warning-700 ring-warning-500/50" },
  { k: "behind",   l: "Behind",   on: "bg-danger-50 text-danger-600 ring-danger-600/40" },
]
const FLAG_PILL = Object.fromEntries(FLAGS.map((f) => [f.k, f]))

const fmtDate = (d) =>
  d ? new Date(d.slice(0, 10) + "T00:00:00").toLocaleDateString("en-PH", { month: "short", day: "numeric", year: "numeric" }) : ""

const open = ref({ [props.cycles.find((c) => c.report)?.key]: true })
const toggle = (k) => (open.value = { ...open.value, [k]: !open.value[k] })

// per-report draft: { flags: { "core:1": { flag, comment } }, comment }
const drafts = ref({})
const draftOf = (c) => {
  if (!drafts.value[c.key]) {
    const flags = {}
    ;(c.report.reviews ?? []).forEach((v) => (flags[v.item_key] = { flag: v.flag, comment: v.comment ?? "" }))
    drafts.value[c.key] = { flags, comment: c.report.reviewer_comment ?? "" }
  }
  return drafts.value[c.key]
}
const setFlag = (c, itemKey, flag) => {
  const d = draftOf(c)
  d.flags[itemKey] = { flag, comment: d.flags[itemKey]?.comment ?? "" }
}
const flagOf = (c, itemKey) => draftOf(c).flags[itemKey]
const readOnlyFlag = (c, itemKey) => (c.report.reviews ?? []).find((v) => v.item_key === itemKey)

const errors = ref({})
const busy = ref(false)

function send(c, action) {
  const d = draftOf(c)
  const flags = Object.entries(d.flags)
    .filter(([, v]) => v.flag)
    .map(([key, v]) => ({ item_type: key.split(":")[0], item_id: Number(key.split(":")[1]), flag: v.flag, comment: v.comment || null }))
  busy.value = true
  router.post(
    route("ipcr-v2-progress.review", c.report.id),
    { action, comment: d.comment || null, flags },
    { preserveScroll: true, onError: (e) => (errors.value = e), onSuccess: () => (errors.value = {}), onFinish: () => (busy.value = false) },
  )
}
</script>

<template>
  <section v-if="cycles.length">
    <h2 class="font-heading text-sm font-semibold text-indigo-900 mb-2.5">Progress reports</h2>
    <ul class="divide-y divide-slate-100 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <li v-for="c in cycles" :key="c.key">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3.5">
          <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-left focus:outline-none focus-visible:underline" :disabled="!c.report" :aria-expanded="!!open[c.key]" @click="c.report && toggle(c.key)">
            <ChevronDownIcon class="h-4 w-4 shrink-0 text-slate-400 transition-transform" :class="[open[c.key] ? '' : '-rotate-90', c.report ? '' : 'opacity-0']" />
            <span class="min-w-0">
              <span class="block text-sm font-semibold text-indigo-900">{{ c.label }}</span>
              <span class="block text-xs text-slate-500">
                {{ c.report ? `Submitted ${fmtDate(c.report.submitted_at)}` : `${fmtDate(c.start)} – ${fmtDate(c.end)}` }}
              </span>
            </span>
          </button>
          <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="STATE[c.state].pill">{{ STATE[c.state].label }}</span>
        </div>

        <div v-if="c.report && open[c.key]" class="space-y-4 border-t border-slate-100 bg-slate-50/50 px-5 py-4">
          <div>
            <p class="text-xs font-medium text-slate-500">Employee's report</p>
            <p class="mt-1 text-sm text-slate-800 whitespace-pre-line">{{ c.report.narrative }}</p>
          </div>

          <div class="overflow-x-auto rounded-lg bg-white ring-1 ring-slate-200/70">
            <table v-stack-table class="w-full text-left">
              <thead>
                <tr class="text-xs font-semibold text-slate-500 uppercase tracking-wide">
                  <th class="px-3 py-2">Target</th>
                  <th class="px-3 py-2 text-right">Entries</th>
                  <th class="px-3 py-2 text-right">Milestones done</th>
                  <th class="px-3 py-2 text-right">Overdue</th>
                  <th class="px-3 py-2" data-label="">Supervisor flag</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 text-sm align-top">
                <tr v-for="i in c.report.snapshot?.items ?? []" :key="i.kind + i.id">
                  <td class="px-3 py-2.5 text-slate-800 max-w-xs">{{ i.label }}</td>
                  <td class="px-3 py-2.5 text-right tabular-nums text-slate-700">{{ i.entries }}</td>
                  <td class="px-3 py-2.5 text-right tabular-nums text-slate-700">{{ i.milestones_done_in_cycle }}</td>
                  <td class="px-3 py-2.5 text-right tabular-nums" :class="i.milestones_overdue ? 'text-danger-600 font-medium' : 'text-slate-700'">{{ i.milestones_overdue }}</td>
                  <td class="px-3 py-2.5 sm:min-w-[17rem]"><div class="w-full min-w-0">
                    <span class="mb-1.5 block text-left text-xs font-medium text-slate-500 sm:hidden">Supervisor flag</span>
                    <template v-if="canReview">
                      <div class="flex flex-wrap gap-1.5" role="group" :aria-label="`Flag for ${i.label}`">
                        <button
                          v-for="f in FLAGS" :key="f.k" type="button"
                          class="rounded-full px-2.5 py-1 text-[11px] font-medium ring-1 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                          :class="flagOf(c, i.kind + ':' + i.id)?.flag === f.k ? f.on : 'bg-white text-slate-600 ring-slate-200 hover:ring-slate-300'"
                          :aria-pressed="flagOf(c, i.kind + ':' + i.id)?.flag === f.k"
                          @click="setFlag(c, i.kind + ':' + i.id, f.k)"
                        >{{ f.l }}</button>
                      </div>
                      <input
                        v-if="flagOf(c, i.kind + ':' + i.id)"
                        v-model="draftOf(c).flags[i.kind + ':' + i.id].comment"
                        type="text" maxlength="1000" placeholder="Comment (optional)"
                        class="mt-2 w-full rounded-lg border-0 bg-white px-2.5 py-1.5 text-xs text-slate-800 ring-1 ring-slate-200 focus:ring-2 focus:ring-indigo-500"
                      />
                    </template>
                    <template v-else-if="readOnlyFlag(c, i.kind + ':' + i.id)">
                      <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="FLAG_PILL[readOnlyFlag(c, i.kind + ':' + i.id).flag].on">{{ FLAG_PILL[readOnlyFlag(c, i.kind + ':' + i.id).flag].l }}</span>
                      <p v-if="readOnlyFlag(c, i.kind + ':' + i.id).comment" class="mt-1 text-xs text-slate-600">{{ readOnlyFlag(c, i.kind + ':' + i.id).comment }}</p>
                    </template>
                    <span v-else class="text-xs text-slate-400">—</span>
                  </div></td>
                </tr>
              </tbody>
            </table>
          </div>

          <template v-if="canReview">
            <div>
              <label :for="`rc-${c.key}`" class="block text-xs font-medium text-slate-600 mb-1.5">Your response to the employee</label>
              <textarea
                :id="`rc-${c.key}`" v-model="draftOf(c).comment" rows="3" maxlength="2000"
                class="w-full rounded-lg border-0 bg-white px-3 py-2 text-sm text-slate-800 ring-1 ring-slate-200 focus:ring-2 focus:ring-indigo-500"
                placeholder="Optional when acknowledging; required when asking for action."
              ></textarea>
              <p v-if="errors.comment || errors.flags" class="mt-1 text-xs text-danger-600">{{ errors.comment || errors.flags }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
              <AppButton :loading="busy" :disabled="busy" @click="send(c, 'acknowledge')">{{ c.state === "reviewed" ? "Update review" : "Acknowledge" }}</AppButton>
              <AppButton variant="secondary" :disabled="busy" @click="send(c, 'request_action')">Request action</AppButton>
            </div>
          </template>
          <p v-else-if="c.report.reviewer_comment" class="text-sm text-slate-700"><span class="font-medium text-slate-500">Supervisor's response: </span>{{ c.report.reviewer_comment }}</p>
        </div>
      </li>
    </ul>
  </section>
</template>
