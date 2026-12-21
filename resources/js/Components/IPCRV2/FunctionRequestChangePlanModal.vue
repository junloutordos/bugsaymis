<script setup>
// The approver's decision step for one function request: see the plan(s) and the weight effect, optionally change
// the plan, then approve. A function request is not a signature, so there is no PIN here.
import { computed, ref, watch } from "vue"
import axios from "axios"
import AppModal from "@/Components/AppModal.vue"
import AppButton from "@/Components/AppButton.vue"
import FunctionRequestWeightEffect from "@/Components/IPCRV2/FunctionRequestWeightEffect.vue"
import { planLabel } from "@/Utils/ipcrFunctionRequests.js"

const props = defineProps({
  show: Boolean,
  item: { type: Object, default: null },
  busy: Boolean,
})
const emit = defineEmits(["close", "confirm"])

const changing = ref(false)
const query = ref("")
const results = ref([])
const chosen = ref([])
const searching = ref(false)
let timer = null

const isAdd = computed(() => props.item?.extra?.is_add !== false)

watch(() => [props.show, props.item?.id], () => {
  changing.value = false
  query.value = ""
  results.value = []
  chosen.value = (props.item?.extra?.plans ?? []).map((p) => ({ ...p }))
}, { immediate: true })
watch(query, () => {
  clearTimeout(timer)
  timer = setTimeout(search, 250)
})

async function search() {
  if (!props.item) return
  searching.value = true
  try {
    const { data } = await axios.get(route("function-requests.decision-plans", props.item.id), { params: { q: query.value } })
    results.value = data
  } catch {
    results.value = []
  } finally {
    searching.value = false
  }
}
function startChange() {
  changing.value = true
  search()
}
const available = computed(() => results.value.filter((p) => !chosen.value.some((c) => c.id === p.id)))
const changed = computed(() => {
  const was = (props.item?.extra?.plans ?? []).map((p) => p.id).sort().join(",")
  return chosen.value.map((p) => p.id).sort().join(",") !== was
})

function approve() {
  emit("confirm", changing.value && changed.value ? chosen.value.map((p) => p.id) : null)
}
</script>

<template>
  <AppModal :show="show" :title="isAdd ? 'Approve this function?' : 'Approve this removal?'" :subtitle="item?.summary" size="lg" @close="emit('close')">
    <div v-if="item" class="space-y-4">
      <div v-if="isAdd">
        <h3 class="mb-1 text-sm font-semibold text-slate-800">Success indicator it brings</h3>
        <ul class="space-y-1.5">
          <li v-for="p in chosen" :key="p.id" class="flex items-start justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm text-indigo-900">
            <span class="break-words">{{ planLabel(p) }}</span>
            <button v-if="changing" type="button" class="shrink-0 font-bold text-indigo-500 hover:text-indigo-800" :aria-label="`Remove plan ${p.id}`" @click="chosen = chosen.filter((c) => c.id !== p.id)">×</button>
          </li>
        </ul>
        <button v-if="!changing" type="button" class="mt-2 text-sm font-medium text-indigo-600 hover:underline" @click="startChange">Change plan</button>
        <div v-else class="mt-3">
          <label for="fr-decide-search" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Search plans</label>
          <input id="fr-decide-search" v-model="query" class="app-input w-full" placeholder="e.g. “inventory” or #412" autocomplete="off" />
          <ul class="mt-2 max-h-40 overflow-y-auto rounded-lg border border-slate-200 bg-white text-sm" role="listbox" aria-label="Matching plans">
            <li v-if="searching" class="px-3 py-2 text-slate-400">Searching…</li>
            <li v-else-if="!available.length" class="px-3 py-2 text-slate-400">No matching plans.</li>
            <li v-for="p in available" :key="p.id" role="option"><button type="button" class="block w-full px-3 py-2 text-left text-slate-700 hover:bg-indigo-50" @click="chosen.push(p)">{{ planLabel(p) }}</button></li>
          </ul>
          <p v-if="!chosen.length" class="mt-2 text-xs font-medium text-danger-700" role="alert">Keep at least one plan, or the function cannot be added.</p>
        </div>
      </div>

      <FunctionRequestWeightEffect v-if="item.extra?.preview" :preview="item.extra.preview" :is-add="isAdd" />
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton :disabled="busy || (isAdd && changing && !chosen.length)" @click="approve">Approve</AppButton>
    </template>
  </AppModal>
</template>
