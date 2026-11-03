<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from 'axios'
import { XMarkIcon, ExclamationTriangleIcon, InformationCircleIcon, NoSymbolIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import RegistrarSignBox from './RegistrarSignBox.vue'
import SlipFormFields from './SlipFormFields.vue'
import { formatDate, initials } from './slipUi'

const props = defineProps({
  slip: { type: Object, default: null }, // a row of the Issued list
  registrarSigner: { type: Object, required: true },
})
const emit = defineEmits(['close', 'saved', 'void'])

const { showError } = useErrorHandler()

const MIN_REASON = 10

const submitting = ref(false)
const correctionReason = ref('')
const signNow = ref(false)
const signPin = ref('')

const form = reactive({
  excused_status: '',
  unexcused_reason: '',
  unexcused_reason_other: '',
  reason: '',
  offense_count: '',
  inclusive_start: '',
  inclusive_end: '',
  attachment_type: '',
  document_base64: null,
  document_name: '',
  remove_document: false,
})

const canSignNow = computed(() => props.registrarSigner.isMe && props.registrarSigner.hasSignatureImage)

watch(() => props.slip, (slip) => {
  if (!slip) return
  Object.assign(form, {
    excused_status: slip.excused_status,
    unexcused_reason: slip.unexcused_reason ?? '',
    unexcused_reason_other: slip.unexcused_reason_other ?? '',
    reason: slip.reason ?? '',
    offense_count: slip.offense_count ?? '',
    inclusive_start: slip.inclusive_start_date,
    inclusive_end: slip.inclusive_end_date,
    attachment_type: slip.attachment_type ?? '',
    document_base64: null,
    document_name: '',
    remove_document: false,
  })
  correctionReason.value = ''
  signNow.value = false
  signPin.value = ''
})

const existingDocument = computed(() => (props.slip?.document_url
  ? { label: props.slip.attachment_type_label ?? 'Supporting document', url: props.slip.document_url }
  : null))

// Mirrors AdmissionSlipService::MATERIAL_FIELDS: the changes that reset the signatures.
const material = computed(() => {
  const s = props.slip
  if (!s) return false
  const unexcused = form.excused_status === 'unexcused'
  const norm = (v) => (v === '' || v === null || v === undefined ? null : v)
  return form.excused_status !== s.excused_status
    || norm(unexcused ? form.unexcused_reason : null) !== norm(s.excused_status === 'unexcused' ? s.unexcused_reason : null)
    || norm(unexcused && form.unexcused_reason === 'others' ? form.unexcused_reason_other : null) !== norm(s.excused_status === 'unexcused' && s.unexcused_reason === 'others' ? s.unexcused_reason_other : null)
    || (form.offense_count !== '' && Number(form.offense_count) !== Number(s.offense_count))
    || form.inclusive_start !== s.inclusive_start_date
    || form.inclusive_end !== s.inclusive_end_date
})

const changed = computed(() => {
  const s = props.slip
  if (!s) return false
  const norm = (v) => (v === '' || v === null || v === undefined ? null : v)
  return material.value
    || norm(form.reason) !== norm(s.reason)
    || norm(form.attachment_type) !== norm(s.attachment_type)
    || !!form.document_base64
    || form.remove_document
})

const reasonLength = computed(() => correctionReason.value.trim().length)
const missingPin = computed(() => material.value && signNow.value && props.registrarSigner.hasPin && !signPin.value.trim())
const invalid = computed(() => !changed.value
  || reasonLength.value < MIN_REASON
  || !form.excused_status
  || (form.excused_status === 'unexcused' && (!form.unexcused_reason || (form.unexcused_reason === 'others' && !form.unexcused_reason_other.trim())))
  || (form.inclusive_start && form.inclusive_end && form.inclusive_end < form.inclusive_start)
  || missingPin.value)

async function submit() {
  submitting.value = true
  try {
    const unexcused = form.excused_status === 'unexcused'
    const sign = material.value && signNow.value
    const { data } = await axios.patch(route('homeroom-attendance.admission-slips.update', props.slip.id), {
      excused_status: form.excused_status,
      unexcused_reason: unexcused ? form.unexcused_reason || null : null,
      unexcused_reason_other: unexcused && form.unexcused_reason === 'others' ? form.unexcused_reason_other || null : null,
      reason: form.reason || null,
      offense_count: form.offense_count ? Number(form.offense_count) : null,
      inclusive_start_date: form.inclusive_start || null,
      inclusive_end_date: form.inclusive_end || null,
      attachment_type: form.attachment_type || null,
      document_base64: form.document_base64,
      remove_document: form.remove_document,
      correction_reason: correctionReason.value.trim(),
      sign_now: sign,
      pin: sign ? signPin.value || null : null,
    })
    emit('saved', { message: data?.message ?? 'Slip corrected.' })
  } catch (err) {
    showError(err, { fallback: 'Failed to correct the slip.' })
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150 ease-in"
      leave-to-class="opacity-0"
    >
      <div v-if="slip" class="fixed inset-0 z-50">
        <div class="absolute inset-0 bg-slate-900/40 backdrop-blur-[2px]" @click="emit('close')"></div>

        <aside
          class="absolute inset-y-0 right-0 flex w-full max-w-xl flex-col bg-white shadow-2xl ring-1 ring-slate-200"
          role="dialog"
          aria-modal="true"
          aria-label="Correct Class Admission Slip"
        >
          <!-- Header -->
          <header class="relative shrink-0 overflow-hidden border-b border-slate-100 bg-gradient-to-br from-slate-800 to-slate-700 px-6 py-5 text-white">
            <button type="button" class="absolute right-4 top-4 rounded-lg p-1.5 text-slate-300 hover:bg-white/15 hover:text-white" aria-label="Close" @click="emit('close')">
              <XMarkIcon class="h-5 w-5" />
            </button>
            <p class="text-xs font-medium uppercase tracking-wider text-slate-300">Correct Class Admission Slip #{{ slip.id }}</p>
            <div class="mt-3 flex items-center gap-3">
              <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-white/15 text-sm font-bold">{{ initials(slip.student_name) }}</span>
              <div class="min-w-0">
                <p class="truncate font-heading text-lg font-semibold leading-tight">{{ slip.student_name }}</p>
                <p class="text-sm text-slate-300">
                  <template v-if="slip.section_label">Grade {{ slip.section_label }} · </template>{{ formatDate(slip.infraction_date) }}
                </p>
              </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-1.5">
              <span class="rounded-md bg-white px-2 py-0.5 text-[11px] font-semibold text-slate-800">{{ slip.infraction_type_label }}</span>
              <span v-if="slip.corrected_at" class="rounded-md bg-amber-400/20 px-2 py-0.5 text-[11px] text-amber-200">Corrected before</span>
            </div>
          </header>

          <!-- Body -->
          <div class="flex-1 space-y-6 overflow-y-auto px-6 py-6">
            <div class="flex gap-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 text-xs text-slate-600">
              <InformationCircleIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
              <p>
                The student, date and type of an issued slip can't be changed, because they tie it to the attendance records.
                If one of those is wrong, void the slip and issue a new one.
              </p>
            </div>

            <SlipFormFields :form="form" :offense-unit-label="slip.offense_unit_label" :existing-document="existingDocument" />

            <!-- A material change resets the signatures -->
            <div v-if="material" class="space-y-3">
              <div class="flex gap-3 rounded-xl border border-amber-200 bg-amber-50/80 p-3.5">
                <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
                <p class="text-xs text-amber-900">
                  This changes what the signers agreed to. Saving resets <strong>all signatures</strong>
                  <template v-if="slip.signed_count">({{ slip.signed_count }} of {{ slip.signer_count }} signed)</template>
                  and asks every signer to sign the corrected slip again.
                </p>
              </div>
              <RegistrarSignBox v-model:sign="signNow" v-model:pin="signPin" :signer="registrarSigner" id-prefix="correct" />
            </div>

            <!-- Why -->
            <div>
              <label class="app-label" for="correction-reason">Reason for the correction <span class="text-red-500">*</span></label>
              <textarea
                id="correction-reason"
                v-model="correctionReason"
                rows="3"
                maxlength="500"
                class="app-input"
                placeholder="e.g. The medical certificate was submitted after the slip was issued."
              ></textarea>
              <p class="mt-1 text-xs" :class="reasonLength && reasonLength < MIN_REASON ? 'text-red-600' : 'text-slate-400'">
                Kept in the slip's history. At least {{ MIN_REASON }} characters.
              </p>
            </div>
          </div>

          <!-- Footer -->
          <footer class="flex shrink-0 items-center gap-3 border-t border-slate-100 bg-slate-50/70 px-6 py-4">
            <button
              type="button"
              class="mr-auto inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-red-600 transition hover:bg-red-50"
              @click="emit('void', slip)"
            >
              <NoSymbolIcon class="h-4 w-4" /> Void slip…
            </button>
            <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
            <AppButton :loading="submitting" :disabled="invalid" @click="submit">
              {{ material && signNow ? 'Save & sign' : 'Save correction' }}
            </AppButton>
          </footer>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>
