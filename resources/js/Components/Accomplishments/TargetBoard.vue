<script setup>
/**
 * TargetBoard — "By target" view of My Accomplishments: each open IPCR V2 item with its milestones (planned, dated
 * deliverables) and what has been logged against it. Milestone changes go to IPCRV2\MilestoneController; logging an
 * entry is delegated to the page via the `log-entry` event so the existing entry form is reused.
 */
import { computed, ref } from "vue"
import { router } from "@inertiajs/vue3"
import AppInput from "@/Components/AppInput.vue"
import AppButton from "@/Components/AppButton.vue"
import EmptyState from "@/Components/EmptyState.vue"
import { confirmDelete } from "@/Composables/useConfirm.js"
import { CheckCircleIcon, PlusIcon, TrashIcon, ClipboardDocumentListIcon } from "@heroicons/vue/24/outline"
import { CheckCircleIcon as CheckCircleSolid } from "@heroicons/vue/24/solid"

const props = defineProps({ targets: { type: Array, default: () => [] } })
const emit = defineEmits(["log-entry"])

const sections = computed(() => [
  { title: "Core functions", items: props.targets.filter((t) => t.kind === "core") },
  { title: "Support functions", items: props.targets.filter((t) => t.kind === "support") },
].filter((s) => s.items.length))

const STATUS = {
  not_started: "Not started",
  in_progress: "In progress",
  blocked: "Blocked",
  done: "Done",
}

const fmtDate = (d) =>
  d ? new Date(d + "T00:00:00").toLocaleDateString("en-PH", { month: "short", day: "numeric", year: "numeric" }) : "No date"

const doneCount = (t) => t.milestones.filter((m) => m.status === "done").length
const pct = (t) => (t.milestones.length ? Math.round((doneCount(t) / t.milestones.length) * 100) : 0)

// ── Add milestone (one inline form at a time) ───────────────────────────────
const addingKey = ref(null)
const draft = ref({ title: "", due_date: "", quantity: "" })
const errors = ref({})
const busy = ref(false)

function startAdd(t) {
  addingKey.value = t.key
  draft.value = { title: "", due_date: "", quantity: "" }
  errors.value = {}
}

function saveMilestone(t) {
  busy.value = true
  router.post(
    route("ipcr-v2-milestones.store"),
    {
      item_type: t.kind,
      item_id: t.id,
      title: draft.value.title,
      due_date: draft.value.due_date,
      quantity: draft.value.quantity === "" ? null : Number(draft.value.quantity),
    },
    {
      preserveScroll: true,
      onSuccess: () => (addingKey.value = null),
      onError: (e) => (errors.value = e),
      onFinish: () => (busy.value = false),
    },
  )
}

function setStatus(m, status) {
  router.put(route("ipcr-v2-milestones.update", m.id), { status }, { preserveScroll: true })
}

function toggleDone(m) {
  setStatus(m, m.status === "done" ? "not_started" : "done")
}

async function remove(m) {
  if (await confirmDelete("Entries logged against this milestone are kept, just no longer tied to it.")) {
    router.delete(route("ipcr-v2-milestones.destroy", m.id), { preserveScroll: true })
  }
}
</script>

<template>
  <EmptyState
    v-if="!targets.length"
    :icon="ClipboardDocumentListIcon"
    title="No open IPCR targets"
    subtitle="Targets appear here once your IPCR for the current period has been created."
  />

  <div v-else class="space-y-7">
    <section v-for="sec in sections" :key="sec.title">
      <h2 class="font-heading text-sm font-semibold text-indigo-900 mb-2.5">{{ sec.title }}</h2>

      <div class="space-y-3">
        <article v-for="t in sec.items" :key="t.key" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <header class="px-5 pt-4 pb-3">
            <div class="flex items-start justify-between gap-4">
              <div class="min-w-0">
                <h3 class="text-sm font-semibold text-indigo-900">{{ t.label }}</h3>
                <p v-if="t.success_indicator" class="mt-1 text-xs text-slate-600 leading-relaxed">{{ t.success_indicator }}</p>
              </div>
              <span v-if="t.weight_percent" class="shrink-0 text-xs font-medium text-slate-600 tabular-nums">{{ Number(t.weight_percent) }}%</span>
            </div>
            <p v-if="t.target" class="mt-2 text-xs text-slate-700"><span class="font-medium text-slate-500">Target: </span>{{ t.target }}</p>

            <div class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
              <div v-if="t.milestones.length" class="flex items-center gap-2 min-w-[11rem]">
                <div class="h-1.5 w-28 rounded-full bg-slate-100 overflow-hidden" role="progressbar" :aria-valuenow="pct(t)" aria-valuemin="0" aria-valuemax="100">
                  <div class="h-full rounded-full bg-indigo-600" :style="{ width: pct(t) + '%' }"></div>
                </div>
                <span class="text-xs text-slate-600 tabular-nums">{{ doneCount(t) }} of {{ t.milestones.length }} milestones</span>
              </div>
              <span class="text-xs text-slate-600 tabular-nums">
                {{ t.progress.entries }} {{ t.progress.entries === 1 ? "entry" : "entries" }}<template v-if="t.progress.quantity"> · qty {{ t.progress.quantity }}</template><template v-if="t.progress.last"> · last {{ fmtDate(t.progress.last) }}</template>
              </span>
            </div>
          </header>

          <div v-if="t.notes?.length" class="border-t border-slate-100 bg-indigo-50/40 px-5 py-3">
            <p class="text-xs font-semibold text-indigo-900">Notes from your supervisor</p>
            <ul class="mt-1.5 space-y-1.5">
              <li v-for="n in t.notes" :key="n.id" class="text-sm text-slate-800">
                <span class="block text-xs text-slate-500">{{ fmtDate(n.date) }}<template v-if="n.author"> · {{ n.author }}</template></span>
                <span class="whitespace-pre-line">{{ n.body }}</span>
              </li>
            </ul>
          </div>

          <ul v-if="t.milestones.length" class="border-t border-slate-100 divide-y divide-slate-100">
            <li v-for="m in t.milestones" :key="m.id" class="flex items-center gap-3 px-5 py-2.5">
              <button
                type="button"
                class="shrink-0 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                :aria-label="m.status === 'done' ? 'Mark as not done' : 'Mark as done'"
                @click="toggleDone(m)"
              >
                <CheckCircleSolid v-if="m.status === 'done'" class="h-5 w-5 text-success-600" />
                <CheckCircleIcon v-else class="h-5 w-5 text-slate-300 hover:text-slate-400" />
              </button>
              <div class="min-w-0 flex-1">
                <p class="text-sm" :class="m.status === 'done' ? 'text-slate-500 line-through' : 'text-slate-800'">{{ m.title }}</p>
                <p class="text-xs tabular-nums" :class="m.is_overdue ? 'font-medium text-danger-600' : 'text-slate-500'">
                  {{ m.is_overdue ? "Overdue · " : "Due " }}{{ fmtDate(m.due_date) }}<template v-if="m.quantity"> · {{ m.quantity }} planned</template>
                </p>
              </div>
              <select
                :value="m.status"
                class="hidden sm:block rounded-lg border-0 bg-slate-50 py-1 pl-2 pr-7 text-xs text-slate-700 ring-1 ring-slate-200 focus:ring-2 focus:ring-indigo-500"
                :aria-label="`Status of ${m.title}`"
                @change="setStatus(m, $event.target.value)"
              >
                <option v-for="(label, key) in STATUS" :key="key" :value="key">{{ label }}</option>
              </select>
              <button type="button" class="text-xs font-medium text-indigo-700 hover:underline focus:outline-none focus-visible:underline" @click="emit('log-entry', t.key, m.id)">Log entry</button>
              <button type="button" class="text-slate-400 hover:text-danger-600 focus:outline-none focus-visible:text-danger-600" :aria-label="`Remove ${m.title}`" @click="remove(m)">
                <TrashIcon class="h-4 w-4" />
              </button>
            </li>
          </ul>

          <footer class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-5 py-3">
            <template v-if="addingKey === t.key">
              <form class="grid w-full grid-cols-1 gap-3 sm:grid-cols-[1fr_9.5rem_6rem_auto] sm:items-end" @submit.prevent="saveMilestone(t)">
                <AppInput v-model="draft.title" label="Deliverable" placeholder="e.g. Submit Quarter 2 SIMs" required :error="errors.title" />
                <AppInput v-model="draft.due_date" type="date" label="Due date" required :min="t.period_start" :max="t.period_end" :error="errors.due_date" />
                <AppInput v-model="draft.quantity" type="number" min="0" step="any" label="Quantity" placeholder="Optional" :error="errors.quantity" />
                <div class="flex gap-2">
                  <AppButton type="submit" :disabled="busy || !draft.title || !draft.due_date">Add</AppButton>
                  <AppButton variant="secondary" type="button" @click="addingKey = null">Cancel</AppButton>
                </div>
              </form>
            </template>
            <template v-else>
              <button type="button" class="inline-flex items-center gap-1.5 text-xs font-medium text-indigo-700 hover:underline focus:outline-none focus-visible:underline" @click="startAdd(t)">
                <PlusIcon class="h-3.5 w-3.5" /> Add milestone
              </button>
              <span class="text-slate-300" aria-hidden="true">·</span>
              <button type="button" class="text-xs font-medium text-indigo-700 hover:underline focus:outline-none focus-visible:underline" @click="emit('log-entry', t.key, '')">Log entry</button>
            </template>
          </footer>
        </article>
      </div>
    </section>
  </div>
</template>
