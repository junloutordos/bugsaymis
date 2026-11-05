<script setup>
import { computed } from "vue"
import { Head, Link } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppCard from "@/Components/AppCard.vue"
import IpcrV2EvidenceList from "@/Components/IPCRV2/IpcrV2EvidenceList.vue"
import IpcrV2StatusTimeline from "@/Components/IPCRV2/IpcrV2StatusTimeline.vue"
import MonitoringReports from "@/Components/IPCRV2/MonitoringReports.vue"
import MonitoringWorkspace from "@/Components/IPCRV2/MonitoringWorkspace.vue"
import ExternalActivityLines from "@/Components/IPCRV2/ExternalActivityLines.vue"
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import { ArrowLeftIcon } from "@heroicons/vue/24/outline"

const props = defineProps({
  ipcr: Object,
  evidence: { type: Object, default: () => ({ core: {}, support: {} }) },
  progress: { type: Object, default: null },
  cycles: { type: Array, default: () => [] },
  canReview: Boolean,
  trail: { type: Object, default: null },
})

const FLAG = {
  on_track: { label: "On track", pill: "bg-success-50 text-success-700" },
  at_risk:  { label: "At risk",  pill: "bg-warning-50 text-warning-700" },
  behind:   { label: "Behind",   pill: "bg-danger-50 text-danger-600" },
}
const trailItem = (kind, id) => props.trail?.items.find((i) => i.key === `${kind}:${id}`) ?? null
const flagFor = (kind, id) => props.trail?.items.find((i) => i.key === `${kind}:${id}`)?.flag ?? null

const fmtDate = (d) =>
  d ? new Date(d).toLocaleDateString("en-PH", { year: "numeric", month: "long", day: "numeric" }) : "—"

const ago = (days) => {
  if (days === null || days === undefined) return "None yet"
  if (days === 0) return "Today"
  if (days === 1) return "Yesterday"
  return days < 60 ? `${days} days ago` : `${Math.round(days / 30)} months ago`
}

const stats = computed(() => {
  const p = props.progress
  if (!p) return []
  return [
    { label: "Targets with activity", value: `${p.items_with_entries} of ${p.items}` },
    { label: "Milestones done", value: p.milestones_total ? `${p.milestones_done} of ${p.milestones_total}` : "None set" },
    { label: "Entries logged", value: p.entries },
    { label: "Last entry", value: ago(p.days_since_entry) },
    { label: "Untagged diary entries", value: p.unlinked_entries },
    { label: "Coaching sessions", value: p.coaching_count },
  ]
})

const attentionLabel = { high: "Needs attention", watch: "Keep an eye on", ok: "On track" }
const attentionPill = {
  high: "bg-danger-50 text-danger-600",
  watch: "bg-warning-50 text-warning-700",
  ok: "bg-success-50 text-success-700",
}

const sections = computed(() => [
  { key: "core", title: "Core functions", items: props.ipcr.core_items ?? props.ipcr.coreItems ?? [] },
  { key: "support", title: "Support functions", items: props.ipcr.support_items ?? props.ipcr.supportItems ?? [] },
])
</script>

<template>
  <Head :title="`Progress — ${ipcr.user?.formatted_name}`" />
  <AdminLayout title="Progress Monitoring">
    <Link
      :href="route('ipcr-v2-monitoring.index', { period_id: ipcr.rating_period_id })"
      class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-600 hover:text-indigo-700 mb-3 focus:outline-none focus-visible:underline"
    >
      <ArrowLeftIcon class="h-3.5 w-3.5" /> Progress Monitoring
    </Link>

    <AppPageHeader :title="ipcr.user?.formatted_name" :subtitle="[ipcr.user?.position, ipcr.period?.label].filter(Boolean).join(' · ')">
      <template #actions>
        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium" :class="ipcrStatusClass(ipcr.status)">{{ ipcr.status }}</span>
        <span v-if="progress" class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium" :class="attentionPill[progress.attention]">{{ attentionLabel[progress.attention] }}</span>
      </template>
    </AppPageHeader>

    <!-- Snapshot -->
    <div v-if="progress" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70 mb-5">
      <dl class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 divide-x divide-y md:divide-y-0 divide-slate-100">
        <div v-for="s in stats" :key="s.label" class="px-5 py-4">
          <dt class="text-xs font-medium text-slate-600">{{ s.label }}</dt>
          <dd class="mt-1 font-heading text-xl font-semibold text-indigo-900 tabular-nums">{{ s.value }}</dd>
        </div>
      </dl>
      <ul v-if="progress.reasons.length" class="border-t border-slate-100 px-5 py-3 space-y-1">
        <li v-for="reason in progress.reasons" :key="reason" class="flex items-start gap-2 text-sm text-slate-700">
          <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full" :class="progress.attention === 'high' ? 'bg-danger-600' : 'bg-warning-500'" aria-hidden="true"></span>
          {{ reason }}
        </li>
      </ul>
    </div>

    <!-- Targets and the evidence logged against each -->
    <div class="space-y-6">
      <MonitoringReports :cycles="cycles" :can-review="canReview" />
      <MonitoringWorkspace v-if="trail" :record-id="ipcr.id" :trail="trail" :can-edit="canReview" />

      <section v-for="sec in sections" :key="sec.key">
        <h2 class="font-heading text-sm font-semibold text-indigo-900 mb-2.5">{{ sec.title }}</h2>
        <div v-if="!sec.items.length" class="rounded-xl bg-white px-5 py-6 text-sm text-slate-500 shadow-sm ring-1 ring-slate-200/70">No items.</div>
        <div v-else class="space-y-3">
          <article v-for="item in sec.items" :key="item.id" class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <div class="flex items-start justify-between gap-4">
              <div class="min-w-0">
                <h3 class="text-sm font-semibold text-indigo-900">{{ item.label }}</h3>
                <p v-if="item.success_indicator" class="mt-1 text-xs text-slate-600 leading-relaxed">{{ item.success_indicator }}</p>
              </div>
              <div class="flex shrink-0 items-center gap-2">
                <span v-if="flagFor(sec.key, item.id)" class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium" :class="FLAG[flagFor(sec.key, item.id).flag].pill">{{ FLAG[flagFor(sec.key, item.id).flag].label }}</span>
                <span v-if="item.weight_percent" class="text-xs font-medium text-slate-600 tabular-nums">{{ Number(item.weight_percent) }}%</span>
              </div>
            </div>

            <ExternalActivityLines v-if="trailItem(sec.key, item.id)" :item="trailItem(sec.key, item.id)" class="mt-2" />

            <dl v-if="item.target" class="mt-3 text-xs">
              <dt class="font-medium text-slate-500">Target</dt>
              <dd class="mt-0.5 text-slate-700 whitespace-pre-line">{{ item.target }}</dd>
            </dl>

            <ul v-if="item.milestones?.length" class="mt-3 divide-y divide-slate-100 rounded-lg ring-1 ring-slate-200/70">
              <li v-for="m in item.milestones" :key="m.id" class="flex items-center justify-between gap-3 px-3 py-2">
                <div class="min-w-0">
                  <p class="text-sm" :class="m.status === 'done' ? 'text-slate-500 line-through' : 'text-slate-800'">{{ m.title }}</p>
                  <p class="text-xs tabular-nums" :class="m.is_overdue ? 'font-medium text-danger-600' : 'text-slate-500'">
                    {{ m.is_overdue ? "Overdue · " : "Due " }}{{ fmtDate(m.due_date) }}
                  </p>
                </div>
                <span class="shrink-0 text-xs text-slate-600">{{ m.status === "done" ? "Done" : m.status === "in_progress" ? "In progress" : m.status === "blocked" ? "Blocked" : "Not started" }}</span>
              </li>
            </ul>

            <div class="mt-3">
              <IpcrV2EvidenceList v-if="(evidence[sec.key]?.[item.id] ?? []).length" :entries="evidence[sec.key][item.id]" />
              <p v-else class="text-xs text-slate-500">Nothing logged against this target yet.</p>
            </div>
          </article>
        </div>
      </section>

      <IpcrV2StatusTimeline :logs="ipcr.status_logs ?? ipcr.statusLogs ?? []" />
    </div>
  </AdminLayout>
</template>
