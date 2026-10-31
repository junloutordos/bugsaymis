<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import RichTextEditor from '@/Components/RichTextEditor.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppButton from '@/Components/AppButton.vue'
import RecipientPicker from '@/Components/RecipientPicker.vue'
import {
  DocumentTextIcon, PaperClipIcon, CheckCircleIcon, ChevronLeftIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  typeLabels:   Object,
  offices:      Array,
  divisions:    Array,
  users:        Array,
  sections:     Array,
  gradeLevels:  Array,
  students:     Array,
  hasPin:       Boolean,
  signatureUri: String,
  committee:    { type: Object, default: null },
  typeModes:    { type: Object, default: () => ({}) },
  canSign:      { type: Boolean, default: undefined },
  editing:      { type: Object, default: null },
})

const isCommittee = computed(() => !!props.committee)
const isEditing   = computed(() => !!props.editing)
const backHref = computed(() => isCommittee.value
  ? route('pm-committees.show', { committee: props.committee.id, tab: 'issuances' })
  : route('issuances.index'))
const backLabel = computed(() => isCommittee.value ? `Back to ${props.committee.name}` : 'Back to Issuances')
const MODE_CHIP = {
  direct: { label: 'Chair releases', cls: 'bg-success-50 text-success-700' },
  ocd:    { label: 'Needs OCD approval', cls: 'bg-warning-50 text-warning-700' },
}

// ── Step tracking ──────────────────────────────────────────────────────────
const step = ref(1) // 1=details, 2=content, 3=recipients+release

// ── Step 1: Type + Title ───────────────────────────────────────────────────
const type  = ref(props.editing?.type ?? Object.keys(props.typeLabels ?? {})[0] ?? '')
const title = ref(props.editing?.title ?? '')

// ── Step 2: Content ────────────────────────────────────────────────────────
const editingHasScan = !!props.editing?.has_scan
const contentMode = ref(props.editing ? (props.editing.content ? 'editor' : 'upload') : 'editor') // editor | upload
const content     = ref(props.editing?.content ?? '')
const scanBase64  = ref(null)
const scanFilename= ref(props.editing?.has_scan && !props.editing?.content ? (props.editing.scan_filename ?? '') : '')
const scanMime    = ref('')
const scanReading = ref(false)

// Bumped on every file selection so a slow, superseded FileReader.onload
// (e.g. user re-picks a file before the first one finishes reading) can
// never overwrite scanBase64 with stale content after a newer selection —
// without this, the filename/preview shown can silently mismatch the bytes
// actually submitted.
let scanReadSeq = 0

function handleScan(e) {
  const file = e.target.files[0]
  if (!file) return
  const seq = ++scanReadSeq
  scanFilename.value = file.name
  scanMime.value     = file.type
  scanBase64.value   = null
  scanReading.value  = true
  const reader = new FileReader()
  reader.onload = ev => {
    if (seq !== scanReadSeq) return
    scanBase64.value  = ev.target.result
    scanReading.value = false
  }
  reader.onerror = () => {
    if (seq !== scanReadSeq) return
    scanReading.value = false
  }
  reader.readAsDataURL(file)
  e.target.value = ''
}

const scanIsPdf   = computed(() => (scanMime.value || '').includes('pdf'))
const scanIsImage = computed(() => (scanMime.value || '').startsWith('image/'))

// ── Step 3: Recipients ─────────────────────────────────────────────────────
const targeting = ref({
  all_staff: false, office_ids: [], division_ids: [], user_ids: [],
  all_students: false, section_ids: [], grade_levels: [], student_ids: [],
  ...(props.editing?.targeting ?? {}),
})

const targetingSummaryParts = computed(() => {
  const t = targeting.value
  const parts = []
  if (t.all_staff) parts.push('All Staff')
  if (t.office_ids.length) parts.push(`${t.office_ids.length} Office(s)`)
  if (t.division_ids.length) parts.push(`${t.division_ids.length} Division(s)`)
  if (t.user_ids.length) parts.push(`${t.user_ids.length} Staff Member(s)`)
  if (t.all_students) parts.push('All Students')
  if (t.section_ids.length) parts.push(`${t.section_ids.length} Section(s)`)
  if (t.grade_levels.length) parts.push(`${t.grade_levels.length} Grade Level(s)`)
  if (t.student_ids.length) parts.push(`${t.student_ids.length} Student(s)`)
  return parts.length ? parts.join(', ') : 'None selected'
})

const hasAnyRecipientSelected = computed(() => {
  const t = targeting.value
  return t.all_staff || t.all_students
    || t.office_ids.length || t.division_ids.length || t.user_ids.length
    || t.section_ids.length || t.grade_levels.length || t.student_ids.length
})

// ── Release (sign + publish) ───────────────────────────────────────────────
const showPinModal   = ref(false)
const saving         = ref(false)
const savingDraft    = ref(false)
const errors         = ref({})

const errorMessages = computed(() => Object.values(errors.value ?? {}).flat().filter(Boolean))

function canAdvance() {
  if (step.value === 1) return type.value && title.value.trim()
  if (step.value === 2) {
    if (contentMode.value === 'editor') {
      // Strip HTML tags to get plain text length
      const plain = content.value.replace(/<[^>]*>/g, '').trim()
      return plain.length > 10
    }
    if (editingHasScan && !scanBase64.value && !scanReading.value) return true
    return !!scanBase64.value && !scanReading.value
  }
  return true
}

function saveDraft() {
  errors.value = {}
  savingDraft.value = true
  submitPayload(buildPayload(), {
    onSuccess: () => { savingDraft.value = false },
    onError: e => { errors.value = e; savingDraft.value = false },
  })
}

// Create (POST) or update an existing committee draft (PUT)
function submitPayload(payload, options) {
  if (isCommittee.value && isEditing.value) {
    router.put(route('pm-committees.issuances.update', [props.committee.id, props.editing.id]), payload, options)
  } else if (isCommittee.value) {
    router.post(route('pm-committees.issuances.store', props.committee.id), payload, options)
  } else {
    router.post(route('issuances.store'), payload, options)
  }
}

function buildPayload(pin = null) {
  const payload = {
    type: type.value, title: title.value,
    content: contentMode.value === 'editor' ? content.value : null,
    ...targeting.value,
    pin,
  }
  if (contentMode.value === 'upload' && scanBase64.value) {
    payload.scan_base64   = scanBase64.value
    payload.scan_filename = scanFilename.value
    payload.scan_mime     = scanMime.value
  }
  return payload
}

function openPinModal() {
  if (scanReading.value || !hasAnyRecipientSelected.value) return
  errors.value = {}
  showPinModal.value = true
}

function onPinConfirm(pin) {
  showPinModal.value = false
  saving.value = true
  errors.value = {}
  // Store + release in one request (controller handles both when should_release=true)
  submitPayload({ ...buildPayload(pin), should_release: true }, {
    onError:  e  => { errors.value = e; saving.value = false },
    onFinish: () => { saving.value = false },
  })
}

// ── Preview / type meta ────────────────────────────────────────────────────
const typeOptions = Object.entries(props.typeLabels ?? {}).map(([k, v]) => ({ code: k, label: v }))

const selectedMode = computed(() => props.typeModes?.[type.value] ?? null)
const signLabel = computed(() => {
  if (!isCommittee.value) return 'Sign & Release'
  return selectedMode.value === 'direct' ? 'Sign & Release' : 'Sign & Submit to OCD'
})
const isOcdPath = computed(() => isCommittee.value && selectedMode.value !== 'direct')
const showSignButton = computed(() => !(isCommittee.value && props.canSign === false))
const templateKey = (code) => (code ?? '').includes('.') ? code.split('.').pop() : code

const editorTemplates = {
  SO:     '<p>GREETINGS:</p><p>This Special Order is hereby issued to ...</p><p>This Order is effective immediately.</p><p>All concerned are hereby notified.</p>',
  TO:     '<p>This Travel Order authorizes ...</p><p><strong>Purpose of Travel:</strong> ...</p><p><strong>Destination:</strong> ...</p><p><strong>Date(s) of Travel:</strong> ...</p>',
  MEMO:   '<p><strong>TO:</strong> All Concerned<br><strong>FROM:</strong> Office of the Campus Director<br><strong>SUBJECT:</strong> ...</p><p></p>',
  OO:     '<p>Pursuant to ..., this Office Order is hereby issued:</p><ol><li>...</li><li>...</li></ol><p>All concerned are hereby advised to comply.</p>',
  AO:     '',
  CIRC:   '<p>For the information and guidance of all concerned, ...</p>',
  NOTICE: '<p>This is to inform all ...</p>',
}

watch(type, (t) => {
  if (contentMode.value === 'editor' && !content.value.trim()) {
    content.value = editorTemplates[templateKey(t)] ?? ''
  }
})
</script>

<template>
  <Head :title="isEditing ? 'Edit Issuance' : 'New Issuance'" />
  <AdminLayout :title="isEditing ? 'Edit Issuance' : 'New Issuance'">

    <div class="mx-auto max-w-3xl">

      <!-- Back -->
      <Link :href="backHref"
        class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 mb-5">
        <ChevronLeftIcon class="h-4 w-4" /> {{ backLabel }}
      </Link>

      <!-- Committee banner -->
      <div v-if="isCommittee" class="mb-5 rounded-lg border border-indigo-100 bg-indigo-50 px-4 py-3 text-sm text-indigo-800">
        <p>
          Issuing on behalf of <strong>{{ committee.name }}</strong> · numbers will look like
          <span class="font-mono font-semibold">{{ committee.issuance_code }}-{{ templateKey(type) || 'TYPE' }}-YYYY-MM-NNN</span>
        </p>
        <p v-if="isEditing && editing.control_number" class="mt-1 text-xs">
          Control number: <span class="font-mono font-semibold">{{ editing.control_number }}</span>
        </p>
      </div>
      <div v-if="isEditing && editing.return_reason"
        class="mb-5 rounded-lg border-2 border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-700">
        <p class="font-semibold">Returned by OCD</p>
        <p class="mt-0.5">{{ editing.return_reason }}</p>
      </div>

      <!-- Step indicator -->
      <div class="flex items-center gap-2 mb-6">
        <div v-for="(label, i) in ['Details', 'Content', 'Release']" :key="i"
          class="flex items-center gap-2">
          <div class="flex items-center gap-1.5">
            <div class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold"
              :class="step === i+1 ? 'bg-indigo-600 text-white' : step > i+1 ? 'bg-success-500 text-white' : 'bg-slate-100 text-slate-500'">
              <span v-if="step > i+1">✓</span>
              <span v-else>{{ i+1 }}</span>
            </div>
            <span class="text-sm font-medium" :class="step === i+1 ? 'text-slate-800' : 'text-slate-400'">{{ label }}</span>
          </div>
          <div v-if="i < 2" class="h-px w-8 bg-slate-200"></div>
        </div>
      </div>

      <!-- ── Step 1: Details ──────────────────────────────────────────────── -->
      <AppCard v-if="step === 1" title="Issuance Details">
        <div class="space-y-4">
          <div>
            <label class="app-label">Issuance Type <span class="text-red-500">*</span></label>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
              <button v-for="opt in typeOptions" :key="opt.code" type="button"
                @click="type = opt.code"
                :disabled="isEditing"
                class="px-3 py-2 rounded-lg border text-sm font-medium transition-colors text-left disabled:cursor-not-allowed"
                :class="[type === opt.code
                  ? 'border-indigo-500 bg-indigo-50 text-indigo-700'
                  : 'border-slate-200 text-slate-600 hover:border-slate-300 hover:bg-slate-50',
                  isEditing && type !== opt.code ? 'opacity-50' : '']">
                <span class="block text-xs font-bold">{{ templateKey(opt.code) }}</span>
                <span class="block text-[11px] text-slate-500 leading-tight">{{ opt.label }}</span>
                <span v-if="isCommittee && typeModes[opt.code]"
                  class="mt-1 inline-block rounded-full px-1.5 py-0.5 text-[10px] font-medium"
                  :class="MODE_CHIP[typeModes[opt.code]]?.cls">
                  {{ MODE_CHIP[typeModes[opt.code]]?.label }}
                </span>
              </button>
            </div>
          </div>

          <AppInput
            v-model="title"
            label="Title / Subject"
            :required="true"
            :error="errors.title"
            maxlength="500"
            :placeholder="{ SO: 'e.g. Designation of Committee Members for...', TO: 'e.g. Official Travel of...', MEMO: 'e.g. Submission of IPCR for...' }[type] ?? 'Title or subject of the issuance'"
          />
          <p class="text-xs -mt-2" :class="title.length > 400 ? 'text-warning-600 font-medium' : 'text-slate-400'">
            {{ title.length }} / 500 characters
          </p>

          <div class="flex justify-end pt-2">
            <AppButton @click="step = 2" :disabled="!type || !title.trim()">
              Next: Content →
            </AppButton>
          </div>
        </div>
      </AppCard>

      <!-- ── Step 2: Content ──────────────────────────────────────────────── -->
      <AppCard v-if="step === 2" title="Issuance Content">
        <div class="space-y-4">
          <!-- Mode toggle -->
          <div class="flex gap-2">
            <button @click="contentMode = 'editor'"
              class="flex items-center gap-2 px-4 py-2 rounded-lg border text-sm font-medium transition-colors"
              :class="contentMode === 'editor' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600 hover:bg-slate-50'">
              <DocumentTextIcon class="h-4 w-4" /> Type in editor
            </button>
            <button @click="contentMode = 'upload'"
              class="flex items-center gap-2 px-4 py-2 rounded-lg border text-sm font-medium transition-colors"
              :class="contentMode === 'upload' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600 hover:bg-slate-50'">
              <PaperClipIcon class="h-4 w-4" /> Upload scan
            </button>
          </div>

          <!-- Editor mode -->
          <div v-if="contentMode === 'editor'" class="space-y-2">
            <div class="bg-slate-50 border border-slate-200 rounded-lg p-2 text-xs text-slate-500 flex gap-3 flex-wrap">
              <span>The system auto-generates the official header ({{ type }} No., year) and signature block.</span>
              <span>Type only the body content below.</span>
            </div>
            <RichTextEditor v-model="content" :placeholder="editorTemplates[type] ? undefined : 'Type the body of the issuance here…'" />
          </div>

          <!-- Upload mode -->
          <div v-else class="space-y-3">
            <div class="bg-slate-50 border border-slate-200 rounded-lg p-3 text-sm text-slate-600">
              Upload an already-signed or scanned issuance document. The system will attach a QR verification code.
            </div>
            <p v-if="editingHasScan" class="text-xs text-slate-500">
              Current file: <strong>{{ editing.scan_filename || 'attached scan' }}</strong>. Leave as is to keep the current file.
            </p>
            <input type="file" accept=".pdf,.jpg,.jpeg,.png" @change="handleScan" :disabled="scanReading"
              class="w-full text-sm text-slate-500 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-sm file:font-medium file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100" />
            <p class="text-xs text-slate-400">PDF, JPG, PNG · Max 20 MB</p>
            <div v-if="scanReading" class="flex items-center gap-2 text-xs text-slate-500">
              Reading {{ scanFilename }}…
            </div>
            <div v-else-if="scanFilename" class="flex items-center gap-2 text-xs text-success-600">
              <CheckCircleIcon class="h-4 w-4" /> {{ scanFilename }} selected
            </div>

            <!-- Preview of the actual selected bytes — confirms the file about to be signed
                 matches what's shown above, not just the filename. -->
            <div v-if="scanBase64 && !scanReading" class="border border-slate-200 rounded-lg overflow-hidden bg-slate-100">
              <embed v-if="scanIsPdf" :src="scanBase64" type="application/pdf" class="w-full h-72" />
              <img v-else-if="scanIsImage" :src="scanBase64" class="max-h-72 mx-auto" />
            </div>
          </div>

          <div class="flex justify-between pt-2">
            <AppButton variant="secondary" @click="step = 1">← Back</AppButton>
            <AppButton @click="step = 3" :disabled="!canAdvance()">
              Next: Recipients →
            </AppButton>
          </div>
        </div>
      </AppCard>

      <!-- ── Step 3: Recipients + Release ────────────────────────────────── -->
      <AppCard v-if="step === 3" title="Recipients & Release">
        <div class="space-y-5">
          <div v-if="errorMessages.length" class="bg-red-50 border border-red-200 rounded-lg p-3 text-sm text-red-700 space-y-1">
            <p v-for="(msg, i) in errorMessages" :key="i">{{ msg }}</p>
          </div>

          <RecipientPicker
            v-model="targeting"
            :offices="offices" :divisions="divisions" :users="users"
            :sections="sections" :grade-levels="gradeLevels" :students="students"
          />

          <!-- Summary -->
          <div class="bg-slate-50 border border-slate-200 rounded-lg p-4 text-sm space-y-1">
            <p><span class="text-slate-500">Type:</span> <strong>{{ typeLabels?.[type] }}</strong></p>
            <p><span class="text-slate-500">Title:</span> <strong>{{ title }}</strong></p>
            <p><span class="text-slate-500">Content:</span> {{ contentMode === 'editor' ? content.length + ' characters typed' : scanFilename }}</p>
            <div v-if="contentMode === 'upload' && scanBase64" class="border border-slate-200 rounded-lg overflow-hidden bg-slate-100 mt-1">
              <embed v-if="scanIsPdf" :src="scanBase64" type="application/pdf" class="w-full h-56" />
              <img v-else-if="scanIsImage" :src="scanBase64" class="max-h-56 mx-auto" />
            </div>
            <p><span class="text-slate-500">Recipients:</span> <strong>{{ targetingSummaryParts }}</strong></p>
            <p v-if="!hasAnyRecipientSelected" class="text-xs text-red-600 mt-2">
              ⚠ Select at least one recipient before releasing or saving as draft.
            </p>
            <p v-if="isOcdPath" class="text-xs text-warning-700 mt-2">
              ⚠ OCD will review, countersign and release it. You'll be notified if it's returned.
            </p>
            <p v-else class="text-xs text-warning-700 mt-2">
              ⚠ Releasing is permanent. The issuance will be signed with your digital signature and sent to all recipients.
            </p>
            <p v-if="isCommittee && canSign === false" class="text-xs text-slate-600 mt-2">
              Only the committee chair or co-chair can sign. Save as draft and ask them to sign from the Issuances tab.
            </p>
          </div>

          <div class="flex items-center justify-between pt-2">
            <div class="flex gap-2">
              <AppButton variant="secondary" @click="step = 2">← Back</AppButton>
              <AppButton variant="secondary" :disabled="savingDraft || scanReading || !hasAnyRecipientSelected" :loading="savingDraft" @click="saveDraft">
                {{ savingDraft ? 'Saving…' : 'Save as Draft' }}
              </AppButton>
            </div>
            <AppButton v-if="showSignButton" @click="openPinModal" :disabled="scanReading || !hasAnyRecipientSelected">
              {{ signLabel }}
            </AppButton>
          </div>
        </div>
      </AppCard>

    </div>

    <!-- Digital Signature PIN modal -->
    <DigitalSignaturePin
      v-if="showPinModal"
      :show="showPinModal"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      @cancel="showPinModal = false"
      @confirm="onPinConfirm"
    />

  </AdminLayout>
</template>
