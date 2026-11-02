<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppInput from '@/Components/AppInput.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { useSubmit } from '@/Composables/useSubmit'
import { usePinConfirm } from '@/Composables/usePinConfirm'
import { confirmAction } from '@/Composables/useConfirm.js'
import Swal from 'sweetalert2'
import {
  ArrowDownTrayIcon, BookOpenIcon, DocumentArrowUpIcon, PaperAirplaneIcon, PlusIcon,
  PrinterIcon, TagIcon, TrashIcon, Cog6ToothIcon,
} from '@heroicons/vue/24/outline'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  schoolYear: String,
  quarter: Number,
  types: Array,
  typeId: Number,
  isHead: Boolean,
  isOverseer: Boolean,
  canAdmin: Boolean,
  hasPin: Boolean,
  signatureUri: String,
  unit: Object,
  units: Array,
  memberUnit: Object,
  maxFileMb: Number,
  sheet: Object,
  mine: Array,
  memberSubjects: Array,
  targets: Array,
  overview: Array,
})

const { isSubmitting, submit } = useSubmit()
const { showPinModal, requestPin, confirmPin, cancelPin } = usePinConfirm()

const currentType = computed(() => props.types.find((t) => t.id === props.typeId) ?? props.types[0] ?? null)
const scale = [1, 2, 3, 4, 5]

// ── Navigation (quarter / document / unit) ───────────────────────────────────
const nav = reactive({ quarter: props.quarter, type: props.typeId, unit: props.unit?.id ?? '' })
function go() {
  router.get(route('submission-rating.index'), { quarter: nav.quarter, type: nav.type, unit: nav.unit || undefined }, { preserveScroll: true, preserveState: false })
}

// ── Rubric ───────────────────────────────────────────────────────────────────
const showRubric = ref(false)
const rubric = computed(() => {
  const t = currentType.value
  if (!t) return []
  return [
    { k: 'Quality (Q)', v: t.rubric_quality },
    { k: 'Efficiency (E)', v: t.rubric_efficiency },
    { k: 'Timeliness (T)', v: t.rubric_timeliness },
  ]
})

// ── File / link capture (base64 JSON; Cloudflare blocks multipart) ───────────
function readFile(e, target) {
  const f = e.target.files?.[0]
  if (!f) return
  if (f.size > props.maxFileMb * 1024 * 1024) {
    Swal.fire({ icon: 'warning', title: 'File too large', text: `Files are limited to ${props.maxFileMb} MB. Upload it to Drive and paste the link instead.` })
    e.target.value = ''
    return
  }
  const reader = new FileReader()
  reader.onload = () => {
    target.document_base64 = reader.result
    target.document_name = f.name
  }
  reader.readAsDataURL(f)
}

// ── Member: log own submission ───────────────────────────────────────────────
const mineForm = reactive({ subject_id: '', subject_label: '', document_link: '', document_base64: null, document_name: '' })
const mineFile = ref(null)
function resetMine() {
  Object.assign(mineForm, { subject_id: '', subject_label: '', document_link: '', document_base64: null, document_name: '' })
  if (mineFile.value) mineFile.value.value = ''
}
function submitMine() {
  submit((opts) => router.post(route('submission-rating.entries.store'), {
    document_type_id: currentType.value.id, quarter: props.quarter,
    subject_id: mineForm.subject_id || null, subject_label: mineForm.subject_label || null,
    document_link: mineForm.document_link || null, document_base64: mineForm.document_base64, document_name: mineForm.document_name || null,
  }, opts), { preserveScroll: true, resetOnSuccess: true, onSuccess: resetMine })
}

// ── Unit head: log on behalf ─────────────────────────────────────────────────
const logOpen = ref(false)
const logForm = reactive({ user_id: '', subject_id: '', subject_label: '', submitted_at: '', document_link: '', document_base64: null, document_name: '' })
const logFile = ref(null)
function openLog() {
  Object.assign(logForm, { user_id: '', subject_id: '', subject_label: '', submitted_at: '', document_link: '', document_base64: null, document_name: '' })
  logOpen.value = true
}
function submitLog() {
  submit((opts) => router.post(route('submission-rating.entries.store'), {
    document_type_id: currentType.value.id, quarter: props.quarter,
    user_id: logForm.user_id, subject_id: logForm.subject_id || null, subject_label: logForm.subject_label || null,
    submitted_at: logForm.submitted_at || null,
    document_link: logForm.document_link || null, document_base64: logForm.document_base64, document_name: logForm.document_name || null,
  }, opts), { preserveScroll: true, resetOnSuccess: true, onSuccess: () => { logOpen.value = false } })
}

// ── Unit head: rate rows ─────────────────────────────────────────────────────
const drafts = reactive({})
watch(() => props.sheet?.entries, (list) => {
  for (const e of list ?? []) {
    drafts[e.id] = { quality: e.quality ?? '', efficiency: e.efficiency ?? '', timeliness: e.timeliness ?? '', remarks: e.remarks ?? '', submitted_at: e.submitted_at ?? '', subject_label: e.subject ?? '' }
  }
}, { immediate: true })
const dirty = (e) => {
  const d = drafts[e.id]
  return d && (d.quality !== (e.quality ?? '') || d.efficiency !== (e.efficiency ?? '') || d.timeliness !== (e.timeliness ?? '') || d.remarks !== (e.remarks ?? '') || d.submitted_at !== (e.submitted_at ?? ''))
}
function saveRating(e) {
  const d = drafts[e.id]
  submit((opts) => router.put(route('submission-rating.entries.rate', e.id), {
    quality: d.quality || null, efficiency: d.efficiency || null, timeliness: d.timeliness || null,
    remarks: d.remarks || null, submitted_at: d.submitted_at || null,
  }, opts), { preserveScroll: true, resetOnSuccess: true })
}
async function removeEntry(e) {
  if (!(await confirmAction({ title: 'Remove this submission?', text: 'The record and its attached file will be deleted.', confirmText: 'Remove' }))) return
  submit((opts) => router.delete(route('submission-rating.entries.destroy', e.id), opts), { preserveScroll: true, resetOnSuccess: true })
}

// ── Unit head: sign and send ─────────────────────────────────────────────────
async function sendReport() {
  const c = props.sheet.completeness
  let ack = false
  if (c.missing.length) {
    ack = await confirmAction({
      title: 'Send without everyone?',
      text: `No submission yet from: ${c.missing.join('; ')}. The report will list them as having no submission.`,
      confirmText: 'Send anyway',
    })
    if (!ack) return
  }
  requestPin((pin) => submit((opts) => router.post(route('submission-rating.submit'), {
    unit_id: props.unit.id, document_type_id: currentType.value.id, quarter: props.quarter, acknowledge_missing: ack, pin,
  }, opts), { preserveScroll: true, resetOnSuccess: true }))
}

// ── IPCR tagging ─────────────────────────────────────────────────────────────
const tagEntry = ref(null)
const tagSelected = ref([])
const tagKey = (t) => `${t.type}:${t.id}`
function openTags(e) {
  tagEntry.value = e
  tagSelected.value = e.tags.map(tagKey)
}
function saveTags() {
  const items = tagSelected.value.map((k) => { const [type, id] = k.split(':'); return { type, id: Number(id) } })
  submit((opts) => router.put(route('submission-rating.entries.tags', tagEntry.value.id), { items }, opts), {
    preserveScroll: true, resetOnSuccess: true, onSuccess: () => { tagEntry.value = null },
  })
}
const statusColor = (s) => ({ 'Acknowledged by the CID Chief': 'green', 'Not submitted': 'slate' }[s] ?? 'amber')
const ratingText = (e) => (e.quality ? `${e.quality} / ${e.efficiency ?? '—'} / ${e.timeliness ?? '—'}` : 'Not rated yet')
</script>

<template>
  <Head title="Submission Ratings" />
  <AdminLayout title="Submission Ratings">
    <AppPageHeader title="Submission Ratings" :subtitle="`SY ${schoolYear}`">
      <template #actions>
        <AppButton v-if="canAdmin" variant="secondary" size="sm" as="link" :href="route('submission-rating.types')">
          <Cog6ToothIcon class="h-4 w-4" /> Document types &amp; rubrics
        </AppButton>
      </template>
    </AppPageHeader>

    <!-- Filters -->
    <div class="mb-5 flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
      <AppSelect v-model="nav.quarter" label="Quarter" :show-blank="false" class="w-32" data-help="sr-quarter" @update:modelValue="go">
        <option v-for="q in [1, 2, 3, 4]" :key="q" :value="q">Quarter {{ q }}</option>
      </AppSelect>
      <AppSelect v-model="nav.type" label="Document" :show-blank="false" class="w-72" data-help="sr-type" @update:modelValue="go">
        <option v-for="t in types" :key="t.id" :value="t.id">{{ t.name }}</option>
      </AppSelect>
      <AppSelect v-if="isOverseer && units.length" v-model="nav.unit" label="Academic unit" placeholder="Select a unit" class="w-64" @update:modelValue="go">
        <option v-for="u in units" :key="u.id" :value="u.id">{{ u.name }}</option>
      </AppSelect>
      <AppButton variant="ghost" size="sm" @click="showRubric = !showRubric"><BookOpenIcon class="h-4 w-4" /> {{ showRubric ? 'Hide' : 'Show' }} rubric</AppButton>
    </div>

    <div v-if="showRubric" class="mb-5 grid gap-3 rounded-xl bg-indigo-50/60 p-4 ring-1 ring-indigo-100 md:grid-cols-3">
      <div v-for="r in rubric" :key="r.k">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-indigo-700">{{ r.k }}</h3>
        <p class="mt-1 whitespace-pre-line text-sm text-slate-700">{{ r.v || 'No rubric text has been entered for this document yet.' }}</p>
      </div>
    </div>

    <EmptyState v-if="!types.length" title="No document types yet" subtitle="An administrator adds them under Document types & rubrics." />

    <template v-else>
      <!-- ── Member: submit own document ─────────────────────────────────── -->
      <section v-if="memberUnit" class="mb-6 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" data-help="sr-my-form">
        <header class="border-b border-slate-100 px-5 py-4">
          <h2 class="text-sm font-semibold text-slate-800">Submit a document</h2>
          <p class="text-xs text-slate-500">{{ currentType?.name }} · Quarter {{ quarter }} · {{ memberUnit.name }}. The time you submit is recorded automatically.</p>
        </header>
        <div class="grid gap-3 px-5 py-4 md:grid-cols-4">
          <AppSelect v-if="currentType?.requires_subject && memberSubjects.length" v-model="mineForm.subject_id" label="Subject" placeholder="Select subject">
            <option v-for="s in memberSubjects" :key="s.id" :value="s.id">{{ s.label }}</option>
          </AppSelect>
          <AppInput v-else-if="currentType?.requires_subject" v-model="mineForm.subject_label" label="Subject" placeholder="e.g. CS 3" />
          <div>
            <label class="mb-1.5 block text-xs font-medium text-slate-600">File (max {{ maxFileMb }} MB)</label>
            <input ref="mineFile" type="file" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700" @change="readFile($event, mineForm)">
          </div>
          <AppInput v-model="mineForm.document_link" label="…or a link (Drive, etc.)" type="url" placeholder="https://" />
          <div class="flex items-end">
            <AppButton :disabled="isSubmitting || (!mineForm.document_base64 && !mineForm.document_link)" @click="submitMine">
              <DocumentArrowUpIcon class="h-4 w-4" /> Submit
            </AppButton>
          </div>
        </div>
      </section>

      <section v-if="mine.length" class="mb-6 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
        <header class="border-b border-slate-100 px-5 py-4">
          <h2 class="text-sm font-semibold text-slate-800">My submissions &amp; ratings · Quarter {{ quarter }}</h2>
        </header>
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-50/80">
              <tr>
                <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Document</th>
                <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Submitted</th>
                <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Q / E / T</th>
                <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Remarks</th>
                <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">IPCR evidence</th>
                <th class="px-4 py-2" />
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="e in mine" :key="e.id">
                <td class="px-4 py-2">
                  {{ e.report?.document }}<span v-if="e.subject"> · {{ e.subject }}</span>
                  <div><AppBadge :color="statusColor(e.report?.status_label)">{{ e.report?.status_label }}</AppBadge></div>
                </td>
                <td class="whitespace-nowrap px-4 py-2 text-slate-600">{{ e.date }} {{ e.time }}</td>
                <td class="whitespace-nowrap px-4 py-2 font-medium">{{ ratingText(e) }}</td>
                <td class="px-4 py-2 text-slate-600">{{ e.remarks }}</td>
                <td class="px-4 py-2">
                  <AppButton variant="ghost" size="sm" :disabled="!targets.length" @click="openTags(e)">
                    <TagIcon class="h-4 w-4" /> {{ e.tags.length ? `${e.tags.length} tagged` : 'Tag to IPCR' }}
                  </AppButton>
                </td>
                <td class="whitespace-nowrap px-4 py-2 text-right">
                  <AppActionCell>
                    <AppIconButton intent="open" external v-if="e.document_url" :href="e.document_url" />
                    <AppIconButton intent="delete" label="Remove" v-if="e.report?.editable && !e.quality" @click="removeEntry(e)" />
                  </AppActionCell>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- ── Unit head / overseer: the sheet ──────────────────────────────── -->
      <section v-if="sheet" class="mb-6 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" data-help="sr-sheet">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
          <div>
            <h2 class="text-sm font-semibold text-slate-800">{{ unit.name }} · {{ currentType?.name }} · Q{{ quarter }}</h2>
            <div class="mt-1 flex items-center gap-2 text-xs text-slate-500">
              <AppBadge :color="statusColor(sheet.status_label)">{{ sheet.status_label }}</AppBadge>
              <span v-if="sheet.cycle > 1">Review round {{ sheet.cycle }}</span>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <AppButton v-if="sheet.can_log" variant="secondary" size="sm" @click="openLog"><PlusIcon class="h-4 w-4" /> Log a submission</AppButton>
            <a v-if="sheet.pdf_url" :href="sheet.pdf_url" target="_blank"><AppButton variant="secondary" size="sm"><PrinterIcon class="h-4 w-4" /> This sheet (PDF)</AppButton></a>
            <a :href="sheet.bundle_url" target="_blank"><AppButton variant="secondary" size="sm"><ArrowDownTrayIcon class="h-4 w-4" /> Whole quarter (PDF)</AppButton></a>
          </div>
        </header>

        <div v-if="sheet.returned" class="border-b border-amber-100 bg-amber-50 px-5 py-3 text-sm text-amber-800">
          Returned by {{ sheet.returned.by }}: {{ sheet.returned.reason }}
        </div>

        <!-- Completeness -->
        <div class="border-b border-slate-100 px-5 py-3" data-help="sr-completeness">
          <p class="mb-2 text-xs font-medium text-slate-500">Unit members ({{ sheet.completeness.members.length }})</p>
          <div class="flex flex-wrap gap-1.5">
            <AppBadge v-for="m in sheet.completeness.members" :key="m.user_id" :color="m.entries === 0 ? 'red' : (m.rated === m.entries ? 'green' : 'amber')">
              {{ m.name }} · {{ m.entries === 0 ? 'no submission' : `${m.rated}/${m.entries} rated` }}
            </AppBadge>
          </div>
        </div>

        <EmptyState v-if="!sheet.entries.length" title="No submissions yet" subtitle="Members submit here, or use Log a submission to record one you received." />
        <div v-else class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-50/80">
              <tr>
                <th class="px-4 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Name</th>
                <th v-if="currentType?.requires_subject" class="px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Subject</th>
                <th class="px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Date &amp; time submitted</th>
                <th class="px-2 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">Q</th>
                <th class="px-2 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">E</th>
                <th class="px-2 py-2 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-500">T</th>
                <th class="px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Remarks</th>
                <th class="px-3 py-2" />
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="e in sheet.entries" :key="e.id" data-help="sr-rate">
                <td class="px-4 py-2">
                  <div class="font-medium text-slate-800">{{ e.name }}</div>
                  <div class="text-xs text-slate-500">{{ e.position }} <span v-if="e.via === 'member'">· self-submitted</span></div>
                  <a v-if="e.document_url" :href="e.document_url" target="_blank" class="text-xs font-medium text-indigo-600 hover:underline">{{ e.has_file ? (e.document_name || 'Open file') : 'Open link' }}</a>
                </td>
                <td v-if="currentType?.requires_subject" class="px-3 py-2">{{ e.subject }}</td>
                <td class="px-3 py-2">
                  <input v-if="sheet.can_rate && drafts[e.id]" v-model="drafts[e.id].submitted_at" type="datetime-local" class="w-48 rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <span v-else class="whitespace-nowrap">{{ e.date }} {{ e.time }}</span>
                </td>
                <template v-for="k in ['quality', 'efficiency', 'timeliness']" :key="k">
                  <td class="px-2 py-2 text-center">
                    <select v-if="sheet.can_rate && drafts[e.id]" v-model="drafts[e.id][k]" class="rounded-lg border border-slate-200 bg-white px-1.5 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                      <option value="">—</option>
                      <option v-for="n in scale" :key="n" :value="n">{{ n }}</option>
                    </select>
                    <span v-else class="font-medium">{{ e[k] ?? '—' }}</span>
                  </td>
                </template>
                <td class="px-3 py-2">
                  <input v-if="sheet.can_rate && drafts[e.id]" v-model="drafts[e.id].remarks" type="text" maxlength="500" placeholder="Remarks" class="w-full min-w-[10rem] rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <span v-else class="text-slate-600">{{ e.remarks }}</span>
                </td>
                <td class="whitespace-nowrap px-3 py-2 text-right">
                  <AppButton v-if="sheet.can_rate && dirty(e)" size="sm" :disabled="isSubmitting" @click="saveRating(e)">Save</AppButton>
                  <button v-if="sheet.can_rate" class="ml-2 text-slate-400 hover:text-danger-600" title="Remove" @click="removeEntry(e)"><TrashIcon class="inline h-4 w-4" /></button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <footer v-if="sheet.can_submit" class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-4" data-help="sr-submit">
          <p class="text-xs text-slate-500">
            <template v-if="sheet.completeness.unrated">{{ sheet.completeness.unrated }} submission(s) still need a rating.</template>
            <template v-else-if="!sheet.completeness.entries">Nothing to send yet.</template>
            <template v-else>All submissions are rated. Signing sends the report to the ACIDAA, then the CID Chief.</template>
          </p>
          <AppButton :disabled="isSubmitting || !sheet.completeness.entries || sheet.completeness.unrated > 0" @click="sendReport">
            <PaperAirplaneIcon class="h-4 w-4" /> Sign &amp; send
          </AppButton>
        </footer>
      </section>

      <!-- ── Overseers: every unit ────────────────────────────────────────── -->
      <section v-if="isOverseer && overview.length" class="mb-6 rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70" data-help="sr-overview">
        <header class="border-b border-slate-100 px-5 py-4">
          <h2 class="text-sm font-semibold text-slate-800">All academic units · {{ currentType?.name }} · Q{{ quarter }}</h2>
          <p class="text-xs text-slate-500">Reports waiting for you are in the Approvals Inbox.</p>
        </header>
        <table class="min-w-full text-sm">
          <tbody class="divide-y divide-slate-100">
            <tr v-for="o in overview" :key="o.unit_id">
              <td class="px-5 py-2 font-medium text-slate-800">{{ o.unit }}</td>
              <td class="px-3 py-2 text-slate-600">{{ o.head }}</td>
              <td class="px-3 py-2"><AppBadge :color="statusColor(o.status)">{{ o.status }}</AppBadge></td>
              <td class="px-5 py-2 text-right">
                <AppActionCell>
                  <AppIconButton intent="open" :href="route('submission-rating.index', { quarter, type: typeId, unit: o.unit_id })" />
                </AppActionCell>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <EmptyState v-if="!memberUnit && !sheet && !mine.length && !isOverseer" title="You are not in an academic unit this school year" subtitle="Ask your unit head or the CID office to check your unit assignment." />
    </template>

    <!-- Log on behalf of a member -->
    <AppModal :show="logOpen" title="Log a submission" subtitle="Record a document you received from a unit member." size="lg" @close="logOpen = false">
      <div class="grid gap-3">
        <AppSelect v-model="logForm.user_id" label="Unit member" required placeholder="Select a member">
          <option v-for="m in sheet?.members ?? []" :key="m.id" :value="m.id">{{ m.name }}</option>
        </AppSelect>
        <AppSelect v-if="currentType?.requires_subject && sheet?.subjects.length" v-model="logForm.subject_id" label="Subject" placeholder="Select subject">
          <option v-for="s in sheet.subjects" :key="s.id" :value="s.id">{{ s.label }}</option>
        </AppSelect>
        <AppInput v-else-if="currentType?.requires_subject" v-model="logForm.subject_label" label="Subject" placeholder="e.g. CS 3" />
        <div>
          <label class="mb-1.5 block text-xs font-medium text-slate-600">Date &amp; time received (blank = now)</label>
          <input v-model="logForm.submitted_at" type="datetime-local" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <div>
          <label class="mb-1.5 block text-xs font-medium text-slate-600">File (max {{ maxFileMb }} MB)</label>
          <input ref="logFile" type="file" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700" @change="readFile($event, logForm)">
        </div>
        <AppInput v-model="logForm.document_link" label="…or a link" type="url" placeholder="https://" />
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="logOpen = false">Cancel</AppButton>
        <AppButton :disabled="isSubmitting || !logForm.user_id || (!logForm.document_base64 && !logForm.document_link)" @click="submitLog">Save</AppButton>
      </template>
    </AppModal>

    <!-- Tag a submission to IPCR targets -->
    <AppModal :show="!!tagEntry" title="Tag as IPCR evidence" subtitle="Pick the IPCR V2 targets this document supports. Your supervisor sees it when rating." size="lg" @close="tagEntry = null">
      <div v-for="t in targets" :key="t.ipcr_id" class="mb-4">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t.period }}</h3>
        <label v-for="i in t.items" :key="tagKey(i)" class="mt-1.5 flex items-start gap-2 text-sm text-slate-700">
          <input v-model="tagSelected" type="checkbox" :value="tagKey(i)" class="mt-0.5 rounded border-slate-300 text-indigo-600">
          <span><AppBadge :color="i.type === 'core' ? 'indigo' : 'blue'">{{ i.type === 'core' ? 'Core' : 'Support' }}</AppBadge> {{ i.label }}</span>
        </label>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="tagEntry = null">Cancel</AppButton>
        <AppButton :disabled="isSubmitting" @click="saveTags">Save tags</AppButton>
      </template>
    </AppModal>

    <DigitalSignaturePin :show="showPinModal" :has-pin="hasPin" :signature-uri="signatureUri" :loading="isSubmitting" @confirm="confirmPin" @cancel="cancelPin" />
  </AdminLayout>
</template>
