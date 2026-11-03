<script setup>
import { computed, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import { PencilSquareIcon, PlusIcon, PlayIcon, ArchiveBoxXMarkIcon } from '@heroicons/vue/24/outline'
import { useSubmit } from '@/Composables/useSubmit'
import { confirmAction, confirmDelete } from '@/Composables/useConfirm.js'
import { TH, TD, TR, TD_END } from '@/Composables/useTableClasses.js'

const props = defineProps({
  catalogue: { type: Array, default: () => [] },
  canManage: Boolean,
  filterOptions: { type: Object, default: () => ({ offices: [], divisions: [], categories: [] }) },
  planOptions: { type: Array, default: () => [] },
  positionOptions: { type: Array, default: () => [] },
})

const CATEGORIES = {
  non_teaching: ['Plantilla Non-Teaching', 'COS Non Teaching'],
  teaching: ['Plantilla Teaching', 'COS Teaching'],
  both: ['Plantilla Teaching', 'Plantilla Non-Teaching', 'COS Teaching', 'COS Non Teaching'],
}
const APPLIES_LABEL = { non_teaching: 'All Non-Teaching', teaching: 'All Teaching', both: 'All employees' }
const APPLIES_OPTIONS = [
  { value: 'non_teaching', label: 'Non-Teaching' },
  { value: 'teaching', label: 'Teaching' },
  { value: 'both', label: 'Teaching and Non-Teaching' },
]
const { isSubmitting, submit } = useSubmit()
const formErrors = computed(() => usePage().props.errors ?? {})

const officeName = (id) => props.filterOptions.offices.find(o => o.id === id)?.name ?? `#${id}`
const divisionName = (id) => props.filterOptions.divisions.find(d => d.id === id)?.name ?? `#${id}`
const targeting = (c) => [
  ...(c.positions ?? []),
  ...(c.office_ids ?? []).map(officeName),
  ...(c.division_ids ?? []).map(divisionName),
  ...(c.emp_categories ?? []),
]

// ── Editor (HR) ─────────────────────────────────────────────────────────────
const showForm = ref(false)
const editing = ref(null)
const form = ref({})
const planSearch = ref('')

const emptyForm = () => ({
  function_type: 'support', label: '', output_outcome: '', default_weight_percent: null,
  positions: [], office_ids: [], division_ids: [], emp_categories: [], applies_to: 'non_teaching', plan_ids: [],
})

function openAdd() {
  editing.value = null
  form.value = emptyForm()
  planSearch.value = ''
  showForm.value = true
}

function openEdit(c) {
  editing.value = c
  form.value = {
    function_type: c.function_type, label: c.label, output_outcome: c.output_outcome ?? '',
    default_weight_percent: c.default_weight_percent,
    positions: [...(c.positions ?? [])], office_ids: [...(c.office_ids ?? [])],
    division_ids: [...(c.division_ids ?? [])], emp_categories: [...(c.emp_categories ?? [])],
    applies_to: c.applies_to ?? 'non_teaching',
    plan_ids: (c.plans ?? []).map(p => p.id),
  }
  planSearch.value = ''
  showForm.value = true
}

// Core functions are Non-Teaching only (Teaching staff get theirs from Designations and Faculty Loading).
const appliesOptions = computed(() => form.value.function_type === 'core' ? APPLIES_OPTIONS.slice(0, 1) : APPLIES_OPTIONS)
const categoryOptions = computed(() => CATEGORIES[form.value.applies_to] ?? CATEGORIES.non_teaching)

watch(() => form.value.function_type, (type) => {
  if (type === 'core') form.value.applies_to = 'non_teaching'
})
watch(() => form.value.applies_to, (appliesTo) => {
  const allowed = CATEGORIES[appliesTo] ?? CATEGORIES.non_teaching
  form.value.emp_categories = (form.value.emp_categories ?? []).filter(c => allowed.includes(c))
})

function toggle(key, value) {
  const arr = form.value[key]
  const ix = arr.indexOf(value)
  ix >= 0 ? arr.splice(ix, 1) : arr.push(value)
}

const filteredPlans = computed(() => {
  const q = planSearch.value.trim().toLowerCase()
  return q ? props.planOptions.filter(p => p.success_indicator.toLowerCase().includes(q)) : props.planOptions
})

function save() {
  const opts = { preserveScroll: true, preserveState: true, onSuccess: () => { showForm.value = false } }
  if (editing.value) {
    submit((o) => router.put(route('pm-function-catalog.update', editing.value.id), form.value, { ...o, ...opts }))
  } else {
    submit((o) => router.post(route('pm-function-catalog.store'), form.value, { ...o, ...opts }))
  }
}

async function retire(c) {
  if (!(await confirmDelete(`Retire "${c.label}"? Rows already applied to employees are kept.`, { title: 'Retire entry?', confirmText: 'Retire' }))) return
  submit((o) => router.delete(route('pm-function-catalog.destroy', c.id), { ...o, preserveScroll: true, preserveState: true }))
}

// ── Apply (preview first) ───────────────────────────────────────────────────
const applying = ref(null)
const preview = ref(null)
const previewLoading = ref(false)

async function openApply(c) {
  applying.value = c
  preview.value = null
  previewLoading.value = true
  try {
    const { data } = await axios.post(route('pm-function-catalog.preview', c.id))
    preview.value = data
  } catch (e) {
    applying.value = null
    await confirmAction({
      title: 'Cannot preview',
      text: e.response?.data?.message ?? 'Something went wrong. Please try again.',
      confirmText: 'OK',
      icon: 'error',
    })
  } finally {
    previewLoading.value = false
  }
}

async function confirmApply() {
  const c = applying.value
  const ok = await confirmAction({
    title: 'Apply to employees?',
    text: `This adds "${c.label}" to ${preview.value.add} employee(s) and refreshes ${preview.value.updated} existing.`,
    confirmText: 'Apply',
  })
  if (!ok) return
  submit((o) => router.post(route('pm-function-catalog.apply', c.id), {}, { ...o, preserveScroll: true, preserveState: true, onSuccess: () => { applying.value = null } }))
}

const inputClass = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
</script>

<template>
  <div>
    <div class="flex items-center justify-between mb-4">
      <p class="text-sm text-slate-500">Standard functions to give employees in bulk. Core functions are for Non-Teaching personnel; Support functions can also apply to Teaching personnel. Teaching staff get their Core functions from Designations and Faculty Loading.</p>
      <AppButton v-if="canManage" @click="openAdd"><PlusIcon class="w-4 h-4 mr-1" /> Add entry</AppButton>
    </div>

    <div class="overflow-x-auto">
      <table v-stack-table class="w-full">
        <thead>
          <tr>
            <th :class="TH">Function</th>
            <th :class="TH">Type</th>
            <th :class="TH">Default weight</th>
            <th :class="TH">Applies to</th>
            <th :class="TH"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="c in catalogue" :key="c.id" :class="[TR, !c.is_active && 'opacity-60']">
            <td :class="TD">
              {{ c.label }}
              <div v-if="c.output_outcome" class="text-xs text-slate-400 mt-0.5">{{ c.output_outcome }}</div>
            </td>
            <td :class="TD"><AppBadge :color="c.function_type === 'core' ? 'indigo' : 'slate'">{{ c.function_type }}</AppBadge></td>
            <td :class="TD">{{ c.default_weight_percent ? `${c.default_weight_percent}%` : '—' }}</td>
            <td :class="TD">
              <div class="flex flex-wrap gap-1">
                <AppBadge v-for="t in targeting(c)" :key="t">{{ t }}</AppBadge>
                <span v-if="!targeting(c).length" class="text-xs text-slate-400">{{ APPLIES_LABEL[c.applies_to] ?? APPLIES_LABEL.non_teaching }}</span>
              </div>
            </td>
            <td :class="TD_END">
              <div class="flex justify-end gap-1">
                <AppBadge v-if="!c.is_active" color="amber">Retired</AppBadge>
                <template v-else>
                  <AppIconButton label="Preview & apply" @click="openApply(c)"><PlayIcon class="w-4 h-4" /></AppIconButton>
                  <template v-if="canManage">
                    <AppIconButton intent="edit" @click="openEdit(c)" />
                    <AppIconButton label="Retire" variant="danger" @click="retire(c)"><ArchiveBoxXMarkIcon class="w-4 h-4" /></AppIconButton>
                  </template>
                </template>
              </div>
            </td>
          </tr>
          <tr v-if="!catalogue.length">
            <td :class="TD" colspan="5">The catalogue is empty.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <AppModal :show="!!applying" :title="applying ? `Apply “${applying.label}”` : ''" @close="applying = null">
      <p v-if="previewLoading" class="text-sm text-slate-500">Checking who this reaches…</p>
      <div v-else-if="preview" class="space-y-3 text-sm">
        <div class="grid grid-cols-3 gap-3 text-center">
          <div class="rounded-lg border border-slate-200 p-3"><div class="text-lg font-semibold text-slate-900">{{ preview.add }}</div>to add</div>
          <div class="rounded-lg border border-slate-200 p-3"><div class="text-lg font-semibold text-slate-900">{{ preview.updated }}</div>to refresh</div>
          <div class="rounded-lg border border-slate-200 p-3"><div class="text-lg font-semibold text-slate-900">{{ preview.skipped }}</div>skipped</div>
        </div>
        <div v-if="preview.blocked.length" class="rounded-lg border border-red-200 bg-red-50 p-3">
          <p class="font-medium text-red-700 mb-1">Blocked — core weight would exceed 100%</p>
          <ul class="text-red-700 space-y-0.5">
            <li v-for="b in preview.blocked" :key="b.user_id">{{ b.name }} ({{ b.core_total }}%)</li>
          </ul>
        </div>
        <div v-if="preview.warnings.length" class="rounded-lg border border-amber-200 bg-amber-50 p-3">
          <p class="font-medium text-amber-700 mb-1">Added, but core weight will not total 100%</p>
          <ul class="text-amber-700 space-y-0.5">
            <li v-for="w in preview.warnings" :key="w.user_id">{{ w.name }} ({{ w.core_total }}%)</li>
          </ul>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="secondary" @click="applying = null">Cancel</AppButton>
          <AppButton :disabled="isSubmitting || (!preview.add && !preview.updated)" @click="confirmApply">Apply</AppButton>
        </div>
      </div>
    </AppModal>

    <AppModal :show="showForm" :title="editing ? 'Edit catalogue entry' : 'Add catalogue entry'" size="lg" @close="showForm = false">
      <div class="space-y-4">
        <div class="flex gap-4 text-sm">
          <label class="flex items-center gap-1.5 cursor-pointer"><input v-model="form.function_type" type="radio" value="core" /> Core</label>
          <label class="flex items-center gap-1.5 cursor-pointer"><input v-model="form.function_type" type="radio" value="support" /> Support</label>
        </div>
        <AppInput v-model="form.label" label="Label" :error="formErrors.label" />
        <AppTextarea v-model="form.output_outcome" label="Output/Outcome Statement" rows="2" />
        <AppInput v-if="form.function_type === 'core'" v-model="form.default_weight_percent" type="number" label="Default weight %" :error="formErrors.default_weight_percent" />

        <div class="space-y-3 rounded-lg border border-slate-200 p-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Applies to (leave the lists empty to reach everyone in the group)</p>
          <div>
            <label class="app-label">Personnel</label>
            <div class="flex flex-wrap gap-3 text-sm">
              <label v-for="o in appliesOptions" :key="o.value" class="flex items-center gap-1.5 cursor-pointer">
                <input v-model="form.applies_to" type="radio" :value="o.value" /> {{ o.label }}
              </label>
            </div>
            <p v-if="form.function_type === 'core'" class="mt-1 text-xs text-slate-500">Core functions apply to Non-Teaching personnel only. Choose Support to include Teaching personnel.</p>
            <p v-else-if="form.applies_to !== 'non_teaching'" class="mt-1 text-xs text-slate-500">Employees who already have a function with the same label, such as one from Faculty Loading, are skipped.</p>
            <p v-if="formErrors.applies_to" class="mt-1 text-xs text-red-600">{{ formErrors.applies_to }}</p>
          </div>
          <div>
            <label class="app-label">Category</label>
            <div class="flex flex-wrap gap-3 text-sm">
              <label v-for="c in categoryOptions" :key="c" class="flex items-center gap-1.5 cursor-pointer">
                <input type="checkbox" :checked="form.emp_categories.includes(c)" @change="toggle('emp_categories', c)" /> {{ c }}
              </label>
            </div>
          </div>
          <div>
            <label class="app-label">Offices</label>
            <div class="max-h-32 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              <label v-for="o in filterOptions.offices" :key="o.id" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                <input type="checkbox" :checked="form.office_ids.includes(o.id)" @change="toggle('office_ids', o.id)" /> {{ o.name }}
              </label>
            </div>
          </div>
          <div>
            <label class="app-label">Divisions</label>
            <div class="max-h-32 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              <label v-for="d in filterOptions.divisions" :key="d.id" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                <input type="checkbox" :checked="form.division_ids.includes(d.id)" @change="toggle('division_ids', d.id)" /> {{ d.name }}
              </label>
            </div>
          </div>
          <div>
            <label class="app-label">Positions</label>
            <div class="max-h-32 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
              <label v-for="p in positionOptions" :key="p" class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer hover:bg-slate-50">
                <input type="checkbox" :checked="form.positions.includes(p)" @change="toggle('positions', p)" /> {{ p }}
              </label>
            </div>
          </div>
        </div>

        <div>
          <label class="app-label">Linked Work Distribution Plans (optional)</label>
          <input v-model="planSearch" :class="inputClass" placeholder="Search plans…" class="mb-2" />
          <div class="max-h-36 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
            <label v-for="p in filteredPlans" :key="p.id" class="flex items-center gap-2 px-3 py-1.5 text-sm cursor-pointer hover:bg-slate-50">
              <input type="checkbox" :checked="form.plan_ids.includes(p.id)" @change="toggle('plan_ids', p.id)" /> {{ p.success_indicator }}
            </label>
          </div>
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="secondary" @click="showForm = false">Cancel</AppButton>
          <AppButton :disabled="isSubmitting" @click="save">Save</AppButton>
        </div>
      </div>
    </AppModal>
  </div>
</template>
