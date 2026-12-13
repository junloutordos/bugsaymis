<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { confirmAction } from '@/Composables/useConfirm.js'
import { useSubmit } from '@/Composables/useSubmit'
import { CheckCircleIcon, ClockIcon, PrinterIcon, DocumentArrowDownIcon, PaperClipIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object, certification: Object })
const { isSubmitting, submit } = useSubmit()

const status = computed(() => props.certification.status)
const slots = computed(() => props.certification.slots)
const signedCodes = computed(() => slots.value.filter((s) => s.signed).map((s) => s.code))
const inFlow = computed(() => ['in_certification', 'approved', 'paid', 'closed'].includes(status.value))

const STEPS = computed(() => [
  { key: 'computed', label: 'Computed', done: status.value !== 'draft' },
  { key: 'submitted', label: 'Submitted', done: inFlow.value },
  { key: 'a', label: 'Services rendered', sub: 'A', done: ['A1', 'A2'].every((c) => signedCodes.value.includes(c)) },
  { key: 'b', label: 'Cash available', sub: 'B', done: signedCodes.value.includes('B') },
  { key: 'c', label: 'Approved', sub: 'C', done: signedCodes.value.includes('C') },
  { key: 'd', label: 'Paid', sub: 'D', done: signedCodes.value.includes('D') },
  { key: 'released', label: 'Released', done: status.value === 'closed' },
])
const currentIndex = computed(() => { const i = STEPS.value.findIndex((s) => !s.done); return i === -1 ? STEPS.value.length : i })

const when = (iso) => (iso ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')
const EVENT = { submitted: 'Submitted for certification', signed: 'Signed', reopened: 'Reopened', released: 'Released', scan_uploaded: 'Wet-signed scan filed' }

// ── actions ─────────────────────────────────────────────────────────────────
async function doSubmit() {
  if (!(await confirmAction({ title: 'Submit for certification?', text: 'The payroll locks, and the signatories are fixed to the people holding the slots right now. Reopening voids any signatures.', confirmText: 'Submit' }))) return
  submit((opts) => router.post(route('payroll.workbench.submit', props.period.id), {}, { ...opts, preserveScroll: true }))
}

async function doRelease() {
  if (!(await confirmAction({ title: 'Release this payroll?', text: 'Loan payments are posted and payslips become available to employees. This closes the payroll.', confirmText: 'Release' }))) return
  submit((opts) => router.post(route('payroll.workbench.release', props.period.id), {}, { ...opts, preserveScroll: true }))
}

const signing = ref(null)
const pinError = ref('')
const pinBusy = ref(false)
async function onPin(pin) {
  pinBusy.value = true
  pinError.value = ''
  try {
    await axios.post(route('payroll.workbench.sign', props.period.id), { slot: signing.value, pin })
    signing.value = null
    router.reload({ preserveScroll: true })
  } catch (e) {
    pinError.value = e.response?.data?.errors?.pin?.[0] ?? e.response?.data?.message ?? 'Could not sign.'
  } finally {
    pinBusy.value = false
  }
}
const slotLabel = (code) => slots.value.find((s) => s.code === code)

const reopening = ref(false)
const reason = ref('')
function doReopen() {
  submit((opts) => router.post(route('payroll.workbench.reopen', props.period.id), { reason: reason.value }, { ...opts, preserveScroll: true, onSuccess: () => { reopening.value = false; reason.value = '' } }))
}

const uploading = ref(false)
const scanError = ref('')
function pickScan(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (!file) return
  if (file.size > 10 * 1024 * 1024) { scanError.value = 'The file is larger than 10 MB.'; return }
  const reader = new FileReader()
  reader.onload = async () => {
    uploading.value = true
    scanError.value = ''
    try {
      await axios.post(route('payroll.workbench.scan.store', props.period.id), { file_base64: reader.result, filename: file.name })
      router.reload({ preserveScroll: true })
    } catch (err) {
      scanError.value = err.response?.data?.message ?? 'Upload failed.'
    } finally {
      uploading.value = false
    }
  }
  reader.readAsDataURL(file)
}
</script>

<template>
  <section data-help="payroll-certification" class="space-y-4 rounded-xl bg-white p-4 ring-1 ring-slate-200/70" aria-label="Certification">
    <ol class="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
      <li v-for="(s, i) in STEPS" :key="s.key" class="flex items-start gap-2">
        <CheckCircleIcon v-if="s.done" class="mt-0.5 h-5 w-5 shrink-0 text-success-600" />
        <ClockIcon v-else :class="['mt-0.5 h-5 w-5 shrink-0', i === currentIndex ? 'text-indigo-600' : 'text-slate-300']" />
        <div class="min-w-0">
          <p :class="['text-sm leading-tight', i === currentIndex ? 'font-semibold text-slate-900' : 'text-slate-600']">{{ s.label }}</p>
          <p v-if="s.sub" class="text-[11px] text-slate-400">Box {{ s.sub }}</p>
        </div>
      </li>
    </ol>

    <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
      <li v-for="s in slots" :key="s.code" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
        <div class="min-w-0">
          <p class="truncate font-medium text-slate-800">{{ s.name || 'No holder set' }}</p>
          <p class="text-xs text-slate-500">Box {{ s.box }} · {{ s.designation }}</p>
        </div>
        <span v-if="s.signed" class="inline-flex items-center gap-1 text-xs text-success-700"><CheckCircleIcon class="h-4 w-4" /> Signed {{ when(s.signed_at) }}</span>
        <span v-else-if="s.is_next" class="text-xs font-medium text-indigo-700">Waiting for signature</span>
        <span v-else class="text-xs text-slate-400">{{ inFlow ? 'Not yet' : '—' }}</span>
      </li>
    </ul>

    <p v-if="inFlow && !certification.hasPin && certification.mySlots.length" class="rounded-lg bg-warning-50 px-3 py-2 text-sm text-warning-700">Set your signature PIN first: Profile → Digital Signature. Payroll signing needs your own PIN.</p>

    <div data-help="payroll-actions" class="flex flex-wrap items-center gap-2">
      <AppButton v-if="certification.canSubmit" :loading="isSubmitting" @click="doSubmit">Submit for certification</AppButton>
      <AppButton v-for="code in certification.mySlots" :key="code" :disabled="!certification.hasPin" @click="signing = code; pinError = ''">Sign as box {{ slotLabel(code).box }}{{ ['A1', 'A2'].includes(code) ? ` (${slotLabel(code).designation})` : '' }}</AppButton>
      <AppButton v-if="certification.canRelease" variant="success" :loading="isSubmitting" @click="doRelease">Release payroll</AppButton>

      <span class="mx-1 hidden h-6 w-px bg-slate-200 sm:block" />
      <AppButton as="a" :href="route('payroll.workbench.form.pdf', [period.id, { mode: 'signed' }])" target="_blank" variant="secondary" size="sm"><PrinterIcon class="h-4 w-4" /> Print with e-signatures</AppButton>
      <AppButton as="a" :href="route('payroll.workbench.form.pdf', [period.id, { mode: 'blank' }])" target="_blank" variant="secondary" size="sm"><PrinterIcon class="h-4 w-4" /> Print blank (wet ink)</AppButton>
      <AppButton as="a" :href="route('payroll.workbench.form.xlsx', period.id)" variant="secondary" size="sm"><DocumentArrowDownIcon class="h-4 w-4" /> Excel</AppButton>

      <AppButton v-if="certification.canReopen" variant="secondary" size="sm" class="sm:ml-auto" @click="reopening = true">Reopen to edit</AppButton>
    </div>

    <div data-help="payroll-scan" class="flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3 text-sm">
      <span class="inline-flex items-center gap-1 text-slate-600"><PaperClipIcon class="h-4 w-4" /> Wet-signed copy:</span>
      <a v-if="certification.scan.present" :href="route('payroll.workbench.scan.show', period.id)" target="_blank" class="text-indigo-700 hover:underline">View filed scan ({{ when(certification.scan.uploaded_at) }})</a>
      <span v-else class="text-slate-400">not filed yet</span>
      <label v-if="certification.canUploadScan" class="cursor-pointer rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-medium text-slate-700 hover:border-indigo-300">
        {{ uploading ? 'Uploading…' : certification.scan.present ? 'Replace scan' : 'File signed scan' }}
        <input type="file" accept="application/pdf,image/jpeg,image/png" class="sr-only" :disabled="uploading" @change="pickScan" />
      </label>
      <span v-if="scanError" class="text-xs text-danger-600">{{ scanError }}</span>
    </div>

    <details v-if="certification.events.length" class="text-sm">
      <summary class="cursor-pointer select-none text-slate-600">History</summary>
      <ul class="mt-2 space-y-1 text-xs text-slate-600">
        <li v-for="(e, i) in certification.events" :key="i">{{ EVENT[e.event] ?? e.event }}<span v-if="e.meta?.slot"> — box {{ e.meta.slot }}</span><span v-if="e.reason"> — “{{ e.reason }}”</span><span class="text-slate-400"> · {{ e.by }}, {{ when(e.at) }}</span></li>
      </ul>
    </details>

    <DigitalSignaturePin :show="!!signing" :has-pin="true" :signature-uri="$page.props.auth.user.electronic_signature" :loading="pinBusy" :server-error="pinError" confirm-label="Sign payroll" @confirm="onPin" @cancel="signing = null" />

    <AppModal :show="reopening" title="Reopen this payroll" size="md" @close="reopening = false">
      <form class="space-y-3 text-sm" @submit.prevent="doReopen">
        <p class="text-slate-700">Reopening voids every signature and unlocks the payroll for editing. Everyone must sign again after you submit it.</p>
        <AppTextarea v-model="reason" label="Reason" required placeholder="e.g. BIR amount for one employee was wrong" />
        <div class="flex justify-end gap-2"><AppButton type="button" variant="secondary" @click="reopening = false">Cancel</AppButton><AppButton type="submit" variant="danger" :loading="isSubmitting" :disabled="reason.trim().length < 5">Reopen</AppButton></div>
      </form>
    </AppModal>
  </section>
</template>
