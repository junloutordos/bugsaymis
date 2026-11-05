<script setup>
/**
 * MonitoringWorkspace — where the immediate supervisor keeps notes and logs coaching/monitoring sessions about an
 * employee. Notes are private to their author unless shared. Shown only when the viewer may act as the rater.
 */
import { computed, ref } from "vue"
import { router } from "@inertiajs/vue3"
import AppCard from "@/Components/AppCard.vue"
import AppButton from "@/Components/AppButton.vue"
import AppSelect from "@/Components/AppSelect.vue"
import AppInput from "@/Components/AppInput.vue"
import AppTextarea from "@/Components/AppTextarea.vue"
import { confirmDelete } from "@/Composables/useConfirm.js"
import { PlusIcon, TrashIcon } from "@heroicons/vue/24/outline"

const props = defineProps({
  recordId: { type: Number, required: true },
  trail: { type: Object, required: true },
  canEdit: { type: Boolean, default: true },
})

const today = () => new Date().toISOString().slice(0, 10)
const fmtDate = (d) =>
  d ? new Date(d + "T00:00:00").toLocaleDateString("en-PH", { month: "short", day: "numeric", year: "numeric" }) : ""

const labelOfKey = computed(() => Object.fromEntries(props.trail.items.map((i) => [i.key, i.label])))
const notes = computed(() => [...props.trail.general.observations, ...props.trail.items.flatMap((i) => i.observations)].sort((a, b) => b.date.localeCompare(a.date) || b.id - a.id))
const sessions = computed(() => [...props.trail.general.coaching, ...props.trail.items.flatMap((i) => i.coaching)].sort((a, b) => (b.date ?? "").localeCompare(a.date ?? "") || b.id - a.id))

const mode = ref(null) // null | note | session
const busy = ref(false)
const errors = ref({})
const note = ref({ item_key: "", observed_on: today(), body: "", shared_with_ratee: false })
const session = ref({ item_key: "", activity_type: "coaching", mechanism: "one_on_one", meeting_date: today(), remarks: "" })

const open = (m) => {
  mode.value = mode.value === m ? null : m
  errors.value = {}
}

const done = { preserveScroll: true }

function saveNote() {
  busy.value = true
  router.post(route("ipcr-v2-observations.store", props.recordId), { ...note.value, item_key: note.value.item_key || null }, {
    ...done,
    onSuccess: () => { mode.value = null; note.value = { item_key: "", observed_on: today(), body: "", shared_with_ratee: false } },
    onError: (e) => (errors.value = e),
    onFinish: () => (busy.value = false),
  })
}

function saveSession() {
  busy.value = true
  router.post(route("ipcr-v2-monitoring.coaching.store", props.recordId), { ...session.value, item_key: session.value.item_key || null, remarks: session.value.remarks || null }, {
    ...done,
    onSuccess: () => { mode.value = null; session.value = { item_key: "", activity_type: "coaching", mechanism: "one_on_one", meeting_date: today(), remarks: "" } },
    onError: (e) => (errors.value = e),
    onFinish: () => (busy.value = false),
  })
}

async function removeNote(n) {
  if (await confirmDelete("This note will be permanently removed.")) router.delete(route("ipcr-v2-observations.destroy", n.id), done)
}
async function removeSession(c) {
  if (await confirmDelete("This session will be permanently removed.")) router.delete(route("ipcr-v2-monitoring.coaching.destroy", [props.recordId, c.id]), done)
}
const sessionLabel = (c) => `${c.activity_type === "coaching" ? "Coaching" : "Monitoring"} · ${c.mechanism === "one_on_one" ? "one-on-one" : "group"}`
</script>

<template>
  <AppCard title="Notes and coaching" :subtitle="canEdit ? 'Your record of how this employee is doing. Notes stay private unless you share them.' : 'Notes shared with the employee, and coaching sessions.'">
    <template #header>
      <div v-if="canEdit" class="flex gap-2">
        <AppButton size="sm" :variant="mode === 'note' ? 'primary' : 'secondary'" @click="open('note')"><PlusIcon class="h-4 w-4" /> Note</AppButton>
        <AppButton size="sm" :variant="mode === 'session' ? 'primary' : 'secondary'" @click="open('session')"><PlusIcon class="h-4 w-4" /> Coaching session</AppButton>
      </div>
    </template>

    <form v-if="canEdit && mode === 'note'" class="mb-5 space-y-4 rounded-lg bg-slate-50/70 p-4 ring-1 ring-slate-200/70" @submit.prevent="saveNote">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <AppSelect v-model="note.item_key" label="About" placeholder="The employee in general" :error="errors.item_key">
          <option v-for="i in trail.items" :key="i.key" :value="i.key">{{ i.label }}</option>
        </AppSelect>
        <AppInput v-model="note.observed_on" type="date" label="Date" required :error="errors.observed_on" />
      </div>
      <AppTextarea v-model="note.body" label="Observation" :rows="3" required placeholder="What you saw, and when." :error="errors.body" />
      <label class="flex items-center gap-2 text-sm text-slate-700">
        <input v-model="note.shared_with_ratee" type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        Share this note with the employee
      </label>
      <div class="flex gap-2">
        <AppButton type="submit" :loading="busy" :disabled="busy || !note.body.trim()">Save note</AppButton>
        <AppButton variant="secondary" type="button" @click="mode = null">Cancel</AppButton>
      </div>
    </form>

    <form v-if="canEdit && mode === 'session'" class="mb-5 space-y-4 rounded-lg bg-slate-50/70 p-4 ring-1 ring-slate-200/70" @submit.prevent="saveSession">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <AppSelect v-model="session.activity_type" label="Type" :show-blank="false">
          <option value="coaching">Coaching</option>
          <option value="monitoring">Monitoring</option>
        </AppSelect>
        <AppSelect v-model="session.mechanism" label="Mechanism" :show-blank="false">
          <option value="one_on_one">One-on-one</option>
          <option value="group">Group</option>
        </AppSelect>
        <AppSelect v-model="session.item_key" label="About" placeholder="The employee in general" :error="errors.item_key">
          <option v-for="i in trail.items" :key="i.key" :value="i.key">{{ i.label }}</option>
        </AppSelect>
        <AppInput v-model="session.meeting_date" type="date" label="Date" required :error="errors.meeting_date" />
      </div>
      <AppTextarea v-model="session.remarks" label="What was discussed" :rows="3" :error="errors.remarks" />
      <div class="flex gap-2">
        <AppButton type="submit" :loading="busy" :disabled="busy">Log session</AppButton>
        <AppButton variant="secondary" type="button" @click="mode = null">Cancel</AppButton>
      </div>
    </form>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <div>
        <h3 class="text-xs font-semibold text-slate-500 mb-2">Notes</h3>
        <p v-if="!notes.length" class="text-sm text-slate-500">No notes yet.</p>
        <ul v-else class="space-y-3">
          <li v-for="n in notes" :key="n.id" class="flex items-start gap-3">
            <div class="min-w-0 flex-1">
              <p class="text-xs text-slate-500">
                {{ fmtDate(n.date) }}<template v-if="n.item_key"> · {{ labelOfKey[n.item_key] }}</template>
                <span v-if="n.mine" class="ml-1">· {{ n.shared ? "shared with employee" : "private" }}</span>
                <span v-else-if="n.author" class="ml-1">· {{ n.author }}</span>
              </p>
              <p class="text-sm text-slate-800 whitespace-pre-line">{{ n.body }}</p>
            </div>
            <button v-if="n.mine" type="button" class="mt-0.5 text-slate-400 hover:text-danger-600 focus:outline-none focus-visible:text-danger-600" aria-label="Remove note" @click="removeNote(n)"><TrashIcon class="h-4 w-4" /></button>
          </li>
        </ul>
      </div>

      <div>
        <h3 class="text-xs font-semibold text-slate-500 mb-2">Coaching and monitoring sessions</h3>
        <p v-if="!sessions.length" class="text-sm text-slate-500">No sessions logged.</p>
        <ul v-else class="space-y-3">
          <li v-for="c in sessions" :key="c.id" class="flex items-start gap-3">
            <div class="min-w-0 flex-1">
              <p class="text-xs text-slate-500">{{ fmtDate(c.date) }} · {{ sessionLabel(c) }}<template v-if="c.item_key"> · {{ labelOfKey[c.item_key] }}</template></p>
              <p v-if="c.remarks" class="text-sm text-slate-800 whitespace-pre-line">{{ c.remarks }}</p>
            </div>
            <button v-if="canEdit" type="button" class="mt-0.5 text-slate-400 hover:text-danger-600 focus:outline-none focus-visible:text-danger-600" aria-label="Remove session" @click="removeSession(c)"><TrashIcon class="h-4 w-4" /></button>
          </li>
        </ul>
      </div>
    </div>
  </AppCard>
</template>
