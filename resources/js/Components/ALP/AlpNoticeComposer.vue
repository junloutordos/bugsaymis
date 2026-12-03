<script setup>
// The ALP notice form, shared by a club's Notices tab and the Notices register. Posting from the register lets the
// ALP Coordinator reach all clubs (or a chosen few) without opening each one. Reviews before publishing.
import { ref, reactive, computed, watch } from 'vue'
import axios from 'axios'
import { PaperClipIcon, XMarkIcon, EyeIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AlpNoticeCard from '@/Components/ALP/AlpNoticeCard.vue'
import AlpRichField from '@/Pages/CID/ALP/Partials/AlpRichField.vue'
import { notifySuccess, notifyError } from '@/Composables/useConfirm'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { CATEGORIES, SUSPENDING, MEMO_REQUIRED, categoryMeta, readFiles, fileSize } from '@/Utils/alpNotice'

const { showError } = useErrorHandler()

const props = defineProps({
  show: { type: Boolean, default: false },
  editing: { type: Object, default: null },
  schoolYearId: { type: Number, required: true },
  clubs: { type: Array, default: () => [] },          // clubs the user may post to: [{ id, name }]
  canPostToAll: { type: Boolean, default: false },
  fixedClub: { type: Boolean, default: false },       // club tab: the notice is for the one club in `clubs`
})
const emit = defineEmits(['close', 'saved'])

const blank = () => ({
  category: 'class_suspension', title: '', body: '', memo_no: '', issued_by: '',
  date_issued: new Date().toLocaleDateString('en-CA'), effective_from: '', effective_to: '',
  audience: 'selected', clubIds: [], record_only: false, files: [],
})
const step = ref('form') // form | preview
const form = reactive(blank())
const errors = ref({})
const saving = ref(false)
const removedIds = ref([]) // attachments already on the notice that are to be taken down on save
const picking = ref(false)

const suspending = computed(() => SUSPENDING.includes(form.category))
const memoRequired = computed(() => MEMO_REQUIRED.includes(form.category))
const err = (key) => errors.value[key]?.[0] ?? null
const oneClub = computed(() => props.fixedClub || props.clubs.length === 1)

// Open (or reopen) the form fresh whenever the modal is shown.
watch(() => props.show, (open) => {
  if (!open) return
  step.value = 'form'
  errors.value = {}
  removedIds.value = []
  Object.assign(form, blank())
  if (props.editing) {
    const n = props.editing
    Object.assign(form, {
      category: n.category, title: n.title, body: n.body ?? '', memo_no: n.memo_no ?? '', issued_by: n.issued_by ?? '',
      date_issued: n.date_issued, effective_from: n.effective_from ?? '', effective_to: n.effective_to ?? '',
      audience: n.audience, record_only: n.record_only, files: [],
    })
  } else if (oneClub.value) {
    form.clubIds = props.clubs.map((c) => c.id)
  } else if (props.canPostToAll) {
    form.audience = 'all' // the ALP Coordinator's usual case: a memo for every club
  }
})

// A memo issued more than a week ago is almost certainly already known: default to "record only" (still changeable).
watch(() => form.date_issued, (d) => {
  if (props.editing || !d) return
  form.record_only = (Date.now() - new Date(`${d}T00:00:00`).getTime()) / 86_400_000 > 7
})

const allSelected = computed(() => props.clubs.length > 0 && form.clubIds.length === props.clubs.length)
const toggleAllClubs = () => { form.clubIds = allSelected.value ? [] : props.clubs.map((c) => c.id) }
const audienceLabel = computed(() => {
  if (form.audience === 'all') return 'all open ALP clubs'
  const names = props.clubs.filter((c) => form.clubIds.includes(c.id)).map((c) => c.name)
  return names.length > 2 ? `${names.length} clubs` : names.join(' and ') || 'the chosen clubs'
})

const keptFiles = computed(() => (props.editing?.files ?? []).filter((f) => !removedIds.value.includes(f.id)))

async function pickFiles(event) {
  picking.value = true
  try {
    form.files = [...form.files, ...(await readFiles(event.target.files))].slice(0, 5 - keptFiles.value.length)
  } catch (e) {
    notifyError(e.message, 'Attachment not added')
  } finally {
    picking.value = false
    event.target.value = ''
  }
}

const previewNotice = computed(() => ({
  id: 0, status: 'published', category: form.category, title: form.title || 'Untitled notice', body: form.body,
  memo_no: form.memo_no, issued_by: form.issued_by, date_issued: form.date_issued,
  effective_from: form.effective_from || null, effective_to: form.effective_to || form.effective_from || null,
  audience: form.audience, clubs: props.clubs.filter((c) => form.clubIds.includes(c.id)),
  files: [...keptFiles.value, ...form.files.map((f) => ({ name: f.name, mime: f.mime, size: f.size }))],
}))

function toPreview() {
  errors.value = {}
  const missing = {}
  if (!form.title.trim() || form.title.trim().length < 3) missing.title = ['Give the notice a title.']
  if (!form.date_issued) missing.date_issued = ['Enter the date the memo was issued.']
  if (memoRequired.value && !form.memo_no.trim()) missing.memo_no = ['Enter the memo number so the notice can be traced to its memo.']
  if (suspending.value && !form.effective_from) missing.effective_from = ['Say the first date this notice takes effect.']
  if (form.effective_to && form.effective_from && form.effective_to < form.effective_from) missing.effective_to = ['The last date cannot be before the first date.']
  if (!props.editing && form.audience === 'selected' && !form.clubIds.length) missing.cycle_ids = ['Choose at least one ALP club, or post to all clubs.']
  if (Object.keys(missing).length) { errors.value = missing; return }
  step.value = 'preview'
}

async function publish() {
  if (saving.value) return
  saving.value = true
  errors.value = {}
  const payload = {
    category: form.category, title: form.title, body: form.body, memo_no: form.memo_no || null, issued_by: form.issued_by || null,
    date_issued: form.date_issued, effective_from: form.effective_from || null, effective_to: form.effective_to || form.effective_from || null,
    files: form.files.map(({ name, data }) => ({ name, data })),
  }
  try {
    if (props.editing) {
      await axios.put(`/cid/alp/notices/${props.editing.id}`, { ...payload, remove_file_ids: removedIds.value })
    } else {
      await axios.post('/cid/alp/notices', {
        ...payload, school_year_id: props.schoolYearId, audience: form.audience,
        cycle_ids: form.audience === 'selected' ? form.clubIds : [], record_only: form.record_only,
      })
    }
    notifySuccess(props.editing ? 'Notice updated' : form.record_only ? 'Notice recorded' : 'Notice published')
    emit('saved')
    emit('close')
  } catch (e) {
    if (e.response?.status === 422 && e.response.data?.errors) {
      errors.value = e.response.data.errors
      step.value = 'form'
      notifyError(Object.values(e.response.data.errors)[0][0], 'Please check the notice')
    } else {
      showError(e, { fallback: 'Could not save the notice.' })
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <AppModal :show="show" :title="editing ? 'Edit notice' : step === 'preview' ? 'Review before publishing' : 'New notice'" :subtitle="oneClub && clubs[0] ? clubs[0].name : null" size="3xl" @close="emit('close')">
    <!-- Preview -->
    <div v-if="step === 'preview'" class="space-y-4">
      <AlpNoticeCard :notice="previewNotice" :preview="true" :show-clubs="!oneClub" />
      <p class="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-600">
        <template v-if="editing">Saving updates this notice for everyone who can already read it. Nobody is notified again.</template>
        <template v-else-if="form.record_only">This notice will be <strong>recorded only</strong>. Nobody is emailed or pushed.</template>
        <template v-else>Active members of <strong>{{ audienceLabel }}</strong> will get a push notification and an email.</template>
      </p>
    </div>

    <!-- Form -->
    <form v-else class="space-y-5" @submit.prevent="toPreview">
      <AppSelect v-model="form.category" label="Type" :show-blank="false">
        <option v-for="c in CATEGORIES" :key="c.value" :value="c.value">{{ c.label }}</option>
      </AppSelect>
      <p class="-mt-3 text-xs text-slate-500">{{ categoryMeta(form.category).hint }}</p>

      <div>
        <label class="app-label">Title <span class="text-danger-500">*</span></label>
        <input v-model="form.title" type="text" maxlength="200" class="app-input" placeholder="e.g. Suspension of classes on November 12" />
        <p v-if="err('title')" class="mt-1 text-xs text-danger-600">{{ err('title') }}</p>
      </div>

      <div class="grid gap-4 sm:grid-cols-3">
        <div>
          <label class="app-label">Memo no. <span v-if="memoRequired" class="text-danger-500">*</span></label>
          <input v-model="form.memo_no" type="text" maxlength="80" class="app-input" placeholder="OCD-2026-112" />
          <p v-if="err('memo_no')" class="mt-1 text-xs text-danger-600">{{ err('memo_no') }}</p>
        </div>
        <div>
          <label class="app-label">Issued by</label>
          <input v-model="form.issued_by" type="text" maxlength="200" class="app-input" placeholder="Campus Director" />
        </div>
        <div>
          <label class="app-label">Date issued <span class="text-danger-500">*</span></label>
          <input v-model="form.date_issued" type="date" :max="new Date().toLocaleDateString('en-CA')" class="app-input" />
          <p v-if="err('date_issued')" class="mt-1 text-xs text-danger-600">{{ err('date_issued') }}</p>
        </div>
      </div>

      <div v-if="suspending || form.effective_from" class="grid gap-4 rounded-xl border border-amber-200 bg-amber-50/40 p-4 sm:grid-cols-2">
        <div>
          <label class="app-label">Effective from <span v-if="suspending" class="text-danger-500">*</span></label>
          <input v-model="form.effective_from" type="date" class="app-input" />
          <p v-if="err('effective_from')" class="mt-1 text-xs text-danger-600">{{ err('effective_from') }}</p>
        </div>
        <div>
          <label class="app-label">Until (leave blank for one day)</label>
          <input v-model="form.effective_to" type="date" :min="form.effective_from || undefined" class="app-input" />
          <p v-if="err('effective_to')" class="mt-1 text-xs text-danger-600">{{ err('effective_to') }}</p>
        </div>
        <p class="text-xs text-amber-800 sm:col-span-2">These dates are flagged on each club’s attendance record so the memo backs up any missed session.</p>
      </div>

      <div>
        <label class="app-label">Details</label>
        <AlpRichField v-model="form.body" placeholder="What members need to know…" />
      </div>

      <!-- Who receives it -->
      <fieldset v-if="!editing" class="space-y-2">
        <legend class="app-label">Who receives it</legend>
        <template v-if="oneClub">
          <div class="rounded-xl border border-slate-200 p-3 text-sm text-slate-700">{{ clubs[0]?.name }}</div>
        </template>
        <template v-else>
          <label v-if="canPostToAll" class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 has-[:checked]:border-indigo-300 has-[:checked]:bg-indigo-50/40">
            <input v-model="form.audience" type="radio" value="all" class="mt-1 text-indigo-600" />
            <span><span class="block text-sm font-medium text-slate-800">All open ALP clubs</span><span class="block text-xs text-slate-500">For campus-wide memos such as a class suspension.</span></span>
          </label>
          <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 has-[:checked]:border-indigo-300 has-[:checked]:bg-indigo-50/40">
            <input v-model="form.audience" type="radio" value="selected" class="mt-1 text-indigo-600" />
            <span><span class="block text-sm font-medium text-slate-800">Chosen clubs</span><span class="block text-xs text-slate-500">Pick the clubs this notice is for.</span></span>
          </label>
          <div v-if="form.audience === 'selected'" class="rounded-xl border border-slate-200 p-3">
            <div class="mb-2 flex items-center justify-between">
              <span class="text-xs text-slate-500">{{ form.clubIds.length }} of {{ clubs.length }} selected</span>
              <button type="button" class="text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="toggleAllClubs">{{ allSelected ? 'Clear all' : 'Select all' }}</button>
            </div>
            <div class="max-h-48 space-y-1 overflow-y-auto pr-1">
              <label v-for="c in clubs" :key="c.id" class="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-2 text-sm text-slate-700 hover:bg-slate-50">
                <input v-model="form.clubIds" type="checkbox" :value="c.id" class="rounded border-slate-300 text-indigo-600" />
                <span class="min-w-0 truncate">{{ c.name }}</span>
              </label>
            </div>
          </div>
          <p v-if="err('cycle_ids')" class="text-xs text-danger-600">{{ err('cycle_ids') }}</p>
        </template>
      </fieldset>

      <div>
        <label class="app-label">Attachments</label>
        <label :class="['flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-slate-200 px-4 py-5 text-center transition hover:border-indigo-300 hover:bg-indigo-50/30', picking ? 'opacity-60' : '']">
          <PaperClipIcon class="h-6 w-6 text-slate-400" />
          <span class="text-sm font-medium text-slate-700">Attach the memo</span>
          <span class="text-xs text-slate-500">PDF, JPG or PNG · up to 10 MB each · up to 5 files</span>
          <input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="sr-only" @change="pickFiles" />
        </label>
        <ul v-if="keptFiles.length || form.files.length" class="mt-2 space-y-1.5">
          <li v-for="f in keptFiles" :key="`old-${f.id}`" class="flex items-center gap-2 rounded-lg bg-slate-50 px-3 py-1.5 text-xs text-slate-600">
            <span class="truncate font-medium">{{ f.name }}</span><span class="shrink-0 text-slate-400">{{ fileSize(f.size) }} · already attached</span>
            <button type="button" class="ml-auto shrink-0 rounded p-0.5 text-slate-400 hover:text-danger-600" :aria-label="`Remove ${f.name}`" @click="removedIds.push(f.id)"><XMarkIcon class="h-4 w-4" /></button>
          </li>
          <li v-for="(f, i) in form.files" :key="f.name + i" class="flex items-center gap-2 rounded-lg bg-indigo-50/60 px-3 py-1.5 text-xs text-slate-700">
            <span class="truncate font-medium">{{ f.name }}</span><span class="shrink-0 text-slate-400">{{ fileSize(f.size) }}</span>
            <button type="button" class="ml-auto shrink-0 rounded p-0.5 text-slate-400 hover:text-danger-600" :aria-label="`Remove ${f.name}`" @click="form.files.splice(i, 1)"><XMarkIcon class="h-4 w-4" /></button>
          </li>
        </ul>
        <p v-if="removedIds.length" class="mt-1 text-xs text-slate-500">
          {{ removedIds.length }} attached file{{ removedIds.length > 1 ? 's' : '' }} will be removed when you save.
          <button type="button" class="font-medium text-indigo-600 hover:text-indigo-700" @click="removedIds = []">Undo</button>
        </p>
        <p v-if="err('files')" class="mt-1 text-xs text-danger-600">{{ err('files') }}</p>
      </div>

      <label v-if="!editing" class="flex cursor-pointer items-start gap-3 rounded-xl bg-slate-50 p-3">
        <input v-model="form.record_only" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600" />
        <span><span class="block text-sm font-medium text-slate-800">Record only — don’t notify members</span><span class="block text-xs text-slate-500">Use this for memos that were already announced, so nobody gets an email or push now.</span></span>
      </label>
    </form>

    <template #footer>
      <template v-if="step === 'preview'">
        <AppButton variant="secondary" :disabled="saving" @click="step = 'form'">Back</AppButton>
        <AppButton :loading="saving" @click="publish">{{ editing ? 'Save changes' : form.record_only ? 'Record notice' : 'Publish notice' }}</AppButton>
      </template>
      <template v-else>
        <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
        <AppButton @click="toPreview"><EyeIcon class="h-4 w-4" /> Review</AppButton>
      </template>
    </template>
  </AppModal>
</template>
