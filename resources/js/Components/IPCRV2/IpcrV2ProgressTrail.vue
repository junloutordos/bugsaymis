<script setup>
/**
 * IpcrV2ProgressTrail — read-only "what happened during the period" digest for the rating screens. One row per
 * target: milestones, logged entries, the supervisor's latest flag, notes the viewer may see, and linked coaching.
 */
import { computed } from "vue"
import AppCard from "@/Components/AppCard.vue"
import ExternalActivityLines from "@/Components/IPCRV2/ExternalActivityLines.vue"

const props = defineProps({ trail: { type: Object, default: null } })

const FLAG = {
  on_track: { label: "On track", pill: "bg-success-50 text-success-700" },
  at_risk:  { label: "At risk",  pill: "bg-warning-50 text-warning-700" },
  behind:   { label: "Behind",   pill: "bg-danger-50 text-danger-600" },
}

const fmtDate = (d) =>
  d ? new Date(d + "T00:00:00").toLocaleDateString("en-PH", { month: "short", day: "numeric", year: "numeric" }) : ""

const hasContent = computed(() => !!props.trail && (props.trail.items.length > 0))
const general = computed(() => props.trail?.general ?? { observations: [], coaching: [] })
const hasGeneral = computed(() => general.value.observations.length || general.value.coaching.length)
const sessionLabel = (c) => `${c.activity_type === "coaching" ? "Coaching" : "Monitoring"} · ${c.mechanism === "one_on_one" ? "one-on-one" : "group"}`
</script>

<template>
  <AppCard v-if="hasContent" class="mt-6" title="Progress during the period" subtitle="Milestones, logged work, supervisor flags, notes and coaching — the basis for the rating.">
    <ul class="divide-y divide-slate-100 -my-2">
      <li v-for="i in trail.items" :key="i.key" class="py-3.5">
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
          <p class="min-w-0 text-sm font-semibold text-indigo-900">{{ i.label }}</p>
          <span v-if="i.flag" class="inline-flex shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium" :class="FLAG[i.flag.flag].pill">
            {{ FLAG[i.flag.flag].label }}
          </span>
        </div>
        <p class="mt-1 text-xs text-slate-600 tabular-nums">
          <template v-if="i.milestones.total">{{ i.milestones.done }} of {{ i.milestones.total }} milestones<template v-if="i.milestones.overdue"> (<span class="text-danger-600">{{ i.milestones.overdue }} overdue</span>)</template> · </template>
          {{ i.entries.count }} {{ i.entries.count === 1 ? "entry" : "entries" }}<template v-if="i.entries.quantity"> · qty {{ i.entries.quantity }}</template><template v-if="i.entries.last"> · last {{ fmtDate(i.entries.last) }}</template>
        </p>
        <ExternalActivityLines :item="i" />
        <p v-if="i.flag?.comment" class="mt-1 text-xs text-slate-600"><span class="font-medium text-slate-500">Flag note: </span>{{ i.flag.comment }}</p>

        <ul v-if="i.observations.length || i.coaching.length" class="mt-2 space-y-1.5">
          <li v-for="o in i.observations" :key="'o' + o.id" class="text-xs text-slate-700">
            <span class="font-medium text-slate-500">{{ fmtDate(o.date) }} · Note</span>
            <span v-if="o.mine" class="ml-1.5 text-slate-500">({{ o.shared ? "shared with employee" : "private to you" }})</span>
            <span class="block text-sm text-slate-800 whitespace-pre-line">{{ o.body }}</span>
          </li>
          <li v-for="c in i.coaching" :key="'c' + c.id" class="text-xs text-slate-700">
            <span class="font-medium text-slate-500">{{ fmtDate(c.date) }} · {{ sessionLabel(c) }}</span>
            <span v-if="c.remarks" class="block text-sm text-slate-800 whitespace-pre-line">{{ c.remarks }}</span>
          </li>
        </ul>
      </li>
    </ul>

    <div v-if="hasGeneral" class="mt-4 border-t border-slate-100 pt-3">
      <p class="text-xs font-semibold text-slate-500 mb-1.5">Not tied to a single target</p>
      <ul class="space-y-1.5">
        <li v-for="o in general.observations" :key="'go' + o.id" class="text-xs text-slate-700">
          <span class="font-medium text-slate-500">{{ fmtDate(o.date) }} · Note</span>
          <span v-if="o.mine" class="ml-1.5 text-slate-500">({{ o.shared ? "shared with employee" : "private to you" }})</span>
          <span class="block text-sm text-slate-800 whitespace-pre-line">{{ o.body }}</span>
        </li>
        <li v-for="c in general.coaching" :key="'gc' + c.id" class="text-xs text-slate-700">
          <span class="font-medium text-slate-500">{{ fmtDate(c.date) }} · {{ sessionLabel(c) }}</span>
          <span v-if="c.remarks" class="block text-sm text-slate-800 whitespace-pre-line">{{ c.remarks }}</span>
        </li>
      </ul>
    </div>
  </AppCard>
</template>
