<script setup>
import AppTextarea from "@/Components/AppTextarea.vue"
import AppModal from "@/Components/AppModal.vue"
import AppButton from "@/Components/AppButton.vue"
import IpcrV2EvidenceList from "@/Components/IPCRV2/IpcrV2EvidenceList.vue"
import { PaperClipIcon } from "@heroicons/vue/24/outline"
import IpcrV2FunctionRowAction from "@/Components/IPCRV2/IpcrV2FunctionRowAction.vue"
import { TD } from "@/Composables/useTableClasses.js"
import { router } from "@inertiajs/vue3"
import { computed, ref } from "vue"
import Swal from "sweetalert2"
import { useSubmit } from "@/Composables/useSubmit"
import { groupConsecutiveByFunction } from "@/Composables/ipcrV2FunctionGrouping.js"

const emit = defineEmits(["request-removal"])
const props = defineProps({
  requestMeta: { type: Object, default: null },
  ipcrId: [Number, String],
  items: { type: Array, default: () => [] },
  isOwner: Boolean,
  isMutable: Boolean,
  canRate: { type: Boolean, default: false },
  ipcrStatus: { type: String, default: null },
  evidence: { type: Object, default: () => ({}) },
})

const { submit } = useSubmit()

const rows = computed(() => groupConsecutiveByFunction(props.items))

// Row-rater IPCRs send the columns that are not applicable, and their scores come from the row's rater, not the DC.
const scored = (item, key) => (item.off_columns?.includes(key) ? "N/A" : item[`${key}_rating`] ?? "—")
const by = (item) => (item.off_columns ? "Rater" : "DC")
const selfOff = (item, key) => item?.self_off?.includes(key)
const selfScore = (item, key) => (selfOff(item, key) ? "N/A" : item[`self_${key}_rating`] ?? "—")

const CRITERIA = [
  { key: "student_feedback_rating", label: "Positive feedback from students (30%)" },
  { key: "supervisor_feedback_rating", label: "Positive feedback from immediate supervisor (20%)" },
  { key: "im_development_rating", label: "Instructional materials development (20%)" },
  { key: "timeliness_rating", label: "Timely submission of forms and documents (30%)" },
]

const canOpenModal = computed(() => (props.isOwner && props.isMutable) || props.canRate)

// Mirrors EmployeeIpcrV2Controller::EDITABLE_STATUSES — target can only be set/changed before it's approved.
const TARGET_PHASE_STATUSES = ["New Target", "Returned for Revision"]
const isTargetEditable = computed(() => props.isOwner && props.isMutable && TARGET_PHASE_STATUSES.includes(props.ipcrStatus))
// Accomplishment/ratings only exist once targets have been approved — "For Review" is still pre-approval (awaiting the Division Chief's decision).
const PRE_APPROVAL_STATUSES = ["New Target", "For Review", "Returned for Revision"]
const showAccomplishment = computed(() => !PRE_APPROVAL_STATUSES.includes(props.ipcrStatus))

// ---------- Modal state ----------
const isModalOpen = ref(false)
const activeItem = ref(null)

function openModal(item) {
  if (!canOpenModal.value) return
  activeItem.value = item
  isModalOpen.value = true
}

function closeModal() {
  isModalOpen.value = false
  activeItem.value = null
}

function saveTarget(item) {
  submit((opts) => router.put(route("employee-ipcr-v2.updateCoreItem", [props.ipcrId, item.id]), {
    target: item.target,
  }, {
    ...opts,
    preserveScroll: true,
  }), {
    resetOnSuccess: true,
    onSuccess: () => {
      closeModal()
      Swal.fire({ icon: "success", title: "Target saved.", timer: 1200, showConfirmButton: false })
    },
    onError: (errors) => {
      Swal.fire({ icon: "error", title: "Error", text: Object.values(errors)[0] ?? "Failed to save target." })
    },
  })
}

function saveEmployeeFields(item) {
  submit((opts) => router.put(route("employee-ipcr-v2.updateCoreItem", [props.ipcrId, item.id]), {
    actual_accomplishment: item.actual_accomplishment,
    mov_link: item.mov_link,
  }, opts))
}

function rate(item) {
  submit((opts) => router.put(route("division-chief-ipcr-v2.rateCoreItem", [props.ipcrId, item.id]), {
    student_feedback_rating: item.student_feedback_rating,
    supervisor_feedback_rating: item.supervisor_feedback_rating,
    im_development_rating: item.im_development_rating,
    timeliness_rating: item.timeliness_rating,
    remarks: item.remarks,
  }, opts))
}

function rateWdpRow(item) {
  submit((opts) => router.put(route("division-chief-ipcr-v2.rateCoreItem", [props.ipcrId, item.id]), {
    ...(item.student_eval_row ? {} : { quality_rating: item.quality_rating }),
    efficiency_rating: item.efficiency_rating,
    timeliness_rating: item.timeliness_rating,
    remarks: item.remarks,
  }, opts))
}

function rateSelfWdpRow(item) {
  submit((opts) => router.put(route("employee-ipcr-v2.updateCoreItem", [props.ipcrId, item.id]), {
    self_quality_rating: item.self_quality_rating,
    self_efficiency_rating: item.self_efficiency_rating,
    self_timeliness_rating: item.self_timeliness_rating,
  }, opts))
}

function rateSelfCsc(item) {
  submit((opts) => router.put(route("employee-ipcr-v2.updateCoreItem", [props.ipcrId, item.id]), {
    self_student_feedback_rating: item.self_student_feedback_rating,
    self_supervisor_feedback_rating: item.self_supervisor_feedback_rating,
    self_im_development_rating: item.self_im_development_rating,
    self_timeliness_rating: item.self_timeliness_rating,
  }, opts))
}

function rowAverage(item) {
  const parts = [item.student_feedback_rating, item.supervisor_feedback_rating, item.im_development_rating, item.timeliness_rating]
  if (parts.some(v => v === null || v === undefined)) return "—"
  return (parts[0] * 0.3 + parts[1] * 0.2 + parts[2] * 0.2 + parts[3] * 0.3).toFixed(2)
}

function selfRowAverage(item) {
  const parts = [item.self_student_feedback_rating, item.self_supervisor_feedback_rating, item.self_im_development_rating, item.self_timeliness_rating]
  if (parts.some(v => v === null || v === undefined)) return "—"
  return (parts[0] * 0.3 + parts[1] * 0.2 + parts[2] * 0.2 + parts[3] * 0.3).toFixed(2)
}
</script>

<template>
  <tbody>
    <tr class="bg-slate-200">
      <td colspan="11" class="px-4 py-2 font-bold text-slate-800 border border-slate-300 uppercase">
        Core Function (50%)
      </td>
    </tr>
    <template v-for="row in rows" :key="row.item.id">
      <!-- WDP-tagged row: one independently-ratable row per tagged plan, mirroring Support Functions -->
      <tr v-if="row.item.success_indicator" :class="canOpenModal ? 'hover:bg-indigo-50/40 cursor-pointer' : ''" @click="openModal(row.item)">
        <td v-if="row.isFirst" :rowspan="row.groupSize" :class="TD" class="border border-slate-200 align-top font-medium">
          {{ row.item.label }}
          <IpcrV2FunctionRowAction :item="row.item" function-type="core" :meta="requestMeta" @request-removal="emit('request-removal', $event)" />
        </td>
        <td v-if="row.isFirst" :rowspan="row.groupSize" colspan="2" class="border border-slate-200 px-4 py-3 text-sm text-slate-500 align-top">{{ row.item.output_outcome ?? "—" }}</td>
        <td :class="TD" class="border border-slate-200 align-top">{{ row.item.success_indicator }}</td>
        <td :class="TD" class="border border-slate-200 align-top">
          <span :class="isTargetEditable ? 'text-indigo-600 hover:underline' : ''">{{ row.item.target ?? "—" }}</span>
        </td>
        <td :class="TD" class="border border-slate-200 align-top">
          <span :class="isOwner && isMutable && showAccomplishment ? 'text-indigo-600 hover:underline' : ''">{{ row.item.actual_accomplishment || (isOwner && isMutable && showAccomplishment ? "+ Add accomplishment" : "—") }}</span>
          <small v-if="row.item.mov_link" class="block text-slate-400 mt-1">MOV: {{ row.item.mov_link }}</small>
          <span v-if="(evidence[row.item.id] ?? []).length" class="inline-flex items-center gap-0.5 mt-1 rounded-full bg-indigo-50 px-1.5 py-0.5 text-[11px] font-medium text-indigo-700" title="Linked evidence from My Accomplishments"><PaperClipIcon class="h-3 w-3" />{{ evidence[row.item.id].length }}</span>
          <IpcrV2EvidenceList v-if="!canOpenModal" compact class="mt-2" :entries="evidence[row.item.id] ?? []" />
        </td>
        <td class="border border-slate-200 px-4 py-3 text-center text-sm">
          <div class="text-xs text-slate-400">Self: {{ selfScore(row.item, "quality") }}</div>
          <div>{{ by(row.item) }}: {{ scored(row.item, "quality") }}</div>
        </td>
        <td class="border border-slate-200 px-4 py-3 text-center text-sm">
          <div class="text-xs text-slate-400">Self: {{ selfScore(row.item, "efficiency") }}</div>
          <div>{{ by(row.item) }}: {{ scored(row.item, "efficiency") }}</div>
        </td>
        <td class="border border-slate-200 px-4 py-3 text-center text-sm">
          <div class="text-xs text-slate-400">Self: {{ selfScore(row.item, "timeliness") }}</div>
          <div>{{ by(row.item) }}: {{ scored(row.item, "timeliness") }}</div>
        </td>
        <td class="border border-slate-200 px-4 py-3 text-center text-sm font-semibold">
          <div class="text-xs text-slate-400 font-normal">Self: {{ row.item.self_row_average ?? "—" }}</div>
          <div>{{ by(row.item) }}: {{ row.item.off_columns?.length === 3 ? "N/A" : row.item.row_average ?? "—" }}</div>
        </td>
        <td :class="TD" class="border border-slate-200 align-top">
          {{ row.item.remarks ?? "—" }}
        </td>
      </tr>

      <!-- Untagged (teaching-load) row: fixed CSC 4-criteria rubric -->
      <template v-else>
        <tr v-for="(criterion, idx) in CRITERIA" :key="row.item.id + '-' + criterion.key" :class="canOpenModal ? 'hover:bg-indigo-50/40 cursor-pointer' : ''" @click="openModal(row.item)">
          <td v-if="idx === 0" rowspan="5" :class="TD" class="border border-slate-200 align-top font-medium">
            {{ row.item.label }}<br />
            <small class="text-slate-400">Weight: {{ row.item.weight_percent ?? "—" }}%</small>
          </td>
          <td v-if="idx === 0" rowspan="5" colspan="2" class="border border-slate-200 px-4 py-3 text-sm text-slate-500 align-top">{{ row.item.output_outcome ?? "—" }}</td>
          <td :class="TD" class="border border-slate-200">{{ criterion.label }}</td>
          <td v-if="idx === 0" rowspan="4" :class="TD" class="border border-slate-200 align-top">
            <span :class="isTargetEditable ? 'text-indigo-600 hover:underline' : ''">{{ row.item.target ?? "—" }}</span>
          </td>
          <td v-if="idx === 0" rowspan="4" :class="TD" class="border border-slate-200 align-top">
            <span :class="isOwner && isMutable && showAccomplishment ? 'text-indigo-600 hover:underline' : ''">{{ row.item.actual_accomplishment || (isOwner && isMutable && showAccomplishment ? "+ Add accomplishment" : "—") }}</span>
            <small v-if="row.item.mov_link" class="block text-slate-400 mt-1">MOV: {{ row.item.mov_link }}</small>
            <span v-if="(evidence[row.item.id] ?? []).length" class="inline-flex items-center gap-0.5 mt-1 rounded-full bg-indigo-50 px-1.5 py-0.5 text-[11px] font-medium text-indigo-700" title="Linked evidence from My Accomplishments"><PaperClipIcon class="h-3 w-3" />{{ evidence[row.item.id].length }}</span>
            <IpcrV2EvidenceList v-if="!canOpenModal" compact class="mt-2" :entries="evidence[row.item.id] ?? []" />
          </td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm text-slate-300">—</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm text-slate-300">—</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm text-slate-300">—</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm">
            <div class="text-xs text-slate-400">Self: {{ row.item['self_' + criterion.key] ?? "—" }}</div>
            <div>{{ by(row.item) }}: {{ scored(row.item, criterion.key.replace("_rating", "")) }}</div>
          </td>
          <td v-if="idx === 0" rowspan="5" :class="TD" class="border border-slate-200 align-top">
            {{ row.item.remarks ?? "—" }}
          </td>
        </tr>
        <tr :class="canOpenModal ? 'hover:bg-indigo-50/40 cursor-pointer' : ''" @click="openModal(row.item)">
          <td :class="TD" class="border border-slate-200 font-semibold" colspan="3">Row Average</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm text-slate-300">—</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm text-slate-300">—</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm text-slate-300">—</td>
          <td class="border border-slate-200 px-4 py-3 text-center text-sm font-semibold">
            <div class="text-xs text-slate-400 font-normal">Self: {{ row.item.self_row_average ?? selfRowAverage(row.item) }}</div>
            <div>{{ by(row.item) }}: {{ row.item.off_columns?.length === 4 ? "N/A" : row.item.row_average ?? rowAverage(row.item) }}</div>
          </td>
        </tr>
      </template>
    </template>
    <tr v-if="!items.length">
      <td :class="TD" class="border border-slate-200" colspan="11">No Core Function rows yet — generate targets from Employee Functions.</td>
    </tr>
  </tbody>

  <AppModal :show="isModalOpen" :title="activeItem?.label ?? 'Core Function Item'" :subtitle="activeItem?.success_indicator ?? null" size="2xl" @close="closeModal">
    <template v-if="activeItem">
      <div class="space-y-6">
        <!-- Target -->
        <div>
          <h4 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Target</h4>
          <AppTextarea v-if="isTargetEditable" v-model="activeItem.target" />
          <p v-else class="text-sm text-slate-700 mt-1">{{ activeItem.target ?? "—" }}</p>
          <AppButton v-if="isTargetEditable" size="sm" class="mt-3" @click="saveTarget(activeItem)">Save Target</AppButton>
        </div>

        <p v-if="!showAccomplishment" class="text-sm text-slate-400 italic border-t border-slate-100 pt-5">
          Accomplishment and ratings will be available once targets are approved.
        </p>

        <template v-else>
        <!-- Accomplishment -->
        <div class="border-t border-slate-100 pt-5">
          <h4 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Accomplishment</h4>
          <div class="space-y-3">
            <div>
              <label class="text-xs font-medium text-slate-500">Actual Accomplishment</label>
              <AppTextarea v-if="isOwner && isMutable" v-model="activeItem.actual_accomplishment" />
              <p v-else class="text-sm text-slate-700 mt-1">{{ activeItem.actual_accomplishment ?? "—" }}</p>
            </div>
            <div>
              <label class="text-xs font-medium text-slate-500">Means of Verification (link)</label>
              <input v-if="isOwner && isMutable" v-model="activeItem.mov_link" placeholder="MOV link" class="app-input mt-1" />
              <p v-else-if="activeItem.mov_link"><a :href="activeItem.mov_link" target="_blank" class="text-indigo-600 hover:underline text-sm break-all">{{ activeItem.mov_link }}</a></p>
              <p v-else class="text-sm text-slate-400 mt-1">—</p>
            </div>
          </div>
          <AppButton v-if="isOwner && isMutable" size="sm" class="mt-3" @click="saveEmployeeFields(activeItem)">Save Accomplishment</AppButton>
          <IpcrV2EvidenceList class="mt-3" :entries="evidence[activeItem.id] ?? []" />
        </div>

        <!-- Self-Rating -->
        <div class="border-t border-slate-100 pt-5">
          <h4 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Self-Rating</h4>

          <template v-if="activeItem.success_indicator">
            <div class="grid grid-cols-3 gap-3">
              <div>
                <label class="text-xs font-medium text-slate-500">Quality</label>
                <p v-if="selfOff(activeItem, 'quality')" class="text-sm mt-1 text-slate-500">N/A, set by the work plan</p>
                <select v-else-if="isOwner && isMutable" v-model.number="activeItem.self_quality_rating" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ activeItem.self_quality_rating ?? "—" }}</p>
              </div>
              <div>
                <label class="text-xs font-medium text-slate-500">Efficiency</label>
                <p v-if="selfOff(activeItem, 'efficiency')" class="text-sm mt-1 text-slate-500">N/A, set by the work plan</p>
                <select v-else-if="isOwner && isMutable" v-model.number="activeItem.self_efficiency_rating" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ activeItem.self_efficiency_rating ?? "—" }}</p>
              </div>
              <div>
                <label class="text-xs font-medium text-slate-500">Timeliness</label>
                <p v-if="selfOff(activeItem, 'timeliness')" class="text-sm mt-1 text-slate-500">N/A, set by the work plan</p>
                <select v-else-if="isOwner && isMutable" v-model.number="activeItem.self_timeliness_rating" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ activeItem.self_timeliness_rating ?? "—" }}</p>
              </div>
            </div>
            <p class="text-sm font-semibold mt-2">Average: {{ activeItem.self_row_average ?? "—" }}</p>
            <AppButton v-if="isOwner && isMutable" size="sm" class="mt-3" @click="rateSelfWdpRow(activeItem)">Save Self-Rating</AppButton>
          </template>

          <template v-else>
            <div class="space-y-3">
              <div v-for="criterion in CRITERIA" :key="'self-' + criterion.key">
                <label class="text-xs font-medium text-slate-500">{{ criterion.label }}</label>
                <select v-if="isOwner && isMutable" v-model.number="activeItem['self_' + criterion.key]" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ activeItem['self_' + criterion.key] ?? "—" }}</p>
              </div>
            </div>
            <p class="text-sm font-semibold mt-2">Average: {{ activeItem.self_row_average ?? selfRowAverage(activeItem) }}</p>
            <AppButton v-if="isOwner && isMutable" size="sm" class="mt-3" @click="rateSelfCsc(activeItem)">Save Self-Rating</AppButton>
          </template>
        </div>

        <!-- Division Chief Rating -->
        <div class="border-t border-slate-100 pt-5">
          <h4 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">{{ activeItem.off_columns ? "Rating by the row rater" : "Division Chief Rating" }}</h4>

          <template v-if="activeItem.success_indicator">
            <div class="grid grid-cols-3 gap-3">
              <div>
                <label class="text-xs font-medium text-slate-500">Quality</label>
                <select v-if="canRate && !activeItem.student_eval_row" v-model.number="activeItem.quality_rating" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ scored(activeItem, "quality") }}<span v-if="activeItem.student_eval_row" class="block text-xs text-slate-400">From the CID student evaluation</span></p>
              </div>
              <div>
                <label class="text-xs font-medium text-slate-500">Efficiency</label>
                <select v-if="canRate" v-model.number="activeItem.efficiency_rating" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ scored(activeItem, "efficiency") }}</p>
              </div>
              <div>
                <label class="text-xs font-medium text-slate-500">Timeliness</label>
                <select v-if="canRate" v-model.number="activeItem.timeliness_rating" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ scored(activeItem, "timeliness") }}</p>
              </div>
            </div>
            <p class="text-sm font-semibold mt-2">Average: {{ activeItem.row_average ?? "—" }}</p>
          </template>

          <template v-else>
            <div class="space-y-3">
              <div v-for="criterion in CRITERIA" :key="'dc-' + criterion.key">
                <label class="text-xs font-medium text-slate-500">{{ criterion.label }}</label>
                <select v-if="canRate" v-model.number="activeItem[criterion.key]" class="border rounded-lg text-sm px-2 py-1.5 w-full mt-1"><option v-for="n in 5" :key="n" :value="n">{{ n }}</option></select>
                <p v-else class="text-sm mt-1">{{ activeItem[criterion.key] ?? "—" }}</p>
              </div>
            </div>
            <p class="text-sm font-semibold mt-2">Average: {{ activeItem.row_average ?? rowAverage(activeItem) }}</p>
          </template>

          <div class="mt-3">
            <label class="text-xs font-medium text-slate-500">Remarks</label>
            <input v-if="canRate" v-model="activeItem.remarks" class="app-input mt-1" />
            <p v-else class="text-sm text-slate-700 mt-1">{{ activeItem.remarks ?? "—" }}</p>
          </div>

          <AppButton v-if="canRate" size="sm" class="mt-3" @click="activeItem.success_indicator ? rateWdpRow(activeItem) : rate(activeItem)">Save Rating</AppButton>
        </div>
        </template>
      </div>
    </template>

    <template #footer>
      <AppButton variant="secondary" @click="closeModal">Close</AppButton>
    </template>
  </AppModal>
</template>
