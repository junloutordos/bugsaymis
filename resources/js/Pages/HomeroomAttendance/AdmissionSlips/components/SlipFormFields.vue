<script setup>
/**
 * The determination + details + document fields shared by the Issue and the Correct slide-overs.
 * `form` is a reactive object owned by the parent:
 *   { excused_status, unexcused_reason, unexcused_reason_other, reason, offense_count,
 *     inclusive_start, inclusive_end, attachment_type, document_base64, document_name, remove_document }
 */
import { ref, computed } from 'vue'
import { XMarkIcon, CloudArrowUpIcon, DocumentIcon, CheckCircleIcon, NoSymbolIcon, ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  form: { type: Object, required: true },
  offenseUnitLabel: { type: String, default: '' },
  // Correct mode: the document already on the slip.
  existingDocument: { type: Object, default: null }, // { label, url }
})

const MAX_BYTES = 8 * 1024 * 1024

const fileError = ref('')
const dragging = ref(false)

const showCurrent = computed(() => !!props.existingDocument && !props.form.remove_document && !props.form.document_name)
const showDropzone = computed(() => !props.form.document_name && !showCurrent.value)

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
  props.form.document_name = file.name
  props.form.remove_document = false
  const reader = new FileReader()
  reader.onload = () => { props.form.document_base64 = reader.result }
  reader.readAsDataURL(file)
}
function onFileChange(e) { readFile(e.target.files?.[0]) }
function onDrop(e) {
  dragging.value = false
  readFile(e.dataTransfer?.files?.[0])
}
function clearNewFile() {
  props.form.document_base64 = null
  props.form.document_name = ''
}
function removeCurrent() {
  clearNewFile()
  props.form.remove_document = true
}
function keepCurrent() {
  props.form.remove_document = false
}
</script>

<template>
  <div class="space-y-6">
    <!-- Determination -->
    <div>
      <p class="app-label">Determination <span class="text-red-500">*</span></p>
      <div class="grid grid-cols-2 gap-3">
        <button
          type="button"
          class="flex items-center gap-3 rounded-xl border-2 p-3.5 text-left transition-all"
          :class="form.excused_status === 'excused' ? 'border-emerald-500 bg-emerald-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300'"
          @click="form.excused_status = 'excused'"
        >
          <CheckCircleIcon class="h-6 w-6 shrink-0" :class="form.excused_status === 'excused' ? 'text-emerald-600' : 'text-slate-300'" />
          <span><span class="block text-sm font-semibold text-slate-900">Excused</span><span class="text-xs text-slate-500">Valid, documented reason</span></span>
        </button>
        <button
          type="button"
          class="flex items-center gap-3 rounded-xl border-2 p-3.5 text-left transition-all"
          :class="form.excused_status === 'unexcused' ? 'border-red-500 bg-red-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300'"
          @click="form.excused_status = 'unexcused'"
        >
          <NoSymbolIcon class="h-6 w-6 shrink-0" :class="form.excused_status === 'unexcused' ? 'text-red-600' : 'text-slate-300'" />
          <span><span class="block text-sm font-semibold text-slate-900">Unexcused</span><span class="text-xs text-slate-500">No valid reason</span></span>
        </button>
      </div>

      <div v-if="form.excused_status === 'unexcused'" class="mt-3">
        <label class="app-label">Reason for Unexcused <span class="text-red-500">*</span></label>
        <select v-model="form.unexcused_reason" class="app-input">
          <option value="" disabled>Select a reason</option>
          <option value="late_filing">Late Filing</option>
          <option value="no_attachment">No Attachment</option>
          <option value="personal_reason">Personal Reason</option>
          <option value="others">Others</option>
        </select>
        <input v-if="form.unexcused_reason === 'others'" v-model="form.unexcused_reason_other" type="text" maxlength="255" placeholder="Specify the reason" class="app-input mt-2" />
      </div>
    </div>

    <!-- Details -->
    <div class="grid grid-cols-2 gap-4">
      <div>
        <label class="app-label">Number of {{ offenseUnitLabel || 'occurrences' }}</label>
        <input v-model="form.offense_count" type="number" min="1" class="app-input" placeholder="Auto" />
      </div>
      <div>
        <label class="app-label">Attachment type</label>
        <select v-model="form.attachment_type" class="app-input">
          <option value="">None</option>
          <option value="medical_certificate">Medical Certificate</option>
          <option value="parent_letter">Letter from parent/guardian</option>
          <option value="other">Others</option>
        </select>
      </div>
      <div>
        <label class="app-label">Inclusive start date</label>
        <input v-model="form.inclusive_start" type="date" class="app-input" />
      </div>
      <div>
        <label class="app-label">Inclusive end date</label>
        <input v-model="form.inclusive_end" type="date" class="app-input" />
      </div>
      <p v-if="form.inclusive_start && form.inclusive_end && form.inclusive_end < form.inclusive_start" class="col-span-2 -mt-2 text-xs text-red-600">The end date is before the start date.</p>
    </div>

    <div>
      <label class="app-label">Reason / remarks</label>
      <input v-model="form.reason" type="text" maxlength="255" placeholder="e.g. EA - DSPC Training & Competition" class="app-input" />
    </div>

    <!-- Document -->
    <div>
      <p class="app-label">Supporting document <span class="font-normal text-slate-400">(optional, image or PDF up to 8 MB)</span></p>

      <div v-if="showCurrent" class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white p-3">
        <DocumentIcon class="h-6 w-6 shrink-0 text-indigo-500" />
        <span class="min-w-0 flex-1 truncate text-sm text-slate-700">{{ existingDocument.label || 'Current document' }}</span>
        <a :href="existingDocument.url" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:underline">
          View <ArrowTopRightOnSquareIcon class="h-3.5 w-3.5" />
        </a>
        <button type="button" class="rounded-lg px-2 py-1 text-xs font-medium text-red-600 hover:bg-red-50" @click="removeCurrent">Remove</button>
      </div>
      <p v-else-if="existingDocument && form.remove_document && !form.document_name" class="mb-2 flex items-center gap-2 text-xs text-amber-700">
        The current document will be removed.
        <button type="button" class="font-medium text-indigo-600 hover:underline" @click="keepCurrent">Undo</button>
      </p>

      <label
        v-if="showDropzone"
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
      <label v-else-if="showCurrent" class="mt-2 inline-block cursor-pointer text-xs font-medium text-indigo-600 hover:underline">
        Replace with another file
        <input type="file" accept="image/*,application/pdf" class="sr-only" @change="onFileChange" />
      </label>

      <div v-if="form.document_name" class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white p-3">
        <DocumentIcon class="h-6 w-6 shrink-0 text-indigo-500" />
        <span class="min-w-0 flex-1 truncate text-sm text-slate-700">{{ form.document_name }}</span>
        <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Remove file" @click="clearNewFile"><XMarkIcon class="h-4 w-4" /></button>
      </div>
      <p v-if="fileError" class="mt-1.5 text-xs text-red-600">{{ fileError }}</p>
    </div>
  </div>
</template>
