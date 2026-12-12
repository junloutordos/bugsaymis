<script setup>
// SWR-2026-0086 / 0087: the Activity Proposal (PSHS-00-F-DSA-01) and Activity Report (PSHS-00-F-DSA-06) of one activity.
// Sections follow the printed form; totals shown here are only a preview, the server computes the real ones.
import { computed, reactive, ref, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppModal from '@/Components/AppModal.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AlpRichField from '../Partials/AlpRichField.vue'
import { plainLength } from '@/Utils/alpRichText'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { CheckIcon, DocumentArrowDownIcon, ExclamationTriangleIcon, PhotoIcon, PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show: Boolean,
  cycleId: { type: Number, required: true },
  activity: { type: Object, default: null },
  kind: { type: String, default: 'proposal' }, // proposal | report
})
const emit = defineEmits(['close', 'saved', 'sign'])
const { showError } = useErrorHandler()

const loading = ref(false)
const saving = ref(false)
const payload = ref(null)
const errors = ref({})
const form = reactive({})
const uploading = ref(false)

const isProposal = computed(() => props.kind === 'proposal')
const editable = computed(() => !!payload.value?.can_edit && !payload.value.locked && !payload.value.blocked_reason && payload.value.status !== 'approved')
const signedAny = computed(() => (payload.value?.chain || []).some(s => s.state === 'signed'))

const blankRows = {
  participants: () => ({ group: '', male: 0, female: 0 }),
  budget: () => ({ item: '', quantity: 1, pshs: 0, other: 0, remarks: '' }),
  materials: () => ({ item: '', purpose: '' }),
  personnel: () => ({ name: '', involvement: '' }),
  risks: () => ({ hazard: '', impact: '', mitigation: '' }),
}

const load = async () => {
  if (!props.show || !props.activity) return
  loading.value = true
  errors.value = {}
  payload.value = null
  try {
    const { data } = await axios.get(route('alp.activity-forms.show', [props.cycleId, props.activity.id, props.kind]))
    payload.value = data
    Object.keys(form).forEach(k => delete form[k])
    const copy = JSON.parse(JSON.stringify(data.data || {}))
    Object.assign(form, copy)
    ;['participants', 'budget', 'materials', 'personnel', 'risks', 'photos'].forEach(k => { if (!Array.isArray(form[k])) form[k] = [] })
    if (isProposal.value && !form.participants.length) form.participants.push(blankRows.participants())
    if (isProposal.value && !form.risks.length) form.risks.push(blankRows.risks())
  } catch (err) {
    showError(err, { fallback: 'Could not open the form.' })
    emit('close')
  } finally {
    loading.value = false
  }
}
watch(() => [props.show, props.activity?.id, props.kind], load, { immediate: true })

const addRow = (key) => form[key].push(blankRows[key]())
const removeRow = (key, i) => form[key].splice(i, 1)

const num = (v) => Number(v) || 0
const money = (v) => num(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const participantTotals = computed(() => ({
  male: form.participants?.reduce((a, r) => a + num(r.male), 0) || 0,
  female: form.participants?.reduce((a, r) => a + num(r.female), 0) || 0,
}))
const budgetTotals = computed(() => {
  const pshs = form.budget?.reduce((a, r) => a + num(r.pshs), 0) || 0
  const other = form.budget?.reduce((a, r) => a + num(r.other), 0) || 0
  return { pshs, other, total: pshs + other }
})
const asksForFunds = computed(() => budgetTotals.value.total > 0)

// The chain as the form will run: the fund certification only counts when money is asked for.
const chain = computed(() => (payload.value?.chain || []).filter(s => !s.conditional || asksForFunds.value || payload.value.status !== 'new'))

const err = (key) => errors.value[`data.${key}`] || null
const fieldClass = 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/25 disabled:bg-slate-50 disabled:text-slate-500'
const sectionClass = 'rounded-xl border border-slate-200 bg-white p-4 sm:p-5'
const headingClass = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'

const save = async (status) => {
  if (status === 'submitted') {
    const { isConfirmed } = await Swal.fire({
      title: 'Send for signing?',
      text: isProposal.value
        ? 'The club President signs first, then you and the rest of the chain. You can still edit until the ALP Coordinator signs, but editing voids the signatures already given.'
        : 'The club President signs first, then you and the rest of the chain. You can still edit until the ALP Coordinator signs.',
      icon: 'question', showCancelButton: true, confirmButtonText: 'Send for signing',
    })
    if (!isConfirmed) return
  }
  saving.value = true
  errors.value = {}
  try {
    const { data } = await axios.post(route('alp.activity-forms.store', [props.cycleId, props.activity.id, props.kind]), { status, data: form })
    payload.value = data
    Swal.fire({ icon: 'success', title: data.message, timer: 1600, showConfirmButton: false })
    emit('saved')
    if (status === 'submitted') emit('close')
  } catch (e) {
    if (e.response?.status === 422 && e.response.data?.errors) {
      errors.value = Object.fromEntries(Object.entries(e.response.data.errors).map(([k, v]) => [k, v[0]]))
      Swal.fire('Please check the form', Object.values(errors.value)[0], 'warning')
    } else {
      showError(e, { fallback: 'Could not save the form.' })
    }
  } finally {
    saving.value = false
  }
}

const sign = () => emit('sign', { label: `Sign ${payload.value.title.toLowerCase()}`, url: route('alp.reports.approve', [props.cycleId, payload.value.report_id]) })

// ── Snapshots (report): resized in the browser, sent as base64 JSON (Cloudflare blocks multipart) ──
const resize = (file) => new Promise((resolve, reject) => {
  const reader = new FileReader()
  reader.onerror = () => reject(new Error('Could not read the picture.'))
  reader.onload = () => {
    const img = new Image()
    img.onerror = () => reject(new Error('That file is not a picture.'))
    img.onload = () => {
      const scale = Math.min(1, 1600 / Math.max(img.width, img.height))
      const canvas = document.createElement('canvas')
      canvas.width = Math.round(img.width * scale)
      canvas.height = Math.round(img.height * scale)
      canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height)
      resolve(canvas.toDataURL('image/jpeg', 0.85))
    }
    img.src = reader.result
  }
  reader.readAsDataURL(file)
})
const addPhotos = async (event) => {
  const files = [...(event.target.files || [])]
  event.target.value = ''
  const room = (payload.value.limits.photos) - form.photos.length
  if (files.length > room) Swal.fire('Too many pictures', `A report holds up to ${payload.value.limits.photos} snapshots.`, 'info')
  uploading.value = true
  try {
    for (const file of files.slice(0, Math.max(0, room))) {
      const dataUri = await resize(file)
      const { data } = await axios.post(route('alp.activity-forms.photo', [props.cycleId, props.activity.id]), { photo_base64: dataUri })
      form.photos.push({ file_id: data.file_id, caption: '' })
    }
  } catch (e) {
    showError(e, { fallback: 'Could not upload the picture.' })
  } finally {
    uploading.value = false
  }
}
const photoUrl = (fileId) => route('alp.activity-forms.photo.show', [props.cycleId, fileId])

const statusColor = (s) => ({ approved: 'green', submitted: 'amber', returned: 'red', draft: 'slate', new: 'slate' }[s] || 'slate')
const statusLabel = (s) => ({ new: 'Not started', draft: 'Draft', submitted: 'Out for signing', returned: 'Returned', approved: 'Approved' }[s] || s)
const stepClass = (step) => step.state === 'signed' ? 'bg-success-100 text-success-700 ring-success-100' : step.state === 'next' && payload.value.status === 'submitted' ? 'bg-warning-100 text-warning-700 ring-warning-100' : 'bg-slate-100 text-slate-500 ring-slate-200'
const signedOn = (v) => v ? new Date(v).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' }) : null
</script>

<template>
  <AppModal :show="show" size="4xl" :title="payload?.title || (isProposal ? 'Activity Proposal' : 'Activity Report')" :subtitle="activity?.title" body-class="bg-slate-50/50 px-4 py-4 sm:px-6 sm:py-5" @close="emit('close')">
    <div v-if="loading || !payload" class="space-y-3" aria-busy="true">
      <div class="h-16 animate-pulse rounded-xl bg-slate-100" />
      <div class="h-40 animate-pulse rounded-xl bg-slate-100" />
      <div class="h-40 animate-pulse rounded-xl bg-slate-100" />
    </div>

    <div v-else class="space-y-4">
      <!-- Identity strip -->
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <div>
          <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ isProposal ? 'AP No.' : 'AR No.' }}</p>
          <p class="font-heading text-sm font-semibold text-slate-800">{{ payload.form_no || 'Assigned when you save' }}</p>
        </div>
        <AppBadge :color="statusColor(payload.status)">{{ statusLabel(payload.status) }}</AppBadge>
        <span class="text-xs text-slate-400">{{ payload.form_code }}</span>
        <AppButton v-if="payload.pdf_url" as="a" :href="payload.pdf_url" target="_blank" size="sm" variant="secondary" class="ml-auto">
          <DocumentArrowDownIcon class="h-4 w-4" /> Preview PDF
        </AppButton>
      </div>

      <!-- Banners -->
      <div v-if="payload.return_reason" class="flex gap-3 rounded-xl border border-danger-100 bg-danger-50 p-3.5 text-sm text-danger-700" role="alert">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0" />
        <div><p class="font-medium">Returned for revision</p><p class="mt-0.5 text-danger-700/90">{{ payload.return_reason }}</p></div>
      </div>
      <div v-if="payload.blocked_reason" class="flex gap-3 rounded-xl border border-warning-100 bg-warning-50 p-3.5 text-sm text-warning-700" role="status">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0" />
        <p>{{ payload.blocked_reason }}</p>
      </div>
      <p v-else-if="payload.locked && payload.status !== 'approved'" class="rounded-xl border border-slate-200 bg-white p-3.5 text-sm text-slate-600">The ALP Coordinator has signed, so this form can no longer be changed.</p>
      <p v-else-if="editable && signedAny" class="rounded-xl border border-warning-100 bg-warning-50 p-3.5 text-sm text-warning-700">Someone has already signed this form. Saving changes voids those signatures and they sign again.</p>

      <!-- Signing progress -->
      <div :class="sectionClass">
        <p :class="headingClass">Signatures, in order</p>
        <ol class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
          <li v-for="(step, i) in chain" :key="step.stage" class="flex items-start gap-2.5 rounded-lg border border-slate-100 bg-slate-50/60 p-2.5" :class="step.conditional && payload.status === 'new' ? 'opacity-60' : ''">
            <span :class="['mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold ring-1', stepClass(step)]">
              <CheckIcon v-if="step.state === 'signed'" class="h-3.5 w-3.5" />
              <template v-else>{{ i + 1 }}</template>
            </span>
            <div class="min-w-0">
              <p class="text-xs font-medium text-slate-700">{{ step.label }}</p>
              <p class="truncate text-[11px] text-slate-500">
                <template v-if="step.state === 'signed'">Signed {{ signedOn(step.signed_at) }}</template>
                <template v-else-if="step.state === 'next' && payload.status === 'submitted'">{{ step.name || 'No one assigned' }} · their turn</template>
                <template v-else-if="step.name">{{ step.name }}</template>
                <template v-else-if="step.conditional">Only if funds are requested</template>
                <template v-else>Waiting</template>
              </p>
            </div>
          </li>
        </ol>
      </div>

      <!-- ═══ PROPOSAL ═══ -->
      <template v-if="isProposal">
        <div :class="sectionClass">
          <p :class="headingClass">Activity</p>
          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <AppInput v-model="form.title" :disabled="!editable" :error="err('title')" label="Title of activity" required maxlength="255" class="sm:col-span-2" />
            <AppSelect v-model="form.category" :disabled="!editable" :show-blank="false" label="Activity category (AP number prefix)">
              <option value="EC">EC · Extra-curricular</option>
              <option value="CC">CC · Co-curricular / Community</option>
            </AppSelect>
            <AppInput v-model="form.venue" :disabled="!editable" :error="err('venue')" label="Venue" required maxlength="255" />
            <AppInput v-model="form.schedule" :disabled="!editable" :error="err('schedule')" label="Duration and schedule" required maxlength="255" class="sm:col-span-2" />
          </div>
        </div>

        <div :class="sectionClass">
          <div class="flex items-baseline justify-between gap-3"><p :class="headingClass">Rationale <span class="text-red-500">*</span></p><span class="text-[11px] text-slate-400">{{ plainLength(form.rationale) }} / {{ payload.limits.rich }}</span></div>
          <AlpRichField v-model="form.rationale" :disabled="!editable" :invalid="!!err('rationale')" class="mt-2" />
          <p v-if="err('rationale')" class="mt-1.5 text-xs text-red-500">{{ err('rationale') }}</p>
          <div class="mt-4 flex items-baseline justify-between gap-3"><p :class="headingClass">Brief description of activity <span class="text-red-500">*</span></p><span class="text-[11px] text-slate-400">{{ plainLength(form.description) }} / {{ payload.limits.rich }}</span></div>
          <AlpRichField v-model="form.description" :disabled="!editable" :invalid="!!err('description')" class="mt-2" />
          <p v-if="err('description')" class="mt-1.5 text-xs text-red-500">{{ err('description') }}</p>
        </div>

        <div :class="sectionClass">
          <div class="flex items-center justify-between gap-3">
            <div><p :class="headingClass">Intended participants</p><p class="mt-0.5 text-xs text-slate-500">Specify the number of male and female participants. Starts from the club's active roster.</p></div>
            <AppButton v-if="editable" size="sm" variant="secondary" class="shrink-0 whitespace-nowrap" @click="addRow('participants')"><PlusIcon class="h-4 w-4" /> Add row</AppButton>
          </div>
          <div class="mt-3 hidden grid-cols-12 gap-2 px-1 text-[11px] font-semibold uppercase tracking-wide text-slate-400 sm:grid"><span class="col-span-6">Participants</span><span class="col-span-2">Male</span><span class="col-span-2">Female</span><span class="col-span-2">Total</span></div>
          <div class="mt-2 space-y-2">
            <div v-for="(row, i) in form.participants" :key="i" class="grid grid-cols-6 items-center gap-2 rounded-lg border border-slate-100 p-2 sm:grid-cols-12 sm:border-0 sm:p-0">
              <input v-model="row.group" :disabled="!editable" aria-label="Participant group" placeholder="e.g. ALP members, Grade 8 students" maxlength="120" :class="[fieldClass, 'col-span-6']" />
              <input v-model.number="row.male" :disabled="!editable" aria-label="Male" type="number" min="0" :class="[fieldClass, 'col-span-2']" />
              <input v-model.number="row.female" :disabled="!editable" aria-label="Female" type="number" min="0" :class="[fieldClass, 'col-span-2']" />
              <span class="col-span-1 px-1 text-sm font-medium text-slate-700 sm:col-span-1">{{ num(row.male) + num(row.female) }}</span>
              <button v-if="editable" type="button" class="col-span-1 justify-self-end rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-danger-600" aria-label="Remove row" @click="removeRow('participants', i)"><TrashIcon class="h-4 w-4" /></button>
            </div>
          </div>
          <div class="mt-3 grid grid-cols-12 gap-2 border-t border-slate-100 pt-3 text-sm font-semibold text-slate-800"><span class="col-span-6">Total</span><span class="col-span-2 px-3">{{ participantTotals.male }}</span><span class="col-span-2 px-3">{{ participantTotals.female }}</span><span class="col-span-2 px-1">{{ participantTotals.male + participantTotals.female }}</span></div>
          <p v-if="err('participants')" class="mt-1.5 text-xs text-red-500">{{ err('participants') }}</p>
        </div>

        <div :class="sectionClass">
          <div class="flex items-center justify-between gap-3">
            <div><p :class="headingClass">Budgetary requirement</p><p class="mt-0.5 text-xs text-slate-500">Leave empty if the activity needs no funds. Asking for funds adds the Certificate of Availability of Fund (Accountant, Budget Officer, FAD Chief) to the signatures.</p></div>
            <AppButton v-if="editable" size="sm" variant="secondary" class="shrink-0 whitespace-nowrap" @click="addRow('budget')"><PlusIcon class="h-4 w-4" /> Add item</AppButton>
          </div>
          <div class="mt-3 hidden grid-cols-12 gap-2 px-1 text-[11px] font-semibold uppercase tracking-wide text-slate-400 sm:grid"><span class="col-span-4">Item</span><span class="col-span-1">Qty</span><span class="col-span-2">PSHS</span><span class="col-span-2">Other sources*</span><span class="col-span-2">Total</span></div>
          <div class="mt-2 space-y-2">
            <div v-for="(row, i) in form.budget" :key="i" class="grid grid-cols-6 items-center gap-2 rounded-lg border border-slate-100 p-2 sm:grid-cols-12 sm:border-0 sm:p-0">
              <input v-model="row.item" :disabled="!editable" aria-label="Item" placeholder="Item" maxlength="200" :class="[fieldClass, 'col-span-6 sm:col-span-4']" />
              <input v-model.number="row.quantity" :disabled="!editable" aria-label="Quantity" type="number" min="0" :class="[fieldClass, 'col-span-2 sm:col-span-1']" />
              <input v-model.number="row.pshs" :disabled="!editable" aria-label="PSHS funds" type="number" min="0" step="0.01" placeholder="PSHS" :class="[fieldClass, 'col-span-2']" />
              <input v-model.number="row.other" :disabled="!editable" aria-label="Other sources" type="number" min="0" step="0.01" placeholder="Other" :class="[fieldClass, 'col-span-2']" />
              <span class="col-span-5 px-1 text-sm font-medium text-slate-700 sm:col-span-2">₱{{ money(num(row.pshs) + num(row.other)) }}</span>
              <button v-if="editable" type="button" class="col-span-1 justify-self-end rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-danger-600" aria-label="Remove item" @click="removeRow('budget', i)"><TrashIcon class="h-4 w-4" /></button>
              <input v-model="row.remarks" :disabled="!editable" aria-label="Remarks" placeholder="Remarks (optional)" maxlength="200" :class="[fieldClass, 'col-span-6 sm:col-span-12']" />
            </div>
          </div>
          <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-sm">
            <span class="font-semibold text-slate-800">Total ₱{{ money(budgetTotals.total) }}</span>
            <span class="text-xs text-slate-500">PSHS ₱{{ money(budgetTotals.pshs) }} · Other ₱{{ money(budgetTotals.other) }}</span>
            <AppBadge :color="asksForFunds ? 'amber' : 'slate'">{{ asksForFunds ? 'Fund certification required' : 'No funds requested' }}</AppBadge>
          </div>
          <AppInput v-model="form.funds_note" :disabled="!editable" maxlength="500" label="* Note on outside funding or student contributions/collections" class="mt-4" />
        </div>

        <div :class="sectionClass">
          <div class="flex items-baseline justify-between gap-3"><p :class="headingClass">Target accomplishments <span class="text-red-500">*</span></p><span class="text-[11px] text-slate-400">{{ plainLength(form.target_accomplishments) }} / {{ payload.limits.rich }}</span></div>
          <AlpRichField v-model="form.target_accomplishments" :disabled="!editable" :invalid="!!err('target_accomplishments')" class="mt-2" />
          <p v-if="err('target_accomplishments')" class="mt-1.5 text-xs text-red-500">{{ err('target_accomplishments') }}</p>
        </div>

        <div :class="sectionClass">
          <p :class="headingClass">Other school resources needed</p>
          <div class="mt-3 grid gap-5 lg:grid-cols-2">
            <div>
              <div class="flex items-center justify-between"><p class="text-xs font-medium text-slate-600">Materials</p><AppButton v-if="editable" size="sm" variant="ghost" @click="addRow('materials')"><PlusIcon class="h-4 w-4" /> Add</AppButton></div>
              <div class="mt-2 space-y-2">
                <div v-for="(row, i) in form.materials" :key="i" class="grid grid-cols-[1fr_1fr_auto] items-center gap-2">
                  <input v-model="row.item" :disabled="!editable" aria-label="Material" placeholder="Material" maxlength="200" :class="fieldClass" />
                  <input v-model="row.purpose" :disabled="!editable" aria-label="Purpose" placeholder="Purpose" maxlength="200" :class="fieldClass" />
                  <button v-if="editable" type="button" class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-danger-600" aria-label="Remove material" @click="removeRow('materials', i)"><TrashIcon class="h-4 w-4" /></button>
                </div>
                <p v-if="!form.materials.length" class="text-xs text-slate-400">None listed.</p>
              </div>
            </div>
            <div>
              <div class="flex items-center justify-between"><p class="text-xs font-medium text-slate-600">Personnel</p><AppButton v-if="editable" size="sm" variant="ghost" @click="addRow('personnel')"><PlusIcon class="h-4 w-4" /> Add</AppButton></div>
              <div class="mt-2 space-y-2">
                <div v-for="(row, i) in form.personnel" :key="i" class="grid grid-cols-[1fr_1fr_auto] items-center gap-2">
                  <input v-model="row.name" :disabled="!editable" aria-label="Personnel" placeholder="Personnel" maxlength="200" :class="fieldClass" />
                  <input v-model="row.involvement" :disabled="!editable" aria-label="Involvement" placeholder="Involvement" maxlength="200" :class="fieldClass" />
                  <button v-if="editable" type="button" class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-danger-600" aria-label="Remove personnel" @click="removeRow('personnel', i)"><TrashIcon class="h-4 w-4" /></button>
                </div>
                <p v-if="!form.personnel.length" class="text-xs text-slate-400">None listed.</p>
              </div>
            </div>
          </div>
        </div>

        <div :class="sectionClass">
          <div class="flex items-center justify-between gap-3">
            <p :class="headingClass">Risk assessment and management plan <span class="text-red-500">*</span></p>
            <AppButton v-if="editable" size="sm" variant="secondary" class="shrink-0 whitespace-nowrap" @click="addRow('risks')"><PlusIcon class="h-4 w-4" /> Add row</AppButton>
          </div>
          <div class="mt-3 hidden grid-cols-12 gap-2 px-1 text-[11px] font-semibold uppercase tracking-wide text-slate-400 sm:grid"><span class="col-span-3">Potential hazard/risk</span><span class="col-span-3">Impact/consequence</span><span class="col-span-5">Management/mitigation plan</span></div>
          <div class="mt-2 space-y-2">
            <div v-for="(row, i) in form.risks" :key="i" class="grid grid-cols-12 items-start gap-2 rounded-lg border border-slate-100 p-2 sm:border-0 sm:p-0">
              <input v-model="row.hazard" :disabled="!editable" aria-label="Hazard or risk" placeholder="Hazard / risk" maxlength="300" :class="[fieldClass, 'col-span-12 sm:col-span-3']" />
              <input v-model="row.impact" :disabled="!editable" aria-label="Impact" placeholder="Impact / consequence" maxlength="300" :class="[fieldClass, 'col-span-12 sm:col-span-3']" />
              <input v-model="row.mitigation" :disabled="!editable" aria-label="Mitigation plan" placeholder="Mitigation plan" maxlength="500" :class="[fieldClass, 'col-span-10 sm:col-span-5']" />
              <button v-if="editable" type="button" class="col-span-2 justify-self-end rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-danger-600 sm:col-span-1" aria-label="Remove row" @click="removeRow('risks', i)"><TrashIcon class="h-4 w-4" /></button>
            </div>
          </div>
          <p v-if="err('risks')" class="mt-1.5 text-xs text-red-500">{{ err('risks') }}</p>
        </div>
      </template>

      <!-- ═══ REPORT ═══ -->
      <template v-else>
        <div :class="sectionClass">
          <p :class="headingClass">Activity</p>
          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <AppInput v-model="form.title" :disabled="!editable" :error="err('title')" label="Title of activity" required maxlength="255" class="sm:col-span-2" />
            <AppInput v-model="form.activity_date" :disabled="!editable" :error="err('activity_date')" label="Date of activity" required maxlength="255" />
            <div><p class="mb-1.5 text-xs font-medium text-slate-600">Proposal</p><p class="rounded-lg border border-slate-100 bg-slate-50 px-3 py-2 text-sm text-slate-600">{{ form.proposal_no || 'No proposal on file' }}</p></div>
          </div>
        </div>
        <div v-for="field in [{ key: 'highlights', label: 'Highlights of activity' }, { key: 'accomplishments', label: 'Specific accomplishment' }, { key: 'recommendations', label: 'Recommendations' }]" :key="field.key" :class="sectionClass">
          <div class="flex items-baseline justify-between gap-3"><p :class="headingClass">{{ field.label }} <span class="text-red-500">*</span></p><span class="text-[11px] text-slate-400">{{ plainLength(form[field.key]) }} / {{ payload.limits.rich }}</span></div>
          <AlpRichField v-model="form[field.key]" :disabled="!editable" :invalid="!!err(field.key)" class="mt-2" />
          <p v-if="err(field.key)" class="mt-1.5 text-xs text-red-500">{{ err(field.key) }}</p>
        </div>

        <div :class="sectionClass">
          <div class="flex items-center justify-between gap-3">
            <div><p :class="headingClass">Snapshots</p><p class="mt-0.5 text-xs text-slate-500">Up to {{ payload.limits.photos }} pictures. They are resized before they are sent.</p></div>
            <label v-if="editable && form.photos.length < payload.limits.photos" class="cursor-pointer">
              <input type="file" accept="image/jpeg,image/png" multiple class="sr-only" :disabled="uploading" @change="addPhotos" />
              <span class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50" :class="uploading ? 'opacity-60' : ''"><PhotoIcon class="h-4 w-4" /> {{ uploading ? 'Uploading…' : 'Add pictures' }}</span>
            </label>
          </div>
          <div v-if="form.photos.length" class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <figure v-for="(photo, i) in form.photos" :key="photo.file_id" class="overflow-hidden rounded-lg border border-slate-200 bg-white">
              <img :src="photoUrl(photo.file_id)" :alt="photo.caption || `Snapshot ${i + 1}`" class="h-36 w-full object-cover" loading="lazy" />
              <figcaption class="flex items-center gap-1 p-2">
                <input v-model="photo.caption" :disabled="!editable" aria-label="Caption" placeholder="Caption (optional)" maxlength="160" :class="[fieldClass, '!py-1.5 !text-xs']" />
                <button v-if="editable" type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-danger-600" aria-label="Remove picture" @click="form.photos.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
              </figcaption>
            </figure>
          </div>
          <p v-else class="mt-3 rounded-lg border border-dashed border-slate-200 p-4 text-center text-xs text-slate-400">No snapshots yet.</p>
        </div>
      </template>
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Close</AppButton>
      <template v-if="payload && editable">
        <AppButton variant="secondary" :loading="saving" @click="save('draft')">Save draft</AppButton>
        <AppButton :loading="saving" @click="save('submitted')">{{ payload.status === 'submitted' ? 'Save & resend for signing' : 'Send for signing' }}</AppButton>
      </template>
      <AppButton v-if="payload?.can_sign" variant="success" @click="sign">Sign</AppButton>
    </template>
  </AppModal>
</template>
