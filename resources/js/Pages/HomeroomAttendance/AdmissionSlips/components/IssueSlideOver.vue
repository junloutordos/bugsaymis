<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import { XMarkIcon, CloudArrowUpIcon, DocumentIcon, CheckCircleIcon, NoSymbolIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import TypeBadge from './TypeBadge.vue'
import RegistrarSignBox from './RegistrarSignBox.vue'
import { formatDate, initials } from './slipUi'

const props = defineProps({
  item: { type: Object, default: null },
  siblings: { type: Array, default: () => [] }, // the student's other pending items in this quarter
  registrarSigner: { type: Object, required: true },
})
const emit = defineEmits(['close', 'issued'])

const { showError } = useErrorHandler()

const MAX_BYTES = 8 * 1024 * 1024

const submitting = ref(false)
const excusedStatus = ref('')
const unexcusedReason = ref('')
const unexcusedReasonOther = ref('')
const reason = ref('')
const offenseCount = ref('')
const inclusiveStart = ref('')
const inclusiveEnd = ref('')
const attachmentType = ref('')
const documentBase64 = ref(null)
const documentName = ref('')
const fileError = ref('')
const dragging = ref(false)
const signNow = ref(false)
const signPin = ref('')

const canSignNow = computed(() => props.registrarSigner.isMe && props.registrarSigner.hasSignatureImage)

watch(() => props.item, (item) => {
  if (!item) return
  excusedStatus.value = ''
  unexcusedReason.value = ''
  unexcusedReasonOther.value = ''
  reason.value = ''
  offenseCount.value = ''
  inclusiveStart.value = item.date
  inclusiveEnd.value = item.date
  attachmentType.value = ''
  documentBase64.value = null
  documentName.value = ''
  fileError.value = ''
  signNow.value = canSignNow.value
  signPin.value = ''
})

const others = computed(() => props.siblings.filter((s) => s.item_key !== props.item?.item_key))

const missingPin = computed(() => signNow.value && props.registrarSigner.hasPin && !signPin.value.trim())
const invalid = computed(() => !excusedStatus.value
  || (excusedStatus.value === 'unexcused' && (!unexcusedReason.value || (unexcusedReason.value === 'others' && !unexcusedReasonOther.value.trim())))
  || (inclusiveStart.value && inclusiveEnd.value && inclusiveEnd.value < inclusiveStart.value)
  || missingPin.value)

function readFile(file) {
  fileError.value = ''
  if (!file) return
  if (file.size > MAX_BYTES) {
    fileError.value = 'That file is larger than 8 MB.'
    return
  }
  if (!/^(image\/|application\/pdf)/.test(file.type)) {
    fileError.value = 'Upload an image or a PDF.'
    return
  }
  documentName.value = file.name
  const reader = new FileReader()
  reader.onload = () => { documentBase64.value = reader.result }
  reader.readAsDataURL(file)
}
function onFileChange(e) { readFile(e.target.files?.[0]) }
function onDrop(e) {
  dragging.value = false
  readFile(e.dataTransfer?.files?.[0])
}
function clearFile() {
  documentBase64.value = null
  documentName.value = ''
}

async function submit() {
  submitting.value = true
  try {
    const item = props.item
    await axios.post(route('homeroom-attendance.admission-slips.store'), {
      student_id: item.student_id,
      section_id: item.section_id,
      infraction_date: item.date,
      infraction_type: item.infraction_type,
      excused_status: excusedStatus.value,
      unexcused_reason: excusedStatus.value === 'unexcused' ? unexcusedReason.value || null : null,
      unexcused_reason_other: excusedStatus.value === 'unexcused' && unexcusedReason.value === 'others' ? unexcusedReasonOther.value || null : null,
      reason: reason.value || null,
      offense_count: offenseCount.value ? Number(offenseCount.value) : null,
      inclusive_start_date: inclusiveStart.value || null,
      inclusive_end_date: inclusiveEnd.value || null,
      attachment_type: attachmentType.value || null,
      document_base64: documentBase64.value,
      sign_now: signNow.value,
      pin: signNow.value ? signPin.value || null : null,
    })
    emit('issued', { signed: signNow.value })
  } catch (err) {
    showError(err, { fallback: 'Failed to issue slip.' })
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
      <div v-if="item" class="fixed inset-0 z-50">
        <div class="absolute inset-0 bg-slate-900/40 backdrop-blur-[2px]" @click="emit('close')"></div>

        <aside
          class="absolute inset-y-0 right-0 flex w-full max-w-xl flex-col bg-white shadow-2xl ring-1 ring-slate-200"
          role="dialog"
          aria-modal="true"
          aria-label="Issue Class Admission Slip"
        >
          <!-- Header -->
          <header class="relative shrink-0 overflow-hidden border-b border-slate-100 bg-gradient-to-br from-indigo-600 to-indigo-500 px-6 py-5 text-white">
            <button type="button" class="absolute right-4 top-4 rounded-lg p-1.5 text-indigo-100 hover:bg-white/15 hover:text-white" aria-label="Close" @click="emit('close')">
              <XMarkIcon class="h-5 w-5" />
            </button>
            <p class="text-xs font-medium uppercase tracking-wider text-indigo-100">Issue Class Admission Slip</p>
            <div class="mt-3 flex items-center gap-3">
              <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-white/20 text-sm font-bold">{{ initials(item.student_name) }}</span>
              <div class="min-w-0">
                <p class="truncate font-heading text-lg font-semibold leading-tight">{{ item.student_name }}</p>
                <p class="text-sm text-indigo-100">
                  <template v-if="item.section_label">Grade {{ item.section_label }} · </template>{{ formatDate(item.date) }}
                </p>
              </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-1.5">
              <span class="rounded-md bg-white px-2 py-0.5 text-[11px] font-semibold text-indigo-700">{{ item.infraction_type_label }}</span>
              <span v-for="s in item.subjects" :key="s" class="rounded-md bg-white/15 px-2 py-0.5 text-[11px] text-white">{{ s }}</span>
            </div>
          </header>

          <!-- Body -->
          <div class="flex-1 space-y-6 overflow-y-auto px-6 py-6">
            <div v-if="others.length" class="rounded-xl border border-amber-200 bg-amber-50/70 p-3">
              <p class="text-xs font-semibold text-amber-800">{{ others.length }} other pending item{{ others.length > 1 ? 's' : '' }} for this student</p>
              <ul class="mt-1.5 space-y-1">
                <li v-for="o in others.slice(0, 5)" :key="o.item_key" class="flex items-center gap-2 text-xs text-amber-900">
                  <span class="tabular-nums">{{ formatDate(o.date) }}</span>
                  <TypeBadge :type="o.infraction_type" :label="o.infraction_type_label" />
                </li>
                <li v-if="others.length > 5" class="text-xs text-amber-700">+ {{ others.length - 5 }} more</li>
              </ul>
            </div>

            <!-- Determination -->
            <div>
              <p class="app-label">Determination <span class="text-red-500">*</span></p>
              <div class="grid grid-cols-2 gap-3">
                <button
                  type="button"
                  class="flex items-center gap-3 rounded-xl border-2 p-3.5 text-left transition-all"
                  :class="excusedStatus === 'excused' ? 'border-emerald-500 bg-emerald-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300'"
                  @click="excusedStatus = 'excused'"
                >
                  <CheckCircleIcon class="h-6 w-6 shrink-0" :class="excusedStatus === 'excused' ? 'text-emerald-600' : 'text-slate-300'" />
                  <span><span class="block text-sm font-semibold text-slate-900">Excused</span><span class="text-xs text-slate-500">Valid, documented reason</span></span>
                </button>
                <button
                  type="button"
                  class="flex items-center gap-3 rounded-xl border-2 p-3.5 text-left transition-all"
                  :class="excusedStatus === 'unexcused' ? 'border-red-500 bg-red-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300'"
                  @click="excusedStatus = 'unexcused'"
                >
                  <NoSymbolIcon class="h-6 w-6 shrink-0" :class="excusedStatus === 'unexcused' ? 'text-red-600' : 'text-slate-300'" />
                  <span><span class="block text-sm font-semibold text-slate-900">Unexcused</span><span class="text-xs text-slate-500">No valid reason</span></span>
                </button>
              </div>

              <div v-if="excusedStatus === 'unexcused'" class="mt-3">
                <label class="app-label">Reason for Unexcused <span class="text-red-500">*</span></label>
                <select v-model="unexcusedReason" class="app-input">
                  <option value="" disabled>Select a reason</option>
                  <option value="late_filing">Late Filing</option>
                  <option value="no_attachment">No Attachment</option>
                  <option value="personal_reason">Personal Reason</option>
                  <option value="others">Others</option>
                </select>
                <input v-if="unexcusedReason === 'others'" v-model="unexcusedReasonOther" type="text" maxlength="255" placeholder="Specify the reason" class="app-input mt-2" />
              </div>
            </div>

            <!-- Details -->
            <div class="grid grid-cols-2 gap-4">
              <div>
                <label class="app-label">Number of {{ item.offense_unit_label || 'occurrences' }}</label>
                <input v-model="offenseCount" type="number" min="1" class="app-input" placeholder="Auto" />
              </div>
              <div>
                <label class="app-label">Attachment type</label>
                <select v-model="attachmentType" class="app-input">
                  <option value="">None</option>
                  <option value="medical_certificate">Medical Certificate</option>
                  <option value="parent_letter">Letter from parent/guardian</option>
                </select>
              </div>
              <div>
                <label class="app-label">Inclusive start date</label>
                <input v-model="inclusiveStart" type="date" class="app-input" />
              </div>
              <div>
                <label class="app-label">Inclusive end date</label>
                <input v-model="inclusiveEnd" type="date" class="app-input" />
              </div>
              <p v-if="inclusiveStart && inclusiveEnd && inclusiveEnd < inclusiveStart" class="col-span-2 -mt-2 text-xs text-red-600">The end date is before the start date.</p>
            </div>

            <div>
              <label class="app-label">Reason / remarks</label>
              <input v-model="reason" type="text" maxlength="255" placeholder="e.g. EA - DSPC Training & Competition" class="app-input" />
            </div>

            <!-- Document -->
            <div>
              <p class="app-label">Supporting document <span class="font-normal text-slate-400">(optional, image or PDF up to 8 MB)</span></p>
              <label
                v-if="!documentName"
                class="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed px-4 py-6 text-center transition-colors"
                :class="dragging ? 'border-indigo-400 bg-indigo-50' : 'border-slate-200 bg-slate-50/50 hover:border-slate-300 hover:bg-slate-50'"
                @dragover.prevent="dragging = true"
                @dragleave.prevent="dragging = false"
                @drop.prevent="onDrop"
              >
                <CloudArrowUpIcon class="h-7 w-7 text-slate-400" />
                <span class="mt-1.5 text-sm font-medium text-slate-700">Drop a file here or <span class="text-indigo-600">browse</span></span>
                <input type="file" accept="image/*,application/pdf" class="sr-only" @change="onFileChange" />
              </label>
              <div v-else class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white p-3">
                <DocumentIcon class="h-6 w-6 shrink-0 text-indigo-500" />
                <span class="min-w-0 flex-1 truncate text-sm text-slate-700">{{ documentName }}</span>
                <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Remove file" @click="clearFile"><XMarkIcon class="h-4 w-4" /></button>
              </div>
              <p v-if="fileError" class="mt-1.5 text-xs text-red-600">{{ fileError }}</p>
            </div>

            <RegistrarSignBox v-model:sign="signNow" v-model:pin="signPin" :signer="registrarSigner" id-prefix="issue" />
          </div>

          <!-- Footer -->
          <footer class="flex shrink-0 items-center justify-end gap-3 border-t border-slate-100 bg-slate-50/70 px-6 py-4">
            <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
            <AppButton :loading="submitting" :disabled="invalid" @click="submit">{{ signNow ? 'Issue & sign' : 'Issue slip' }}</AppButton>
          </footer>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>
