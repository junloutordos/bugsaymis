<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppSelect from '@/Components/AppSelect.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { DISCIPLINE_FILE_ACCEPT, prepareDisciplineFile, readAsDataUri, formatSize } from '@/Composables/useDisciplineFiles.js'
import {
  ArrowLeftIcon, PrinterIcon, PaperClipIcon, TrashIcon, CheckCircleIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  case: Object,
  student: Object,
  offenses: Array,
  canManage: Boolean,
  canCancel: Boolean,
  remarks: { type: Array, default: () => [] },
  canEditAttachments: Boolean,
  hasPin: Boolean,
})

const c = computed(() => props.case)

const statusColor = (s) => ({
  filed: 'amber',
  received: 'blue',
  under_review: 'indigo',
  resolved: 'green',
  dismissed: 'slate',
  cancelled: 'red',
}[s] || 'slate')

const fmtDate = (d) => d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—'
const fmtDateTime = (d) => d ? new Date(d).toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' }) : '—'

const isClosed = () => ['resolved', 'dismissed', 'cancelled'].includes(c.value.status)

// ── Review ────────────────────────────────────────────────────────────────────
const showReview = ref(false)
const reviewForm = useForm({
  offense_id: props.case.offense_id || '',
  offense_level: props.case.offense_level || '',
  is_bullying: !!props.case.is_bullying,
  threat_level: props.case.threat_level || '',
  remarks: '',
})
function submitReview() {
  reviewForm.put(route('discipline.cases.review', c.value.id), {
    preserveScroll: true, onSuccess: () => { showReview.value = false },
  })
}

// ── Resolve ───────────────────────────────────────────────────────────────────
const showResolve = ref(false)
const resolveForm = useForm({ outcome: 'resolved', sanction: '', resolution: '', pin: '' })
function submitResolve() {
  resolveForm.put(route('discipline.cases.resolve', c.value.id), {
    preserveScroll: true, onSuccess: () => { showResolve.value = false; resolveForm.pin = '' },
  })
}

// ── Intervention ──────────────────────────────────────────────────────────────
const showIntervention = ref(false)
const intvForm = useForm({ intervention_type: '', description: '', start_date: '', end_date: '' })
function submitIntervention() {
  intvForm.post(route('discipline.cases.interventions.store', c.value.id), {
    preserveScroll: true, onSuccess: () => { showIntervention.value = false; intvForm.reset() },
  })
}

// ── Receive (with optional PIN signing) ───────────────────────────────────────
const showReceivePin = ref(false)
const receivePin = ref('')
function receive() {
  if (props.hasPin) { showReceivePin.value = true; return }
  router.put(route('discipline.cases.receive', c.value.id), {}, { preserveScroll: true })
}
function confirmReceive() {
  router.put(route('discipline.cases.receive', c.value.id), { pin: receivePin.value }, {
    preserveScroll: true, onSuccess: () => { showReceivePin.value = false; receivePin.value = '' },
  })
}

// ── Cancel / Reopen / Remarks ────────────────────────────────────────────────
const showCancel = ref(false)
const cancelForm = useForm({ reason: '' })
function submitCancel() {
  cancelForm.put(route('discipline.cases.cancel', c.value.id), {
    preserveScroll: true, onSuccess: () => { showCancel.value = false; cancelForm.reset() },
  })
}

const showReopen = ref(false)
const reopenForm = useForm({ reason: '' })
function submitReopen() {
  reopenForm.put(route('discipline.cases.reopen', c.value.id), {
    preserveScroll: true, onSuccess: () => { showReopen.value = false; reopenForm.reset() },
  })
}

const remarkForm = useForm({ body: '', visible_to_filer: false })
function submitRemark() {
  remarkForm.post(route('discipline.cases.remarks.store', c.value.id), {
    preserveScroll: true, onSuccess: () => remarkForm.reset(),
  })
}
const remarkLabel = (t) => ({ remark: 'Remark', cancel: 'Cancelled', resolve: 'Resolved', dismiss: 'Dismissed', reopen: 'Reopened' }[t] || t)
const remarkColor = (t) => ({ cancel: 'red', resolve: 'green', dismiss: 'slate', reopen: 'amber' }[t] || 'blue')

// ── Attachments (base64 → JSON, Cloudflare-safe) ──────────────────────────────
const uploading = ref(false)
const preparing = ref(false)
const uploadError = ref('')
const fileInput = ref(null)
const pending = ref([]) // [{ file, caption }]

async function onFile(e) {
  uploadError.value = ''
  preparing.value = true
  try {
    for (const f of Array.from(e.target.files || [])) {
      const { file, error } = await prepareDisciplineFile(f)
      if (error) { uploadError.value = error; continue }
      pending.value.push({ file, caption: '' })
    }
  } finally {
    preparing.value = false
    if (fileInput.value) fileInput.value.value = ''
  }
}

async function uploadPending() {
  if (pending.value.some(x => !x.caption.trim())) {
    uploadError.value = 'Describe each attachment (caption) so it can be identified in the printed report.'
    return
  }
  uploadError.value = ''
  uploading.value = true
  try {
    for (const x of [...pending.value]) {
      try {
        await axios.post(route('discipline.cases.attachments.store', c.value.id), {
          file_base64: await readAsDataUri(x.file), file_name: x.file.name, caption: x.caption.trim(),
        })
        pending.value = pending.value.filter(p => p !== x)
      } catch (err) {
        const d = err?.response?.data
        uploadError.value = d?.errors?.file_base64?.[0] || d?.errors?.caption?.[0] || d?.message || `Upload failed for "${x.file.name}".`
        break
      }
    }
    router.reload({ only: ['case'] })
  } finally {
    uploading.value = false
  }
}

const editingId = ref(null)
const editCaption = ref('')
function startEdit(a) { editingId.value = a.id; editCaption.value = a.caption || '' }
function saveCaption(a) {
  if (!editCaption.value.trim()) return
  router.put(route('discipline.cases.attachments.update', [c.value.id, a.id]), { caption: editCaption.value.trim() }, {
    preserveScroll: true, onSuccess: () => { editingId.value = null },
  })
}
async function deleteAttachment(a) {
  const ok = await confirmDelete('Remove this attachment?')
  if (ok) {
    router.delete(route('discipline.cases.attachments.destroy', [c.value.id, a.id]), { preserveScroll: true })
  }
}

function printPdf() {
  window.open(route('discipline.cases.pdf', c.value.id), '_blank')
}
</script>

<template>
  <Head :title="`Case ${c.case_no}`" />
  <AdminLayout :title="`Case ${c.case_no}`">
    <div class="max-w-4xl mx-auto space-y-5">
      <Link :href="route('discipline.cases.index')" class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-700">
        <ArrowLeftIcon class="w-4 h-4" /> Back to cases
      </Link>

      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <div class="flex items-center gap-3">
            <h1 class="text-xl font-semibold text-slate-800">{{ c.case_no }}</h1>
            <AppBadge :color="statusColor(c.status)">{{ c.status.replace('_', ' ') }}</AppBadge>
            <AppBadge v-if="c.is_bullying" color="red">Bullying</AppBadge>
          </div>
          <p class="text-sm text-slate-500 mt-1">Filed by {{ c.filer?.name }} · {{ fmtDate(c.date_filed) }}</p>
        </div>
        <div class="flex gap-2">
          <AppButton variant="secondary" @click="printPdf">
            <PrinterIcon class="w-4 h-4" /> Print
          </AppButton>
        </div>
      </div>

      <!-- Cancelled banner -->
      <div v-if="c.status === 'cancelled'" class="rounded-xl border border-danger-100 bg-danger-50/50 p-5 space-y-1">
        <h3 class="font-semibold text-danger-700">Case cancelled</h3>
        <p class="text-sm text-slate-700 whitespace-pre-wrap">{{ c.cancel_reason }}</p>
        <p class="text-xs text-slate-500">Cancelled by {{ c.canceller?.name }} · {{ fmtDateTime(c.cancelled_at) }}</p>
      </div>

      <!-- Action bar -->
      <AppCard v-if="(canManage && !isClosed()) || canCancel || (canManage && isClosed())">
        <div class="flex flex-wrap gap-2">
          <template v-if="canManage && !isClosed()">
            <AppButton v-if="c.status === 'filed'" @click="receive">Mark Received</AppButton>
            <AppButton v-if="['received','under_review'].includes(c.status)" @click="showReview = !showReview">Review / Classify</AppButton>
            <AppButton v-if="['received','under_review'].includes(c.status)" variant="success" @click="showResolve = !showResolve">Resolve / Dismiss</AppButton>
            <AppButton variant="secondary" @click="showIntervention = !showIntervention">Add Intervention</AppButton>
          </template>
          <AppButton v-if="canManage && isClosed()" variant="secondary" @click="showReopen = !showReopen">Reopen case</AppButton>
          <button v-if="canCancel" @click="showCancel = !showCancel" class="ml-auto text-sm text-danger-600 hover:text-danger-700 px-3 py-2 rounded-lg">Cancel case</button>
        </div>
      </AppCard>

      <AppCard v-if="showCancel" title="Cancel this case" subtitle="Explain why. The reason is kept in the case record and the other party is notified.">
        <div class="space-y-3">
          <AppTextarea v-model="cancelForm.reason" :rows="3" label="Reason" required :error="cancelForm.errors.reason || cancelForm.errors.status" />
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" @click="showCancel = false">Keep case</AppButton>
            <AppButton variant="danger" :loading="cancelForm.processing" :disabled="cancelForm.reason.trim().length < 10" @click="submitCancel">Cancel case</AppButton>
          </div>
        </div>
      </AppCard>

      <AppCard v-if="showReopen" title="Reopen this case" subtitle="The case returns to Under Review and can be resolved again.">
        <div class="space-y-3">
          <AppTextarea v-model="reopenForm.reason" :rows="3" label="Reason for reopening" required :error="reopenForm.errors.reason || reopenForm.errors.status" />
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" @click="showReopen = false">Close</AppButton>
            <AppButton :loading="reopenForm.processing" :disabled="reopenForm.reason.trim().length < 10" @click="submitReopen">Reopen</AppButton>
          </div>
        </div>
      </AppCard>

      <!-- Receive PIN panel -->
      <AppCard v-if="showReceivePin" title="Sign &amp; Receive" subtitle="Enter your signature PIN to digitally sign as the receiving officer.">
        <div class="flex items-end gap-3">
          <AppInput v-model="receivePin" type="password" inputmode="numeric" autocomplete="off" label="Signature PIN" class="w-48" />
          <AppButton :disabled="!receivePin" @click="confirmReceive">Sign &amp; Receive</AppButton>
          <AppButton variant="secondary" @click="showReceivePin = false">Cancel</AppButton>
        </div>
      </AppCard>

      <!-- Review form -->
      <AppCard v-if="showReview" title="Review &amp; Classify">
        <div class="space-y-4">
          <div class="grid sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Offense</label>
              <select v-model="reviewForm.offense_id" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <option value="">—</option>
                <option v-for="o in offenses" :key="o.id" :value="o.id">L{{ o.level }} · {{ o.title }}</option>
              </select>
            </div>
            <AppSelect v-model="reviewForm.offense_level" label="Level" placeholder="—">
              <option value="1">Level 1</option>
              <option value="2">Level 2</option>
              <option value="3">Level 3</option>
            </AppSelect>
          </div>
          <div class="flex flex-wrap gap-4 items-end">
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" v-model="reviewForm.is_bullying" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Bullying
            </label>
            <AppSelect v-if="reviewForm.is_bullying" v-model="reviewForm.threat_level" label="Threat level" placeholder="—" class="w-48">
              <option value="low">Low</option>
              <option value="medium">Medium</option>
              <option value="high">High (24h response)</option>
            </AppSelect>
          </div>
          <AppTextarea v-model="reviewForm.remarks" :rows="3" label="Remarks" />
          <div class="flex justify-end">
            <AppButton :loading="reviewForm.processing" @click="submitReview">Save review</AppButton>
          </div>
        </div>
      </AppCard>

      <!-- Resolve form -->
      <AppCard v-if="showResolve" title="Resolve / Dismiss">
        <div class="space-y-4">
          <AppSelect v-model="resolveForm.outcome" label="Outcome" :show-blank="false" class="w-48">
            <option value="resolved">Resolved</option>
            <option value="dismissed">Dismissed</option>
          </AppSelect>
          <AppTextarea v-if="resolveForm.outcome === 'resolved'" v-model="resolveForm.sanction" :rows="3" label="Sanction / Action" />
          <AppTextarea v-model="resolveForm.resolution" :rows="3" label="Resolution notes" required :error="resolveForm.errors.resolution" />
          <div v-if="hasPin">
            <AppInput v-model="resolveForm.pin" type="password" inputmode="numeric" autocomplete="off" label="Signature PIN" required class="w-40" />
            <p class="text-xs text-slate-400 mt-1">Digitally signs the resolution.</p>
          </div>
          <div class="flex justify-end">
            <AppButton variant="success" :loading="resolveForm.processing" @click="submitResolve">Submit</AppButton>
          </div>
        </div>
      </AppCard>

      <!-- Intervention form -->
      <AppCard v-if="showIntervention" title="Add Intervention">
        <div class="space-y-4">
          <div class="grid sm:grid-cols-2 gap-4">
            <AppInput v-model="intvForm.intervention_type" label="Type" required placeholder="Warning, Counseling, Suspension…" />
            <div class="grid grid-cols-2 gap-2">
              <AppInput v-model="intvForm.start_date" type="date" label="Start" />
              <AppInput v-model="intvForm.end_date" type="date" label="End" />
            </div>
          </div>
          <AppTextarea v-model="intvForm.description" :rows="2" label="Description" />
          <div class="flex justify-end">
            <AppButton :loading="intvForm.processing" @click="submitIntervention">Add</AppButton>
          </div>
        </div>
      </AppCard>

      <!-- Details -->
      <AppCard>
        <div class="space-y-4">
          <div class="grid sm:grid-cols-2 gap-4 text-sm">
            <div><div class="text-xs text-slate-400 uppercase tracking-wide">Student</div><div class="text-slate-700 font-medium">{{ student.name }}</div></div>
            <div><div class="text-xs text-slate-400 uppercase tracking-wide">Grade / Section</div><div class="text-slate-700">{{ student.grade_section || c.filer_section_snapshot || '—' }}</div></div>
            <div><div class="text-xs text-slate-400 uppercase tracking-wide">Offense</div><div class="text-slate-700">{{ c.offense?.title || c.nature_of_offense || '—' }} <span v-if="c.offense_level" class="text-slate-400">(L{{ c.offense_level }})</span></div></div>
            <div><div class="text-xs text-slate-400 uppercase tracking-wide">Incident</div><div class="text-slate-700">{{ fmtDate(c.incident_date) }} {{ c.incident_time }} · {{ c.place || '—' }}</div></div>
          </div>
          <div>
            <div class="text-xs text-slate-400 uppercase tracking-wide mb-1">Narrative</div>
            <p class="text-sm text-slate-700 whitespace-pre-wrap">{{ c.narrative }}</p>
          </div>
          <div v-if="c.other_witnesses">
            <div class="text-xs text-slate-400 uppercase tracking-wide mb-1">Other witnesses</div>
            <p class="text-sm text-slate-700">{{ c.other_witnesses }}</p>
          </div>
          <div v-if="c.interventions_done">
            <div class="text-xs text-slate-400 uppercase tracking-wide mb-1">Interventions done (stated)</div>
            <p class="text-sm text-slate-700 whitespace-pre-wrap">{{ c.interventions_done }}</p>
          </div>
        </div>
      </AppCard>

      <!-- Resolution -->
      <div v-if="['resolved', 'dismissed'].includes(c.status)" class="bg-success-50/50 rounded-xl border border-success-100 p-6 space-y-3">
        <div class="flex items-center gap-2 text-success-700"><CheckCircleIcon class="w-5 h-5" /><h3 class="font-semibold">{{ c.status === 'dismissed' ? 'Dismissed' : 'Resolution' }}</h3></div>
        <div v-if="c.sanction"><div class="text-xs text-slate-400 uppercase tracking-wide mb-1">Sanction</div><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ c.sanction }}</p></div>
        <div><div class="text-xs text-slate-400 uppercase tracking-wide mb-1">Notes</div><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ c.resolution }}</p></div>
        <p class="text-xs text-slate-500">Resolved by {{ c.resolver?.name }} · {{ fmtDateTime(c.resolved_at) }}</p>
      </div>

      <!-- Interventions list -->
      <AppCard v-if="c.interventions?.length" title="Interventions">
        <ul class="space-y-2">
          <li v-for="iv in c.interventions" :key="iv.id" class="text-sm border-b border-slate-50 pb-2 last:border-0">
            <span class="font-medium text-slate-700">{{ iv.intervention_type }}</span>
            <span class="text-slate-400"> · {{ iv.imposer?.name }}</span>
            <p v-if="iv.description" class="text-slate-600">{{ iv.description }}</p>
            <p v-if="iv.start_date" class="text-xs text-slate-400">{{ fmtDate(iv.start_date) }} → {{ fmtDate(iv.end_date) }}</p>
          </li>
        </ul>
      </AppCard>

      <!-- Attachments -->
      <AppCard title="Attachments">
        <template #header>
          <label v-if="canEditAttachments" class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 cursor-pointer">
            <PaperClipIcon class="w-4 h-4" /> {{ uploading ? 'Uploading…' : preparing ? 'Preparing…' : 'Add file' }}
            <input ref="fileInput" type="file" multiple :accept="DISCIPLINE_FILE_ACCEPT" class="hidden" @change="onFile" :disabled="uploading || preparing" />
          </label>
        </template>
        <p v-if="uploadError" class="text-xs text-rose-600 mb-2">{{ uploadError }}</p>
        <div v-if="pending.length" class="mb-3 space-y-2">
          <div v-for="(x, i) in pending" :key="i" class="rounded-lg border border-slate-200 p-2 space-y-2">
            <div class="flex items-center justify-between text-sm">
              <span class="truncate text-slate-700">{{ x.file.name }} <span class="text-xs text-slate-400">{{ formatSize(x.file.size) }}</span></span>
              <button type="button" class="text-xs text-slate-400 hover:text-rose-600" @click="pending.splice(i, 1)">Remove</button>
            </div>
            <input v-model="x.caption" type="text" maxlength="255" placeholder="What does this show? (required)"
                   class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <AppButton :loading="uploading" @click="uploadPending">Upload {{ pending.length }} file{{ pending.length > 1 ? 's' : '' }}</AppButton>
        </div>
        <ul v-if="c.attachments?.length" class="space-y-2">
          <li v-for="a in c.attachments" :key="a.id" class="flex flex-wrap items-center justify-between text-sm border-b border-slate-50 pb-2 last:border-0">
            <a :href="route('discipline.cases.attachments.show', [c.id, a.id])" target="_blank" class="flex items-center gap-3 text-indigo-600 hover:underline min-w-0">
              <img v-if="a.mime_type?.startsWith('image/')" :src="route('discipline.cases.attachments.show', [c.id, a.id])" alt="" class="w-10 h-10 rounded object-cover shrink-0" loading="lazy" />
              <span class="shrink-0 rounded bg-indigo-50 px-2 py-0.5 text-xs font-semibold text-indigo-700">Annex {{ a.annex_label }}</span>
              <span class="truncate">{{ a.caption || a.file_name }}</span>
            </a>
            <button v-if="canEditAttachments && editingId !== a.id" type="button" class="text-xs text-slate-400 hover:text-indigo-600 ml-2" @click="startEdit(a)">Edit caption</button>
            <AppIconButton v-if="canEditAttachments" label="Remove attachment" variant="danger" size="sm" @click="deleteAttachment(a)">
              <TrashIcon class="w-4 h-4" />
            </AppIconButton>
            <div v-if="editingId === a.id" class="w-full mt-2 flex gap-2">
              <input v-model="editCaption" type="text" maxlength="255" @keyup.enter="saveCaption(a)"
                     class="flex-1 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <AppButton size="sm" @click="saveCaption(a)">Save</AppButton>
              <AppButton size="sm" variant="secondary" @click="editingId = null">Cancel</AppButton>
            </div>
          </li>
        </ul>
        <p v-else class="text-sm text-slate-400">No attachments.</p>
      </AppCard>

      <!-- Remarks & activity -->
      <AppCard title="Remarks &amp; Activity">
        <div v-if="canManage" class="mb-4 space-y-2">
          <AppTextarea v-model="remarkForm.body" :rows="2" label="Add a remark" :error="remarkForm.errors.body" />
          <div class="flex items-center justify-between gap-3">
            <label class="flex items-center gap-2 text-sm text-slate-600">
              <input type="checkbox" v-model="remarkForm.visible_to_filer" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Visible to filer
            </label>
            <AppButton size="sm" :loading="remarkForm.processing" :disabled="!remarkForm.body.trim()" @click="submitRemark">Add remark</AppButton>
          </div>
        </div>
        <ul v-if="remarks.length" class="space-y-3">
          <li v-for="r in remarks" :key="r.id" class="text-sm border-b border-slate-50 pb-3 last:border-0">
            <div class="flex flex-wrap items-center gap-2">
              <AppBadge :color="remarkColor(r.type)">{{ remarkLabel(r.type) }}</AppBadge>
              <span class="font-medium text-slate-700">{{ r.user?.name }}</span>
              <span class="text-xs text-slate-400">{{ fmtDateTime(r.created_at) }}</span>
              <span v-if="canManage && r.type === 'remark'" class="text-xs text-slate-400">{{ r.visible_to_filer ? '· visible to filer' : '· internal' }}</span>
            </div>
            <p class="text-slate-600 whitespace-pre-wrap mt-1">{{ r.body }}</p>
          </li>
        </ul>
        <p v-else class="text-sm text-slate-400">No remarks yet.</p>
      </AppCard>

      <!-- Timeline -->
      <AppCard title="Case Timeline">
        <ol class="relative border-l border-slate-200 ml-2 space-y-4">
          <li v-for="snap in c.approval_snapshots" :key="snap.id" class="ml-4">
            <div class="absolute -left-1.5 w-3 h-3 rounded-full bg-indigo-500"></div>
            <p class="text-sm font-medium text-slate-700 capitalize">{{ (snap.step || '').replace('discipline_', '').replace('_', ' ') }}</p>
            <p class="text-xs text-slate-500">{{ snap.name_snapshot }} · {{ fmtDateTime(snap.signed_at) }}</p>
            <p v-if="snap.remarks" class="text-xs text-slate-600 mt-0.5">{{ snap.remarks }}</p>
          </li>
          <li v-if="!c.approval_snapshots?.length" class="ml-4 text-sm text-slate-400">No timeline entries.</li>
        </ol>
      </AppCard>
    </div>
  </AdminLayout>
</template>
