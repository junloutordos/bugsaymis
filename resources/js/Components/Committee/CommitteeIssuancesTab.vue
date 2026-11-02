<script setup>
import { ref, computed } from 'vue'
import { router, Link } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { ISSUANCE_STATUS, ISSUANCE_MODE, formatDate } from '@/Composables/useCommitteeUi.js'
import {
  PlusIcon, PencilIcon, TrashIcon, EyeIcon, PencilSquareIcon, DocumentTextIcon,
  LockClosedIcon, FingerPrintIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  committee:      { type: Object, required: true },
  issuances:      { type: Array, default: () => [] },
  types:          { type: Array, default: () => [] },
  issuanceCode:   { type: String, default: null },
  canDraft:       { type: Boolean, default: false },
  canSign:        { type: Boolean, default: false },
  canManageTypes: { type: Boolean, default: false },
  hasPin: { type: Boolean, default: false },
  signatureUri: { type: String, default: null },
})

const CODE_RE = /^[A-Z0-9]{2,8}$/
const revoked = computed(() => !!props.committee?.is_revoked)
const codeSet = computed(() => !!props.issuanceCode)

// ── Issuance code setup ───────────────────────────────────────────────────
const editingCode = ref(false)
const codeInput = ref('')
const codeSaving = ref(false)
const codeValid = computed(() => CODE_RE.test(codeInput.value))
const previewYear = new Date().getFullYear()
const previewMonth = String(new Date().getMonth() + 1).padStart(2, '0')
const previewNumber = computed(() => `${codeInput.value || props.issuanceCode || 'CODE'}-MEMO-${previewYear}-${previewMonth}-001`)

function onCodeInput(e) {
  codeInput.value = e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8)
}

function startEditCode() {
  codeInput.value = props.issuanceCode ?? ''
  editingCode.value = true
}

function saveCode() {
  if (!codeValid.value) return
  codeSaving.value = true
  router.put(route('pm-committees.issuance-code.update', props.committee.id), { issuance_code: codeInput.value }, {
    preserveScroll: true,
    onSuccess: () => { editingCode.value = false },
    onError: (e) => { Swal.fire({ icon: 'error', title: 'Could not save code', text: Object.values(e).flat().join(' ') }) },
    onFinish: () => { codeSaving.value = false },
  })
}

// ── List + filters ────────────────────────────────────────────────────────
const filter = ref('all')

const isReturned = (i) => i.status === 'draft' && !!i.return_reason

const counts = computed(() => ({
  all: props.issuances.length,
  draft: props.issuances.filter((i) => i.status === 'draft').length,
  pending_approval: props.issuances.filter((i) => i.status === 'pending_approval').length,
  released: props.issuances.filter((i) => i.status === 'released').length,
  returned: props.issuances.filter(isReturned).length,
}))

const filterChips = computed(() => [
  { key: 'all', label: 'All' },
  { key: 'draft', label: 'Drafts' },
  { key: 'pending_approval', label: 'Pending OCD' },
  { key: 'released', label: 'Released' },
  { key: 'returned', label: 'Returned' },
])

const filtered = computed(() => props.issuances.filter((i) => {
  if (filter.value === 'all') return true
  if (filter.value === 'returned') return isReturned(i)
  return i.status === filter.value
}))

function typeMode(code) {
  return props.types.find((t) => t.code === code)?.mode ?? null
}
function modeOf(i) {
  return i.approval_mode ?? typeMode(i.type)
}
function statusMeta(i) {
  if (isReturned(i)) return { label: 'Returned', color: 'red' }
  return ISSUANCE_STATUS[i.status] ?? { label: i.status, color: 'slate' }
}
function dateOf(i) {
  if (i.status === 'released') return `Released ${formatDate(i.released_at)}`
  if (i.status === 'pending_approval') return `Submitted ${formatDate(i.submitted_at)}`
  return `Created ${formatDate(i.created_at)}`
}
function creatorName(i) {
  return typeof i.created_by === 'object' ? i.created_by?.name : i.created_by
}

// ── Sign & submit ─────────────────────────────────────────────────────────
const signTarget = ref(null)
const signing = ref(false)

function signLabel(i) {
  return modeOf(i) === 'direct' ? 'Sign & Release' : 'Sign & Submit to OCD'
}

function startSign(i) {
  signTarget.value = i
}

function onSignConfirm(pin) {
  const target = signTarget.value
  if (!target) return
  signing.value = true
  router.post(route('pm-committees.issuances.submit', [props.committee.id, target.id]), { pin }, {
    preserveScroll: true,
    onSuccess: () => { signTarget.value = null },
    onError: (e) => {
      signTarget.value = null
      Swal.fire({ icon: 'error', title: 'Could not sign', text: e.pin ?? Object.values(e).flat().join(' ') })
    },
    onFinish: () => { signing.value = false },
  })
}

async function deleteDraft(i) {
  if (!(await confirmDelete(`Delete draft "${i.title}"? This cannot be undone.`))) return
  router.delete(route('pm-committees.issuances.destroy', [props.committee.id, i.id]), { preserveScroll: true })
}

// ── Types manager ─────────────────────────────────────────────────────────
const showTypeModal = ref(false)
const editingType = ref(null) // type object when editing, null when adding
const typeSaving = ref(false)
const typeErrors = ref({})
const typeForm = ref({ code: '', label: '', description: '', series_padding: 3, is_active: true })

function openAddType() {
  editingType.value = null
  typeForm.value = { code: '', label: '', description: '', series_padding: 3, is_active: true }
  typeErrors.value = {}
  showTypeModal.value = true
}

function openEditType(t) {
  editingType.value = t
  typeForm.value = {
    code: t.code,
    label: t.label,
    description: t.description ?? '',
    series_padding: t.series_padding ?? 3,
    is_active: !!t.is_active,
  }
  typeErrors.value = {}
  showTypeModal.value = true
}

function onTypeCodeInput(e) {
  typeForm.value.code = e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8)
}

const typeFormValid = computed(() => {
  const f = typeForm.value
  const padOk = Number(f.series_padding) >= 1 && Number(f.series_padding) <= 6
  if (!f.label.trim() || !padOk) return false
  return editingType.value ? true : CODE_RE.test(f.code)
})

function saveType() {
  if (!typeFormValid.value) return
  typeSaving.value = true
  typeErrors.value = {}
  const f = typeForm.value
  const opts = {
    preserveScroll: true,
    onSuccess: () => { showTypeModal.value = false },
    onError: (e) => { typeErrors.value = e },
    onFinish: () => { typeSaving.value = false },
  }
  if (editingType.value) {
    router.put(route('pm-committees.issuance-types.update', [props.committee.id, editingType.value.code]), {
      label: f.label, description: f.description || null,
      series_padding: Number(f.series_padding), is_active: f.is_active,
    }, opts)
  } else {
    router.post(route('pm-committees.issuance-types.store', props.committee.id), {
      code: f.code, label: f.label, description: f.description || null,
      series_padding: Number(f.series_padding),
    }, opts)
  }
}

async function deleteType(t) {
  if (!(await confirmDelete(`Delete type "${t.label}" (${t.code})?`))) return
  router.delete(route('pm-committees.issuance-types.destroy', [props.committee.id, t.code]), { preserveScroll: true })
}
</script>

<template>
  <div class="space-y-6">

    <!-- ── Issuance code setup / chip ──────────────────────────────────── -->
    <AppCard v-if="!codeSet" title="Set up committee issuances">
      <div class="space-y-3 text-sm text-slate-600">
        <p>
          The <strong>issuance code</strong> is a short prefix (2–8 letters or digits) printed on every control number this
          committee issues, for example <span class="font-mono text-indigo-700">PSC-MEMO-{{ previewYear }}-{{ previewMonth }}-001</span>.
        </p>
        <template v-if="canManageTypes">
          <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-56">
              <label class="app-label">Issuance code</label>
              <input :value="codeInput" @input="onCodeInput" maxlength="8" placeholder="e.g. PSC"
                class="app-input font-mono uppercase" @keyup.enter="saveCode" />
            </div>
            <AppButton :disabled="!codeValid || codeSaving" :loading="codeSaving" @click="saveCode">Save code</AppButton>
          </div>
          <p class="text-xs text-slate-500">
            Preview: <span class="font-mono font-semibold text-slate-700">{{ previewNumber }}</span>
            <span v-if="codeInput && !codeValid" class="text-danger-600"> · Use 2–8 characters, A–Z and 0–9 only.</span>
          </p>
        </template>
        <p v-else class="rounded-lg bg-slate-50 border border-slate-200 px-3 py-2 text-xs text-slate-500">
          The chair needs to set the issuance code before this committee can issue documents.
        </p>
      </div>
    </AppCard>

    <!-- ── Issuance list ────────────────────────────────────────────────── -->
    <AppCard title="Committee issuances" :padded="false">
      <template #header>
        <div class="flex flex-wrap items-center gap-2">
          <template v-if="codeSet">
            <span class="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-mono font-semibold text-indigo-700">
              {{ issuanceCode }}
            </span>
            <template v-if="!editingCode">
              <button v-if="canManageTypes && issuances.length === 0" type="button"
                class="inline-flex items-center gap-1 text-xs text-indigo-600 hover:text-indigo-800" @click="startEditCode">
                <PencilIcon class="h-3.5 w-3.5" /> Edit code
              </button>
              <span v-else-if="issuances.length > 0" class="inline-flex items-center gap-1 text-[11px] text-slate-400"
                title="The code is printed on issued control numbers">
                <LockClosedIcon class="h-3.5 w-3.5" /> Locked: printed on issued control numbers
              </span>
            </template>
            <template v-else>
              <input :value="codeInput" @input="onCodeInput" maxlength="8"
                class="app-input !w-28 font-mono uppercase" @keyup.enter="saveCode" />
              <AppButton size="sm" :disabled="!codeValid || codeSaving" :loading="codeSaving" @click="saveCode">Save</AppButton>
              <AppButton size="sm" variant="secondary" @click="editingCode = false">Cancel</AppButton>
            </template>
          </template>
          <AppButton v-if="canDraft && codeSet && !revoked" as="link"
            :href="route('pm-committees.issuances.create', committee.id)">
            <PlusIcon class="h-4 w-4" /> New issuance
          </AppButton>
        </div>
      </template>

      <div class="px-5 pt-4 flex flex-wrap gap-2">
        <button v-for="c in filterChips" :key="c.key" type="button" @click="filter = c.key"
          class="rounded-full px-3 py-1 text-xs font-medium border transition-colors"
          :class="filter === c.key
            ? 'bg-indigo-600 border-indigo-600 text-white'
            : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'">
          {{ c.label }} <span class="opacity-75">({{ counts[c.key] }})</span>
        </button>
      </div>

      <div v-if="filtered.length === 0" class="p-5">
        <EmptyState :icon="DocumentTextIcon" title="No issuances yet"
          :subtitle="codeSet ? 'Issuances created for this committee will appear here.' : 'Set the issuance code to start issuing.'" />
      </div>

      <div v-else class="overflow-x-auto mt-3">
        <table v-stack-table class="min-w-full divide-y divide-slate-100">
          <thead class="bg-slate-50">
            <tr>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Control No.</th>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Title</th>
              <th class="hidden md:table-cell px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Type</th>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Status</th>
              <th class="hidden lg:table-cell px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Date / By</th>
              <th class="px-3 py-2.5"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white">
            <tr v-for="i in filtered" :key="i.id" class="hover:bg-slate-50/60 align-top">
              <td class="px-4 py-3">
                <span class="font-mono text-xs font-bold text-indigo-700">{{ i.control_number || '—' }}</span>
              </td>
              <td class="px-4 py-3 max-w-xs">
                <Link :href="route('issuances.show', i.id)" class="text-sm font-medium text-slate-800 hover:text-indigo-700">
                  {{ i.title }}
                </Link>
                <p v-if="isReturned(i)" class="mt-1 text-xs text-danger-600" :title="i.return_reason">
                  Returned: {{ i.return_reason }}
                </p>
              </td>
              <td class="hidden md:table-cell px-4 py-3">
                <div class="flex flex-wrap items-center gap-1">
                  <AppBadge color="indigo">{{ i.type_label ?? i.type }}</AppBadge>
                  <AppBadge v-if="modeOf(i)" :key="modeOf(i)" :color="ISSUANCE_MODE[modeOf(i)]?.color ?? 'slate'">
                    {{ ISSUANCE_MODE[modeOf(i)]?.label ?? modeOf(i) }}
                  </AppBadge>
                </div>
              </td>
              <td class="px-4 py-3">
                <AppBadge :key="statusMeta(i).label" :color="statusMeta(i).color" :title="isReturned(i) ? i.return_reason : null">
                  {{ statusMeta(i).label }}
                </AppBadge>
              </td>
              <td class="hidden lg:table-cell px-4 py-3 text-xs text-slate-500">
                <p>{{ dateOf(i) }}</p>
                <p v-if="creatorName(i)" class="text-slate-400">by {{ creatorName(i) }}</p>
              </td>
              <td class="px-3 py-3">
                <div class="flex items-center justify-end gap-1">
                  <AppIconButton label="View" @click="router.visit(route('issuances.show', i.id))">
                    <EyeIcon class="h-4 w-4" />
                  </AppIconButton>
                  <template v-if="i.status === 'draft'">
                    <AppIconButton v-if="canDraft && !revoked" label="Edit"
                      @click="router.visit(route('pm-committees.issuances.edit', [committee.id, i.id]))">
                      <PencilSquareIcon class="h-4 w-4" />
                    </AppIconButton>
                    <AppButton v-if="canSign && !revoked" size="sm" @click="startSign(i)">
                      <FingerPrintIcon class="h-4 w-4" /> {{ signLabel(i) }}
                    </AppButton>
                    <AppIconButton v-if="canDraft && !revoked" label="Delete draft" variant="danger" @click="deleteDraft(i)">
                      <TrashIcon class="h-4 w-4" />
                    </AppIconButton>
                  </template>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </AppCard>

    <!-- ── Issuance types ───────────────────────────────────────────────── -->
    <AppCard title="Issuance types">
      <template #header>
        <AppButton v-if="canManageTypes && codeSet && !revoked" size="sm" @click="openAddType">
          <PlusIcon class="h-4 w-4" /> Add type
        </AppButton>
      </template>

      <p class="mb-3 text-xs text-slate-500">
        New committee types go to OCD for approval before release. OCD can change this in Issuances → Settings.
      </p>

      <div v-if="types.length === 0" class="text-sm text-slate-400">No issuance types available.</div>
      <div v-else class="overflow-x-auto">
        <table v-stack-table class="min-w-full divide-y divide-slate-100">
          <thead>
            <tr>
              <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Code</th>
              <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Label</th>
              <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Release</th>
              <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Scope</th>
              <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">State</th>
              <th v-if="canManageTypes" class="px-3 py-2"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="t in types" :key="t.code">
              <td class="px-3 py-2.5"><span class="font-mono text-xs font-bold text-indigo-700">{{ t.code }}</span></td>
              <td class="px-3 py-2.5">
                <p class="text-sm font-medium text-slate-800">{{ t.label }}</p>
                <p v-if="t.description" class="text-xs text-slate-400">{{ t.description }}</p>
              </td>
              <td class="px-3 py-2.5">
                <AppBadge :key="t.mode" :color="ISSUANCE_MODE[t.mode]?.color ?? 'slate'">{{ ISSUANCE_MODE[t.mode]?.label ?? t.mode }}</AppBadge>
              </td>
              <td class="px-3 py-2.5">
                <AppBadge :color="t.owned ? 'purple' : 'slate'">{{ t.owned ? 'Committee-defined' : 'Campus-wide (OCD)' }}</AppBadge>
              </td>
              <td class="px-3 py-2.5">
                <AppBadge :key="String(t.is_active)" :color="t.is_active ? 'green' : 'slate'">{{ t.is_active ? 'Active' : 'Inactive' }}</AppBadge>
              </td>
              <td v-if="canManageTypes" class="px-3 py-2.5">
                <div v-if="t.owned" class="flex items-center justify-end gap-1">
                  <AppIconButton label="Edit type" @click="openEditType(t)"><PencilIcon class="h-4 w-4" /></AppIconButton>
                  <AppIconButton :label="t.in_use ? 'In use — cannot delete' : 'Delete type'" variant="danger"
                    :disabled="t.in_use" @click="deleteType(t)">
                    <TrashIcon class="h-4 w-4" />
                  </AppIconButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </AppCard>

    <!-- Add / edit type modal -->
    <AppModal :show="showTypeModal" :title="editingType ? 'Edit issuance type' : 'Add issuance type'" size="md"
      @close="showTypeModal = false">
      <div class="space-y-4">
        <div v-if="!editingType">
          <label class="app-label">Code <span class="text-danger-600">*</span></label>
          <input :value="typeForm.code" @input="onTypeCodeInput" maxlength="8" placeholder="e.g. RES"
            class="app-input font-mono uppercase" />
          <p class="mt-1 text-xs text-slate-400">
            Stored as <span class="font-mono">{{ issuanceCode }}.{{ typeForm.code || 'CODE' }}</span> · 2–8 characters, A–Z and 0–9
          </p>
          <p v-if="typeErrors.code" class="mt-1 text-xs text-danger-600">{{ typeErrors.code }}</p>
        </div>
        <p v-else class="text-xs text-slate-500">Code: <span class="font-mono font-semibold">{{ editingType.code }}</span></p>

        <AppInput v-model="typeForm.label" label="Label" :required="true" :error="typeErrors.label" maxlength="100" />
        <AppTextarea v-model="typeForm.description" label="Description" :rows="2" :error="typeErrors.description" />
        <div>
          <label class="app-label">Series padding (1–6)</label>
          <input v-model.number="typeForm.series_padding" type="number" min="1" max="6" class="app-input !w-24" />
          <p v-if="typeErrors.series_padding" class="mt-1 text-xs text-danger-600">{{ typeErrors.series_padding }}</p>
        </div>
        <label v-if="editingType" class="flex items-center gap-2 text-sm text-slate-700">
          <input type="checkbox" v-model="typeForm.is_active" :disabled="editingType.in_use && typeForm.is_active"
            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          Active
          <span v-if="editingType.in_use" class="text-xs text-slate-400">(cannot deactivate: in use)</span>
        </label>
        <p v-if="!editingType" class="rounded-lg bg-warning-50 px-3 py-2 text-xs text-warning-700">
          New committee types go to OCD for approval before release. OCD can change this in Issuances → Settings.
        </p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showTypeModal = false">Cancel</AppButton>
        <AppButton :disabled="!typeFormValid || typeSaving" :loading="typeSaving" @click="saveType">
          {{ editingType ? 'Save changes' : 'Add type' }}
        </AppButton>
      </template>
    </AppModal>

    <!-- PIN -->
    <DigitalSignaturePin
      v-if="signTarget"
      :show="!!signTarget"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      :loading="signing"
      :confirm-label="signLabel(signTarget)"
      @cancel="signTarget = null"
      @confirm="onSignConfirm"
    />
  </div>
</template>
