<script setup>
import { ref } from "vue"
import { PaperClipIcon, ClipboardDocumentListIcon } from "@heroicons/vue/24/outline"
import AppBadge from "@/Components/AppBadge.vue"

defineProps({
  entries: { type: Array, default: () => [] },
  compact: { type: Boolean, default: false },
})

const expanded = ref({})
const LONG = 140

function fmtDate(d) {
  if (!d) return "—"
  const dt = new Date(d + "T00:00:00")
  if (isNaN(dt)) return d
  return dt.toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" })
}

function toggle(id) {
  expanded.value = { ...expanded.value, [id]: !expanded.value[id] }
}
</script>

<template>
  <div v-if="entries && entries.length" class="rounded-xl border border-slate-200 bg-slate-50/60" :class="compact ? 'p-2' : 'p-3'">
    <div class="flex items-center gap-1.5 mb-2">
      <ClipboardDocumentListIcon class="h-4 w-4 text-indigo-600" />
      <h5 class="text-xs font-semibold text-slate-600 uppercase tracking-wide">Evidence from My Accomplishments ({{ entries.length }})</h5>
    </div>
    <ul class="space-y-2">
      <li v-for="e in entries" :key="e.id" class="rounded-lg bg-white border border-slate-100 px-3 py-2" @click.stop>
        <div class="flex flex-wrap items-center gap-2">
          <span class="text-xs font-medium text-slate-500">{{ fmtDate(e.date) }}</span>
          <AppBadge v-if="e.pulled" color="green">In IPCR</AppBadge>
          <AppBadge v-if="e.committee" color="purple">Committee: {{ e.committee }}</AppBadge>
          <AppBadge v-if="e.quantity" color="indigo">Qty {{ e.quantity }}</AppBadge>
          <AppBadge v-if="e.milestone" color="slate">{{ e.milestone }}</AppBadge>
        </div>
        <p
          class="text-sm text-slate-700 mt-1 whitespace-pre-line break-words"
          :class="expanded[e.id] ? '' : 'line-clamp-2'"
        >{{ e.description }}</p>
        <button
          v-if="(e.description ?? '').length > LONG"
          type="button"
          class="text-xs text-indigo-600 hover:underline mt-0.5"
          @click.stop="toggle(e.id)"
        >{{ expanded[e.id] ? "less" : "more" }}</button>
        <div v-if="e.proofs && e.proofs.length" class="flex flex-wrap gap-1.5 mt-1.5">
          <a
            v-for="(p, i) in e.proofs"
            :key="i"
            :href="p.url"
            target="_blank"
            rel="noopener"
            class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100 max-w-[14rem]"
            @click.stop
          >
            <PaperClipIcon class="h-3 w-3 shrink-0" />
            <span class="truncate">{{ p.name }}</span>
          </a>
        </div>
      </li>
    </ul>
  </div>
</template>
