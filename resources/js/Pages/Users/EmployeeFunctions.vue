<script setup>
import { Head, router, usePage } from "@inertiajs/vue3"
import axios from "axios"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppCard from "@/Components/AppCard.vue"
import AppButton from "@/Components/AppButton.vue"
import AppBadge from "@/Components/AppBadge.vue"
import AppModal from "@/Components/AppModal.vue"
import AppInput from "@/Components/AppInput.vue"
import AppTextarea from "@/Components/AppTextarea.vue"
import AppIconButton from "@/Components/AppIconButton.vue"
import { ArrowPathIcon, PencilSquareIcon, PlusIcon, TrashIcon } from "@heroicons/vue/24/outline"
import { computed, ref, watch } from "vue"
import { useSubmit } from "@/Composables/useSubmit"
import { TH, TD, TR, TD_END } from "@/Composables/useTableClasses.js"
import { confirmAction, confirmDelete } from '@/Composables/useConfirm.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import WeightPoolCard from '@/Components/EmployeeFunctions/WeightPoolCard.vue'
import WeightPreviewPanel from '@/Components/EmployeeFunctions/WeightPreviewPanel.vue'
import WeightCell from '@/Components/EmployeeFunctions/WeightCell.vue'

const props = defineProps({
  routePrefix:            { type: String, default: 'employee-functions' },
  backUrl:                { type: String, default: null },
  employee:               Object,
  functions:              Array,
  isFaculty:              Boolean,
  pools:                  { type: Object, default: () => ({ core: { total: 0, count: 0, locked: 0 }, support: { total: 0, count: 0, locked: 0 } }) },
  workDistributionPlans:  { type: Array, default: () => [] },
  scopeOptions:           { type: Object, default: () => ({ roles: [], offices: [], divisions: [], positions: [], empCategories: [], allEmployees: [] }) },
})

const { isSubmitting, submit } = useSubmit()
const formErrors = computed(() => usePage().props.errors ?? {})

const coreFunctions = computed(() => props.functions.filter(f => f.function_type === "core"))
const supportFunctions = computed(() => props.functions.filter(f => f.function_type === "support"))

const coreRows = computed(() => coreFunctions.value.filter(f => f.in_pool !== false))
const supportRows = computed(() => supportFunctions.value.filter(f => f.in_pool !== false))

async function resetWeight(fn) {
  const kept = fn.weight_percent === null || fn.weight_percent === undefined ? '' : ` (${Number(fn.weight_percent).toFixed(2)}%)`
  const ok = await confirmAction({
    title: 'Release the fixed weight?',
    text: `"${fn.label ?? 'This function'}" will go back to the automatic split and its fixed weight${kept} will be lost.`,
    confirmText: 'Release',
  })
  if (!ok) return
  submit((opts) => router.post(route(`${props.routePrefix}.reset-weight`, [props.employee.id, fn.id]), {}, opts), { resetOnSuccess: true })
}

function syncFromFacultyLoading() {
  submit((opts) => router.post(route(`${props.routePrefix}.sync`, props.employee.id), {}, opts), { resetOnSuccess: true })
}

async function removeFunction(fn) {
  if (!(await confirmDelete(`Remove "${fn.label ?? 'this function'}" from ${props.employee.name}? This cannot be undone.`, { title: 'Remove function?', confirmText: 'Remove' }))) return
  submit((opts) => router.delete(route(`${props.routePrefix}.destroy`, [props.employee.id, fn.id]), opts), { resetOnSuccess: true })
}

const showFormModal = ref(false)
const editingFunction = ref(null)
const form = ref({ function_type: "core", label: "", output_outcome: "", weight_mode: "auto", weight_percent: null, work_distribution_plan_ids: [] })

const wdpSearch = ref("")
const filteredWorkDistributionPlans = computed(() => {
  const q = wdpSearch.value.trim().toLowerCase()
  if (!q) return props.workDistributionPlans
  return props.workDistributionPlans.filter(p => p.success_indicator?.toLowerCase().includes(q))
})

// Bulk-assign scope (Support Functions only) — who besides "this employee" should get this function.
const scope = ref("this_only")
const scopeUserIds = ref([])
const scopeEmployeeSearch = ref("")
const scopeFilters = ref({ position: [], role_id: [], office_id: [], division_id: [], emp_category: [] })
const scopePreview = ref(null)
const previewLoading = ref(false)

const otherEmployees = computed(() => (props.scopeOptions.allEmployees ?? []).filter(e => e.id !== props.employee.id))
const filteredScopeEmployees = computed(() => {
  const q = scopeEmployeeSearch.value.trim().toLowerCase()
  if (!q) return otherEmployees.value
  return otherEmployees.value.filter(e => e.name.toLowerCase().includes(q) || (e.position ?? "").toLowerCase().includes(q))
})

function resetScope() {
  scope.value = "this_only"
  scopeUserIds.value = []
  scopeEmployeeSearch.value = ""
  scopeFilters.value = { position: [], role_id: [], office_id: [], division_id: [], emp_category: [] }
  scopePreview.value = null
}

function toggleScopeUser(id) {
  const ix = scopeUserIds.value.indexOf(id)
  ix >= 0 ? scopeUserIds.value.splice(ix, 1) : scopeUserIds.value.push(id)
  scopePreview.value = null
}

function toggleFilterValue(dimension, value) {
  const arr = scopeFilters.value[dimension]
  const ix = arr.indexOf(value)
  ix >= 0 ? arr.splice(ix, 1) : arr.push(value)
  scopePreview.value = null
}

function scopePayload() {
  if (scope.value === "selected") return { scope: "selected", user_ids: scopeUserIds.value }
  if (scope.value === "filtered") return { scope: "filtered", filters: scopeFilters.value }
  return { scope: "all" }
}

async function loadPreview() {
  previewLoading.value = true
  try {
    const { data } = await axios.post(route(`${props.routePrefix}.preview-scope`), scopePayload())
    scopePreview.value = data
  } finally {
    previewLoading.value = false
  }
}

function openAddModal(type) {
  weightPreview.value = null
  editingFunction.value = null
  form.value = { function_type: type, label: "", output_outcome: "", weight_mode: "auto", weight_percent: null, work_distribution_plan_ids: [] }
  wdpSearch.value = ""
  resetScope()
  showFormModal.value = true
}

function openEditModal(fn) {
  weightPreview.value = null
  editingFunction.value = fn
  form.value = {
    function_type: fn.function_type,
    label: fn.label,
    output_outcome: fn.output_outcome ?? "",
    weight_mode: fn.weight_mode ?? "auto",
    weight_percent: fn.weight_mode === "locked" ? fn.weight_percent : null,
    work_distribution_plan_ids: (fn.work_distribution_plans ?? []).map(p => p.id),
  }
  wdpSearch.value = ""
  resetScope()
  showFormModal.value = true
}

function toggleWdp(id) {
  const ix = form.value.work_distribution_plan_ids.indexOf(id)
  ix >= 0 ? form.value.work_distribution_plan_ids.splice(ix, 1) : form.value.work_distribution_plan_ids.push(id)
}

// ── Live weight computation (server-side, so it always matches what saving does) ──
const weightPreview = ref(null)
const weightPreviewLoading = ref(false)
let previewTimer = null
let previewSeq = 0

const isBulkAssign = computed(() => !editingFunction.value && form.value.function_type === "support" && scope.value !== "this_only")
const poolName = computed(() => form.value.function_type === "core" ? "Core" : "Support")
const weightModes = computed(() => {
  const modes = []
  if (editingFunction.value?.weight_mode === "by_units") modes.push({ value: "by_units", label: "By load units" })
  else modes.push({ value: "auto", label: "Automatic split" })
  modes.push({ value: "locked", label: "Fixed %" })
  return modes
})
const weightBlocked = computed(() => {
  if (isBulkAssign.value) return false
  if (form.value.weight_mode !== "locked") return !!weightPreview.value?.over
  const w = Number(form.value.weight_percent)
  return !(w > 0) || !!weightPreview.value?.over
})

function refreshWeightPreview() {
  clearTimeout(previewTimer)
  if (!showFormModal.value || isBulkAssign.value) return
  previewTimer = setTimeout(async () => {
    const seq = ++previewSeq
    weightPreviewLoading.value = true
    try {
      const { data } = await axios.post(route(`${props.routePrefix}.weight-preview`, props.employee.id), {
        function_type: form.value.function_type,
        weight_mode: form.value.weight_mode,
        weight_percent: form.value.weight_mode === "locked" ? form.value.weight_percent : null,
        editing_id: editingFunction.value?.id ?? null,
        label: form.value.label,
      })
      if (seq === previewSeq) weightPreview.value = data
    } catch {
      if (seq === previewSeq) weightPreview.value = null
    } finally {
      if (seq === previewSeq) weightPreviewLoading.value = false
    }
  }, 250)
}

watch(
  () => [showFormModal.value, form.value.function_type, form.value.weight_mode, form.value.weight_percent, form.value.label, isBulkAssign.value],
  refreshWeightPreview,
)

function pickWeightMode(mode) {
  form.value.weight_mode = mode
  if (mode !== "locked") {
    form.value.weight_percent = null
  } else if ((form.value.weight_percent === null || form.value.weight_percent === "") && editingFunction.value?.weight_percent != null) {
    // Switching to Fixed starts from the weight the row has now, so it does not have to be retyped.
    form.value.weight_percent = Number(editingFunction.value.weight_percent)
  }
}

// Shown when a Fixed row is being switched to the automatic split in the edit form.
const releasingFixed = computed(() => editingFunction.value?.weight_mode === "locked" && form.value.weight_mode !== "locked")

function saveForm() {
  if (weightBlocked.value) return
  const opts = { resetOnSuccess: true, onSuccess: () => { showFormModal.value = false; weightPreview.value = null } }

  const isBulk = !editingFunction.value && form.value.function_type === "support" && scope.value !== "this_only"
  if (isBulk) {
    const payload = { ...scopePayload(), label: form.value.label, output_outcome: form.value.output_outcome, work_distribution_plan_ids: form.value.work_distribution_plan_ids }
    submit((o) => router.post(route(`${props.routePrefix}.bulk-store`), payload, o), opts)
    return
  }

  const payload = {
    function_type: form.value.function_type,
    label: form.value.label,
    output_outcome: form.value.output_outcome,
    weight_mode: form.value.weight_mode,
    weight_percent: form.value.weight_mode === "locked" ? form.value.weight_percent : null,
    work_distribution_plan_ids: form.value.work_distribution_plan_ids,
  }

  if (editingFunction.value) {
    submit((o) => router.put(route(`${props.routePrefix}.update`, [props.employee.id, editingFunction.value.id]), payload, o), opts)
  } else {
    submit((o) => router.post(route(`${props.routePrefix}.store`, props.employee.id), payload, o), opts)
  }
}
</script>

<template>
  <Head :title="`${employee.name} — Functions`" />
  <AdminLayout :title="`${employee.name} — Employee Functions`">
    <AppPageHeader :title="employee.name" :subtitle="employee.position" />

    <div class="grid gap-4 sm:grid-cols-2 mb-6">
      <WeightPoolCard title="Core functions" :rows="coreRows" :total="pools.core.total" />
      <WeightPoolCard title="Support functions" :rows="supportRows" :total="pools.support.total" />
    </div>

    <AppCard class="mb-6">
      <div class="flex items-center justify-between mb-4">
        <h3 class="font-heading text-sm font-semibold text-slate-900">Core Functions</h3>
        <div class="flex gap-2">
          <AppButton v-if="isFaculty" variant="secondary" :disabled="isSubmitting" @click="syncFromFacultyLoading">
            <ArrowPathIcon class="w-4 h-4 mr-1" /> Sync from Faculty Loading
          </AppButton>
          <AppButton @click="openAddModal('core')"><PlusIcon class="w-4 h-4 mr-1" /> Add Core Function</AppButton>
        </div>
      </div>
      <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full">
        <thead>
          <tr>
            <th :class="TH">Label</th>
            <th :class="TH">Source</th>
            <th :class="TH">Weight %</th>
            <th :class="TH"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="fn in coreFunctions" :key="fn.id" :class="TR">
            <td :class="TD">
              {{ fn.label }}
              <div v-if="fn.output_outcome" class="text-xs text-slate-400 mt-0.5">{{ fn.output_outcome }}</div>
            </td>
            <td :class="TD">
              <AppBadge>{{ fn.source_label }}</AppBadge>
              <div v-if="fn.work_distribution_plans?.length" class="text-xs text-slate-500 mt-1 space-y-0.5">
                <div v-for="plan in fn.work_distribution_plans" :key="plan.id">{{ plan.success_indicator }}</div>
              </div>
            </td>
            <td :class="TD"><WeightCell :fn="fn" :busy="isSubmitting" @reset="resetWeight(fn)" /></td>
            <td :class="TD_END">
              <AppActionCell>
                <AppIconButton intent="edit" @click="openEditModal(fn)" />
                <AppIconButton intent="remove" @click="removeFunction(fn)" />
              </AppActionCell>
            </td>
          </tr>
          <tr v-if="!coreFunctions.length">
            <td :class="TD" colspan="4">No Core Functions assigned yet.</td>
          </tr>
        </tbody>
      </table></div>
    </AppCard>

    <AppCard>
      <div class="flex items-center justify-between mb-4">
        <h3 class="font-heading text-sm font-semibold text-slate-900">Support Functions</h3>
        <div class="flex flex-wrap gap-2">
          <AppButton variant="secondary" :disabled="isSubmitting" @click="syncFromFacultyLoading">
            <ArrowPathIcon class="w-4 h-4 mr-1" /> Sync committees &amp; special assignments
          </AppButton>
          <AppButton @click="openAddModal('support')"><PlusIcon class="w-4 h-4 mr-1" /> Add Support Function</AppButton>
        </div>
      </div>
      <div class="max-sm:overflow-x-auto"><table v-stack-table class="w-full">
        <thead>
          <tr>
            <th :class="TH">Label</th>
            <th :class="TH">Source</th>
            <th :class="TH">Weight %</th>
            <th :class="TH"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="fn in supportFunctions" :key="fn.id" :class="TR">
            <td :class="TD">
              {{ fn.label }}
              <div v-if="fn.output_outcome" class="text-xs text-slate-400 mt-0.5">{{ fn.output_outcome }}</div>
            </td>
            <td :class="TD">
              <AppBadge>{{ fn.source_label }}</AppBadge>
              <div v-if="fn.work_distribution_plans?.length" class="text-xs text-slate-500 mt-1 space-y-0.5">
                <div v-for="plan in fn.work_distribution_plans" :key="plan.id">{{ plan.success_indicator }}</div>
              </div>
            </td>
            <td :class="TD"><WeightCell :fn="fn" :busy="isSubmitting" @reset="resetWeight(fn)" /></td>
            <td :class="TD_END">
              <AppActionCell>
                <AppIconButton intent="edit" @click="openEditModal(fn)" />
                <AppIconButton intent="remove" @click="removeFunction(fn)" />
              </AppActionCell>
            </td>
          </tr>
          <tr v-if="!supportFunctions.length">
            <td :class="TD" colspan="4">No Support Functions assigned yet. Add one, or sync committees and special assignments.</td>
          </tr>
        </tbody>
      </table></div>
    </AppCard>

    <AppModal :show="showFormModal" :title="editingFunction ? 'Edit Function' : 'Add Function'" @close="showFormModal = false">
      <div class="space-y-4">
        <AppInput v-model="form.label" label="Label" placeholder="e.g. Chairperson, Discipline Committee" />
        <AppTextarea
          v-model="form.output_outcome"
          label="Output/Outcome Statement"
          placeholder="A short statement of the output/outcome this function produces"
          rows="2"
        />
        <div v-if="!isBulkAssign" class="space-y-3">
          <div>
            <label class="app-label">Weight</label>
            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
              <button v-for="m in weightModes" :key="m.value" type="button"
                :class="['px-3 py-1.5 text-sm rounded-md font-medium transition', form.weight_mode === m.value ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
                @click="pickWeightMode(m.value)">{{ m.label }}</button>
            </div>
            <p class="mt-1 text-xs text-slate-500">
              <template v-if="form.weight_mode === 'locked'">This weight stays as typed. The other functions share what is left.</template>
              <template v-else-if="form.weight_mode === 'by_units'">Follows the share of load units from Faculty Loading.</template>
              <template v-else>Shares the {{ poolName }} pool equally with the other automatic functions.</template>
            </p>
            <p v-if="releasingFixed" class="mt-1 text-xs font-medium text-amber-700">
              This function is Fixed at {{ Number(editingFunction.weight_percent).toFixed(2) }}%. Saving with Automatic split releases that weight.
            </p>
          </div>
          <AppInput
            v-if="form.weight_mode === 'locked'"
            v-model="form.weight_percent"
            type="number"
            label="Fixed weight %"
            placeholder="e.g. 30"
            :error="formErrors.weight_percent"
          />
          <WeightPreviewPanel :preview="weightPreview" :loading="weightPreviewLoading" :pool-name="poolName" />
        </div>
        <p v-else class="rounded-lg border border-slate-200 bg-slate-50/60 px-3 py-2 text-xs text-slate-600">
          Each recipient's Support weights are re-shared automatically so their Support total stays at 100%.
        </p>

        <div v-if="!editingFunction && form.function_type === 'support'" class="space-y-3 rounded-lg border border-slate-200 p-3">
          <div>
            <label class="app-label">Apply to</label>
            <div class="flex flex-wrap gap-3 text-sm">
              <label class="flex items-center gap-1.5 cursor-pointer">
                <input type="radio" value="this_only" v-model="scope" class="text-indigo-600 focus:ring-indigo-500" /> This employee only
              </label>
              <label class="flex items-center gap-1.5 cursor-pointer">
                <input type="radio" value="all" v-model="scope" class="text-indigo-600 focus:ring-indigo-500" /> All employees
              </label>
              <label class="flex items-center gap-1.5 cursor-pointer">
                <input type="radio" value="selected" v-model="scope" class="text-indigo-600 focus:ring-indigo-500" /> Selected employees
              </label>
              <label class="flex items-center gap-1.5 cursor-pointer">
                <input type="radio" value="filtered" v-model="scope" class="text-indigo-600 focus:ring-indigo-500" /> Filtered group
              </label>
            </div>
          </div>

          <div v-if="scope === 'selected'">
            <AppInput v-model="scopeEmployeeSearch" placeholder="Search employees…" class="mb-2" />
            <div class="max-h-40 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              <label v-for="e in filteredScopeEmployees" :key="e.id" class="flex items-center gap-2 px-3 py-1.5 text-sm cursor-pointer hover:bg-slate-50">
                <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  :checked="scopeUserIds.includes(e.id)" @change="toggleScopeUser(e.id)" />
                {{ e.name }} <span v-if="e.position" class="text-slate-400">— {{ e.position }}</span>
              </label>
              <p v-if="!filteredScopeEmployees.length" class="px-3 py-1.5 text-sm text-slate-400">No employees match your search.</p>
            </div>
          </div>

          <div v-if="scope === 'filtered'" class="grid grid-cols-2 gap-3">
            <div>
              <label class="app-label">Position</label>
              <div class="max-h-28 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                <label v-for="p in scopeOptions.positions" :key="p" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                  <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="scopeFilters.position.includes(p)" @change="toggleFilterValue('position', p)" /> {{ p }}
                </label>
                <p v-if="!scopeOptions.positions?.length" class="px-2 py-1 text-xs text-slate-400">No positions on file.</p>
              </div>
            </div>
            <div>
              <label class="app-label">Role</label>
              <div class="max-h-28 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                <label v-for="r in scopeOptions.roles" :key="r.id" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                  <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="scopeFilters.role_id.includes(r.id)" @change="toggleFilterValue('role_id', r.id)" /> {{ r.name }}
                </label>
              </div>
            </div>
            <div>
              <label class="app-label">Office</label>
              <div class="max-h-28 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                <label v-for="o in scopeOptions.offices" :key="o.id" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                  <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="scopeFilters.office_id.includes(o.id)" @change="toggleFilterValue('office_id', o.id)" /> {{ o.name }}
                </label>
              </div>
            </div>
            <div>
              <label class="app-label">Division</label>
              <div class="max-h-28 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                <label v-for="d in scopeOptions.divisions" :key="d.id" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                  <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="scopeFilters.division_id.includes(d.id)" @change="toggleFilterValue('division_id', d.id)" /> {{ d.name }}
                </label>
              </div>
            </div>
            <div class="col-span-2">
              <label class="app-label">Employment Category</label>
              <div class="flex flex-wrap gap-3 text-xs">
                <label v-for="c in scopeOptions.empCategories" :key="c" class="flex items-center gap-1.5 cursor-pointer">
                  <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="scopeFilters.emp_category.includes(c)" @change="toggleFilterValue('emp_category', c)" /> {{ c }}
                </label>
              </div>
            </div>
          </div>

          <div v-if="scope !== 'this_only'">
            <AppButton variant="secondary" :disabled="previewLoading" @click="loadPreview">
              {{ previewLoading ? "Checking…" : "Preview matched employees" }}
            </AppButton>
            <div v-if="scopePreview" class="mt-2 text-sm text-slate-600">
              <p class="font-medium">{{ scopePreview.count }} employee(s) will receive this function.</p>
              <div v-if="scopePreview.employees" class="max-h-32 overflow-y-auto mt-1 rounded-lg border border-slate-200 divide-y divide-slate-100">
                <div v-for="e in scopePreview.employees" :key="e.id" class="px-3 py-1 text-xs">
                  {{ e.name }} <span v-if="e.position" class="text-slate-400">— {{ e.position }}</span>
                </div>
                <p v-if="!scopePreview.employees.length" class="px-3 py-1 text-xs text-slate-400">No employees match this scope.</p>
              </div>
            </div>
          </div>
        </div>

        <div>
          <label class="app-label">Linked Work Distribution Plans (optional)</label>
          <AppInput v-model="wdpSearch" placeholder="Search plans…" class="mb-2" />
          <div class="max-h-40 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
            <label v-for="plan in filteredWorkDistributionPlans" :key="plan.id" class="flex items-center gap-2 px-3 py-1.5 text-sm cursor-pointer hover:bg-slate-50">
              <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="form.work_distribution_plan_ids.includes(plan.id)" @change="toggleWdp(plan.id)" />
              {{ plan.success_indicator }}
            </label>
            <p v-if="!workDistributionPlans.length" class="px-3 py-1.5 text-sm text-slate-400">No plans available for the current fiscal year.</p>
            <p v-else-if="!filteredWorkDistributionPlans.length" class="px-3 py-1.5 text-sm text-slate-400">No plans match your search.</p>
          </div>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="secondary" @click="showFormModal = false">Cancel</AppButton>
          <AppButton :disabled="isSubmitting || weightBlocked" @click="saveForm">Save</AppButton>
        </div>
      </div>
    </AppModal>
  </AdminLayout>
</template>
