<script setup>
// The request form: add a function (type, name, plan(s), reason) or remove one (reason). One modal for both.
import { computed, ref, watch } from "vue"
import { router, usePage } from "@inertiajs/vue3"
import axios from "axios"
import AppModal from "@/Components/AppModal.vue"
import AppButton from "@/Components/AppButton.vue"
import AppTextarea from "@/Components/AppTextarea.vue"
import { useSubmit } from "@/Composables/useSubmit"
import { planLabel } from "@/Utils/ipcrFunctionRequests.js"

const props = defineProps({
  show: Boolean,
  ipcrId: [Number, String],
  mode: { type: String, default: "add" }, // add | remove
  target: { type: Object, default: null }, // remove: { id, label, function_type }
  approverName: { type: String, default: null },
})
const emit = defineEmits(["close"])

const { isSubmitting, submit } = useSubmit()
const page = usePage()
const serverError = computed(() => page.props.errors?.request ?? page.props.errors?.reason ?? page.props.errors?.label ?? null)

const type = ref("support")
const label = ref("")
const reason = ref("")
const query = ref("")
const results = ref([])
const chosen = ref([]) // [{id, success_indicator}]
const searching = ref(false)
const localError = ref(null)
let timer = null

watch(() => props.show, (open) => {
  if (!open) return
  type.value = props.target?.function_type ?? "support"
  label.value = ""
  reason.value = ""
  query.value = ""
  results.value = []
  chosen.value = []
  localError.value = null
  if (props.mode === "add") search()
})

watch(query, () => {
  clearTimeout(timer)
  timer = setTimeout(search, 250)
})

async function search() {
  searching.value = true
  try {
    const { data } = await axios.get(route("employee-ipcr-v2.function-request-plans", props.ipcrId), { params: { q: query.value } })
    results.value = data
  } catch {
    results.value = []
  } finally {
    searching.value = false
  }
}

const available = computed(() => results.value.filter((p) => !chosen.value.some((c) => c.id === p.id)))
function choose(p) { chosen.value.push(p) }
function unchoose(p) { chosen.value = chosen.value.filter((c) => c.id !== p.id) }

function send() {
  localError.value = null
  if (!reason.value.trim()) { localError.value = "Tell your rater why."; return }
  if (props.mode === "add" && !label.value.trim()) { localError.value = "Enter the function name."; return }
  if (props.mode === "add" && !chosen.value.length) { localError.value = "Choose at least one Work Distribution Plan; it brings the success indicator."; return }

  const payload = props.mode === "add"
    ? { action: "add", function_type: type.value, label: label.value, work_distribution_plan_ids: chosen.value.map((c) => c.id), reason: reason.value }
    : { action: "remove", employee_function_id: props.target.id, reason: reason.value }

  submit((opts) => router.post(route("employee-ipcr-v2.function-requests.store", props.ipcrId), payload, opts), {
    preserveScroll: true,
    resetOnSuccess: true,
    onSuccess: () => emit("close"),
  })
}
</script>

<template>
  <AppModal :show="show" :title="mode === 'add' ? 'Request a function' : 'Request removal'" :subtitle="mode === 'remove' ? target?.label : 'Ask your rater to add a function to your IPCR.'" size="lg" @close="emit('close')">
    <div class="space-y-4">
      <template v-if="mode === 'add'">
        <fieldset>
          <legend class="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">Type</legend>
          <div class="flex gap-2">
            <label v-for="t in ['core', 'support']" :key="t" class="cursor-pointer">
              <input v-model="type" type="radio" :value="t" class="peer sr-only" />
              <span class="inline-block rounded-lg border border-slate-200 px-3 py-1.5 text-sm text-slate-600 peer-checked:border-indigo-600 peer-checked:bg-indigo-50 peer-checked:font-semibold peer-checked:text-indigo-700 peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-500">{{ t === "core" ? "Core" : "Support" }}</span>
            </label>
          </div>
        </fieldset>

        <div>
          <label for="fr-label" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Function</label>
          <input id="fr-label" v-model="label" maxlength="255" placeholder="e.g. Inventory and Property Custodianship" class="app-input w-full" />
        </div>

        <div>
          <label for="fr-plan-search" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Work Distribution Plan (brings the success indicator)</label>
          <input id="fr-plan-search" v-model="query" placeholder="Search plans, e.g. “inventory” or #412" class="app-input w-full" autocomplete="off" />
          <ul v-if="chosen.length" class="mt-2 flex flex-wrap gap-1.5">
            <li v-for="p in chosen" :key="p.id" class="inline-flex max-w-full items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2 py-1 text-xs text-indigo-800">
              <span class="truncate">{{ planLabel(p) }}</span>
              <button type="button" class="font-bold text-indigo-500 hover:text-indigo-800" :aria-label="`Remove plan ${p.id}`" @click="unchoose(p)">×</button>
            </li>
          </ul>
          <ul class="mt-2 max-h-44 overflow-y-auto rounded-lg border border-slate-200 bg-white text-sm" role="listbox" aria-label="Matching plans">
            <li v-if="searching" class="px-3 py-2 text-slate-400">Searching…</li>
            <li v-else-if="!available.length" class="px-3 py-2 text-slate-400">No matching plans.</li>
            <li v-for="p in available" :key="p.id" role="option">
              <button type="button" class="block w-full px-3 py-2 text-left text-slate-700 hover:bg-indigo-50" @click="choose(p)">{{ planLabel(p) }}</button>
            </li>
          </ul>
        </div>
      </template>

      <p v-else class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-600">
        A row that already has an accomplishment stays on your IPCR; only an empty row is taken off.
      </p>

      <AppTextarea v-model="reason" :label="mode === 'add' ? 'Why should this be on your IPCR?' : 'Why should this come off your IPCR?'" :rows="3" maxlength="1000" required />

      <div class="rounded-lg border-l-4 border-indigo-600 bg-indigo-50/60 px-3 py-2 text-sm text-slate-600">
        <p class="font-semibold text-indigo-800">What happens next</p>
        <p>{{ approverName ?? "Your rater" }} reviews it. If it is approved, {{ mode === "add" ? "the row appears on your IPCR" : "the row comes off your IPCR" }} and the weights are shared out again. You will be notified either way.</p>
      </div>

      <p v-if="localError || serverError" class="text-sm font-medium text-danger-700" role="alert">{{ localError ?? serverError }}</p>
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton :disabled="isSubmitting" @click="send">Send request</AppButton>
    </template>
  </AppModal>
</template>
