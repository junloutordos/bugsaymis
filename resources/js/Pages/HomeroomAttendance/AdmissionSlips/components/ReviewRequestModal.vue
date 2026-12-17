<script setup>
import { ref, computed, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import RegistrarSignBox from './RegistrarSignBox.vue'
import { formatDate } from './slipUi'

const props = defineProps({
  request: { type: Object, default: null },
  registrarSigner: { type: Object, required: true },
})
const emit = defineEmits(['close', 'done'])

const attachment = ref('')
const note = ref('')
const offense = ref('')
const submitting = ref(false)
const error = ref('')
const signNow = ref(false)
const signPin = ref('')
// One unit per run of consecutive school days (or per single date once split); each carries its own determination.
const units = ref([])

const canSignNow = computed(() => props.registrarSigner.isMe && props.registrarSigner.hasSignatureImage)

function makeUnit(keys, label, states = {}) {
  const dates = keys.map((k) => k.slice(-10))
  // A date another slip already covers needs no decision; the label shows what the system sees for it now.
  const resolved = keys.every((k) => states[k]?.resolved)
  const current = keys.map((k) => states[k]?.label).find(Boolean)
  return { id: keys[0], keys, from: dates[0], to: dates[dates.length - 1], days: keys.length, label: current ?? label, resolved, states, status: 'excused', reason: '', other: '', note: '' }
}

watch(() => props.request, (req) => {
  if (!req) return
  units.value = req.runs.map((r) => makeUnit(r.keys, r.label, r.states))
  attachment.value = req.attachment_type ?? ''
  note.value = ''
  offense.value = ''
  error.value = ''
  signNow.value = canSignNow.value
  signPin.value = ''
})

function splitUnit(unit) {
  const i = units.value.findIndex((u) => u.id === unit.id)
  units.value.splice(i, 1, ...unit.keys.map((k) => ({ ...makeUnit([k], unit.label, unit.states), status: unit.status, reason: unit.reason, other: unit.other, note: unit.note })))
}

function setAll(status) {
  units.value.forEach((u) => { if (!u.resolved) u.status = status })
}

const openUnits = computed(() => units.value.filter((u) => !u.resolved))
const approvedCount = computed(() => openUnits.value.filter((u) => u.status !== 'rejected').length)
const missingPin = computed(() => signNow.value && props.registrarSigner.hasPin && !signPin.value.trim())

// With every date already covered there is nothing to decide: approving just closes the request.
const invalid = computed(() => {
  if (!units.value.length) return true
  if (openUnits.value.length && approvedCount.value === 0) return true
  return openUnits.value.some((u) =>
    (u.status === 'unexcused' && (!u.reason || (u.reason === 'others' && !u.other.trim())))
    || (u.status === 'rejected' && !u.note.trim()))
})

function approve() {
  submitting.value = true
  const decisions = openUnits.value.flatMap((u) => u.keys.map((key) => (
    u.status === 'rejected'
      ? { key, action: 'reject', note: u.note.trim() }
      : {
          key, action: 'approve', excused_status: u.status,
          unexcused_reason: u.status === 'unexcused' ? u.reason : null,
          unexcused_reason_other: u.status === 'unexcused' && u.reason === 'others' ? u.other : null,
        }
  )))
  router.post(route('homeroom-attendance.admission-slip-requests.approve', props.request.id), {
    decisions,
    attachment_type: attachment.value || null,
    offense_count: openUnits.value.length === 1 && openUnits.value[0].days === 1 ? offense.value || null : null,
    note: note.value || null,
    sign_now: signNow.value && openUnits.value.length > 0,
    pin: signNow.value ? signPin.value || null : null,
  }, {
    preserveScroll: true,
    onSuccess: () => emit('done'),
    onError: (errors) => { error.value = Object.values(errors)[0] ?? 'Could not approve the request.' },
    onFinish: () => { submitting.value = false },
  })
}

function reject() {
  submitting.value = true
  router.post(route('homeroom-attendance.admission-slip-requests.reject', props.request.id), { note: note.value }, {
    preserveScroll: true,
    onSuccess: () => emit('done'),
    onFinish: () => { submitting.value = false },
  })
}
</script>

<template>
  <AppModal :show="!!request" title="Review slip request" size="2xl" @close="emit('close')">
    <div v-if="request" class="space-y-4">
      <div class="rounded-xl bg-slate-50 p-3.5">
        <p class="text-sm text-slate-700"><span class="font-semibold text-slate-900">{{ request.student_name }}</span> · {{ request.items.length }} item(s)</p>
        <p class="mt-1 text-sm text-slate-500">Student’s reason: {{ request.reason }}</p>
      </div>

      <div>
        <div class="mb-1.5 flex items-center justify-between">
          <p class="app-label !mb-0">Determination per date</p>
          <div class="flex items-center gap-2 text-xs text-slate-500">
            Set all:
            <button type="button" class="text-indigo-600 hover:underline" @click="setAll('excused')">Excused</button>
            <button type="button" class="text-indigo-600 hover:underline" @click="setAll('unexcused')">Unexcused</button>
          </div>
        </div>
        <div class="space-y-2">
          <div v-for="u in units" :key="u.id" class="rounded-xl border p-3" :class="u.resolved ? 'border-slate-100 bg-slate-50' : 'border-slate-200'">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
              <div class="text-sm text-slate-700">
                <span class="font-medium">{{ u.days > 1 ? `${formatDate(u.from)} – ${formatDate(u.to)}` : formatDate(u.from) }}</span>
                <span class="text-slate-500"> · {{ u.label }}<template v-if="u.days > 1"> · {{ u.days }} days</template></span>
                <button v-if="u.days > 1 && !u.resolved" type="button" class="ml-2 text-xs text-indigo-600 hover:underline" @click="splitUnit(u)">Split</button>
              </div>
              <span v-if="u.resolved" class="shrink-0 rounded-full bg-slate-200 px-2.5 py-0.5 text-xs font-medium text-slate-600">Already covered</span>
              <div v-else class="flex shrink-0 gap-3 text-sm">
                <label class="flex items-center gap-1.5"><input v-model="u.status" type="radio" value="excused" /> Excused</label>
                <label class="flex items-center gap-1.5"><input v-model="u.status" type="radio" value="unexcused" /> Unexcused</label>
                <label class="flex items-center gap-1.5"><input v-model="u.status" type="radio" value="rejected" /> Returned</label>
              </div>
            </div>
            <div v-if="!u.resolved && u.status === 'unexcused'" class="mt-2">
              <select v-model="u.reason" class="app-input">
                <option value="" disabled>Reason for Unexcused (required)</option>
                <option value="late_filing">Late Filing</option>
                <option value="no_attachment">No Attachment</option>
                <option value="personal_reason">Personal Reason</option>
                <option value="others">Others</option>
              </select>
              <input v-if="u.reason === 'others'" v-model="u.other" type="text" maxlength="255" placeholder="Specify the reason" class="app-input mt-2" />
            </div>
            <div v-else-if="!u.resolved && u.status === 'rejected'" class="mt-2">
              <input v-model="u.note" type="text" maxlength="255" placeholder="Remarks to the student: what is missing or must be corrected (required)" class="app-input" />
            </div>
          </div>
        </div>
        <p v-if="openUnits.length && !approvedCount" class="mt-2 text-xs text-amber-600">Every date is marked Returned. Use Return to send the whole request back.</p>
      </div>

      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div>
          <label class="app-label">Attachment type</label>
          <select v-model="attachment" class="app-input">
            <option value="">None</option>
            <option value="medical_certificate">Medical Certificate</option>
            <option value="parent_letter">Letter from parent/guardian</option>
            <option value="other">Others</option>
          </select>
        </div>
        <div v-if="openUnits.length === 1 && openUnits[0].days === 1">
          <label class="app-label">Count (optional, e.g. minutes late)</label>
          <input v-model="offense" type="number" min="1" class="app-input" />
        </div>
      </div>
      <div>
        <label class="app-label">Remarks to student (required to return the whole request)</label>
        <input v-model="note" type="text" maxlength="255" class="app-input" />
      </div>

      <p v-if="error" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ error }}</p>

      <RegistrarSignBox v-if="openUnits.length" v-model:sign="signNow" v-model:pin="signPin" :signer="registrarSigner" id-prefix="review" />
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton variant="secondary" :loading="submitting" :disabled="!note.trim()" @click="reject">Return</AppButton>
      <AppButton :loading="submitting" :disabled="invalid || missingPin" @click="approve">{{ signNow ? 'Approve, issue & sign' : 'Approve & issue' }}</AppButton>
    </template>
  </AppModal>
</template>
