<script setup>
// "Notices" tab of an ALP club: the coordinator posts memos, class suspensions and advisories that members read in
// the Student Portal. Published notices are corrected or archived, never deleted.
import { ref, reactive, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import { PlusIcon, PencilSquareIcon, ArchiveBoxIcon, PaperClipIcon, XMarkIcon, MegaphoneIcon, EyeIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import AlpNoticeCard from '@/Components/ALP/AlpNoticeCard.vue'
import AlpRichField from '../Partials/AlpRichField.vue'
import { notifySuccess, notifyError, promptReason } from '@/Composables/useConfirm'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { CATEGORIES, SUSPENDING, MEMO_REQUIRED, categoryMeta, readFiles, fileSize } from '@/Utils/alpNotice'

const { showError } = useErrorHandler()

const props = defineProps({
  cycleId: { type: Number, required: true },
  schoolYearId: { type: Number, required: true },
  clubName: { type: String, default: 'this club' },
  canPost: { type: Boolean, default: false },
})

const notices = ref([])
const canPostToAll = ref(false)
const loading = ref(true)
const view = ref('active') // active | archived

const shown = computed(() => notices.value.filter((n) => (view.value === 'archived' ? n.status === 'archived' : n.status !== 'archived')))
const counts = computed(() => ({
  active: notices.value.filter((n) => n.status !== 'archived').length,
  archived: notices.value.filter((n) => n.status === 'archived').length,
}))

async function load() {
  loading.value = true
  try {
    const { data } = await axios.get(`/cid/alp/cycles/${props.cycleId}/notices`)
    notices.value = data.notices
    canPostToAll.value = data.canPostToAll
  } catch (e) {
    showError(e, { fallback: 'Could not load the notices.' })
  } finally {
    loading.value = false
  }
}
onMounted(load)

// ── Composer ──────────────────────────────────────────────────────────────────
const blank = () => ({
  category: 'class_suspension', title: '', body: '', memo_no: '', issued_by: '',
  date_issued: new Date().toLocaleDateString('en-CA'), effective_from: '', effective_to: '',
  audience: 'selected', record_only: false, files: [],
})
const show = ref(false)
const step = ref('form') // form | preview
const editing = ref(null)
const form = reactive(blank())
const errors = ref({})
const saving = ref(false)
const picking = ref(false)

const suspending = computed(() => SUSPENDING.includes(form.category))
const memoRequired = computed(() => MEMO_REQUIRED.includes(form.category))
const err = (key) => errors.value[key]?.[0] ?? null

// A memo issued more than a week ago is almost certainly already known: default to "record only" (still changeable).
watch(() => form.date_issued, (d) => {
  if (editing.value || !d) return
  const ageDays = (Date.now() - new Date(`${d}T00:00:00`).getTime()) / 86_400_000
  form.record_only = ageDays > 7
})

function openNew() {
  Object.assign(form, blank())
  editing.value = null; errors.value = {}; step.value = 'form'; show.value = true
}
function openEdit(n) {
  Object.assign(form, blank(), {
    category: n.category, title: n.title, body: n.body ?? '', memo_no: n.memo_no ?? '', issued_by: n.issued_by ?? '',
    date_issued: n.date_issued, effective_from: n.effective_from ?? '', effective_to: n.effective_to ?? '',
    audience: n.audience, record_only: n.record_only, files: [],
  })
  editing.value = n; errors.value = {}; step.value = 'form'; show.value = true
}

async function pickFiles(event) {
  picking.value = true
  try {
    const picked = await readFiles(event.target.files)
    form.files = [...form.files, ...picked].slice(0, 5)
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
  audience: form.audience, clubs: [{ id: props.cycleId, name: props.clubName }],
  files: [...(editing.value?.files ?? []), ...form.files.map((f) => ({ name: f.name, mime: f.mime, size: f.size }))],
}))

function toPreview() {
  errors.value = {}
  const missing = {}
  if (!form.title.trim() || form.title.trim().length < 3) missing.title = ['Give the notice a title.']
  if (!form.date_issued) missing.date_issued = ['Enter the date the memo was issued.']
  if (memoRequired.value && !form.memo_no.trim()) missing.memo_no = ['Enter the memo number so the notice can be traced to its memo.']
  if (suspending.value && !form.effective_from) missing.effective_from = ['Say the first date this notice takes effect.']
  if (form.effective_to && form.effective_from && form.effective_to < form.effective_from) missing.effective_to = ['The last date cannot be before the first date.']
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
    if (editing.value) {
      await axios.put(`/cid/alp/notices/${editing.value.id}`, payload)
    } else {
      await axios.post('/cid/alp/notices', {
        ...payload, school_year_id: props.schoolYearId, audience: form.audience,
        cycle_ids: form.audience === 'selected' ? [props.cycleId] : [], record_only: form.record_only,
      })
    }
    show.value = false
    notifySuccess(editing.value ? 'Notice updated' : form.record_only ? 'Notice recorded' : 'Notice published')
    await load()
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

async function archive(n) {
  const reason = await promptReason({
    title: 'Archive this notice?', text: 'It disappears from members’ view but stays on record for the audit.',
    label: 'Reason', placeholder: 'e.g. Superseded by Memo 113', confirmText: 'Archive', minLength: 3, destructive: true,
  })
  if (!reason) return
  try {
    await axios.post(`/cid/alp/notices/${n.id}/archive`, { reason })
    notifySuccess('Notice archived')
    await load()
  } catch (e) {
    showError(e, { fallback: 'Could not archive the notice.' })
  }
}
</script>

<template>
  <div class="space-y-5">
    <!-- Header -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Notices</h2>
        <p class="mt-0.5 text-sm text-slate-500">Memos, class suspensions and advisories for {{ clubName }}. Members read them in their Student Portal.</p>
      </div>
      <AppButton v-if="canPost" class="w-full sm:w-auto" @click="openNew"><PlusIcon class="h-4 w-4" /> New notice</AppButton>
    </div>

    <!-- Active / archived -->
    <div class="inline-flex rounded-xl bg-slate-100 p-1 text-sm" role="tablist">
      <button v-for="opt in [{ k: 'active', l: 'Active' }, { k: 'archived', l: 'Archived' }]" :key="opt.k" type="button" role="tab" :aria-selected="view === opt.k"
        :class="['rounded-lg px-4 py-1.5 font-medium transition', view === opt.k ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700']" @click="view = opt.k">
        {{ opt.l }} <span class="ml-1 text-xs text-slate-400">{{ counts[opt.k] }}</span>
      </button>
    </div>

    <!-- List -->
    <div v-if="loading" class="space-y-3">
      <div v-for="i in 2" :key="i" class="h-28 animate-pulse rounded-2xl bg-slate-100"></div>
    </div>
    <div v-else-if="shown.length" class="space-y-3">
      <AlpNoticeCard v-for="n in shown" :key="n.id" :notice="n" :show-clubs="true">
        <template v-if="canPost && n.status !== 'archived'" #actions>
          <AppIconButton label="Edit notice" @click="openEdit(n)"><PencilSquareIcon class="h-4 w-4" /></AppIconButton>
          <AppIconButton label="Archive notice" variant="danger" @click="archive(n)"><ArchiveBoxIcon class="h-4 w-4" /></AppIconButton>
        </template>
      </AlpNoticeCard>
    </div>
    <div v-else class="rounded-2xl border border-dashed border-slate-200 bg-white">
      <EmptyState :title="view === 'archived' ? 'No archived notices' : 'No notices yet'" :icon="MegaphoneIcon"
        :subtitle="view === 'archived' ? 'Archived notices stay on record here.' : canPost ? 'Post the first memo or class suspension for this club.' : 'Nothing has been posted for this club.'">
        <AppButton v-if="canPost && view === 'active'" class="mt-4" @click="openNew"><PlusIcon class="h-4 w-4" /> New notice</AppButton>
      </EmptyState>
    </div>

    <!-- Composer -->
    <AppModal :show="show" :title="editing ? 'Edit notice' : step === 'preview' ? 'Review before publishing' : 'New notice'" :subtitle="clubName" size="3xl" @close="show = false">
      <!-- Preview -->
      <div v-if="step === 'preview'" class="space-y-4">
        <AlpNoticeCard :notice="previewNotice" :preview="true" :show-clubs="false" />
        <p class="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-600">
          <template v-if="editing">Saving updates this notice for everyone who can already read it. Nobody is notified again.</template>
          <template v-else-if="form.record_only">This notice will be <strong>recorded only</strong>. Nobody is emailed or pushed.</template>
          <template v-else>Active members of <strong>{{ form.audience === 'all' ? 'all open ALP clubs' : clubName }}</strong> will get a push notification and an email.</template>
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
          <p class="text-xs text-amber-800 sm:col-span-2">These dates are flagged on the club’s attendance record so the memo backs up any missed session.</p>
        </div>

        <div>
          <label class="app-label">Details</label>
          <AlpRichField v-model="form.body" placeholder="What members need to know…" />
        </div>

        <fieldset v-if="!editing" class="space-y-2">
          <legend class="app-label">Who receives it</legend>
          <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 has-[:checked]:border-indigo-300 has-[:checked]:bg-indigo-50/40">
            <input v-model="form.audience" type="radio" value="selected" class="mt-1 text-indigo-600" />
            <span><span class="block text-sm font-medium text-slate-800">This club only</span><span class="block text-xs text-slate-500">{{ clubName }}</span></span>
          </label>
          <label v-if="canPostToAll" class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 has-[:checked]:border-indigo-300 has-[:checked]:bg-indigo-50/40">
            <input v-model="form.audience" type="radio" value="all" class="mt-1 text-indigo-600" />
            <span><span class="block text-sm font-medium text-slate-800">All open ALP clubs</span><span class="block text-xs text-slate-500">For campus-wide memos such as a class suspension.</span></span>
          </label>
        </fieldset>

        <div>
          <label class="app-label">Attachments</label>
          <label :class="['flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-slate-200 px-4 py-5 text-center transition hover:border-indigo-300 hover:bg-indigo-50/30', picking ? 'opacity-60' : '']">
            <PaperClipIcon class="h-6 w-6 text-slate-400" />
            <span class="text-sm font-medium text-slate-700">Attach the memo</span>
            <span class="text-xs text-slate-500">PDF, JPG or PNG · up to 10 MB each · up to 5 files</span>
            <input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="sr-only" @change="pickFiles" />
          </label>
          <ul v-if="editing?.files?.length || form.files.length" class="mt-2 space-y-1.5">
            <li v-for="f in editing?.files ?? []" :key="`old-${f.id}`" class="flex items-center gap-2 rounded-lg bg-slate-50 px-3 py-1.5 text-xs text-slate-600">
              <span class="truncate font-medium">{{ f.name }}</span><span class="shrink-0 text-slate-400">{{ fileSize(f.size) }} · already attached</span>
            </li>
            <li v-for="(f, i) in form.files" :key="f.name + i" class="flex items-center gap-2 rounded-lg bg-indigo-50/60 px-3 py-1.5 text-xs text-slate-700">
              <span class="truncate font-medium">{{ f.name }}</span><span class="shrink-0 text-slate-400">{{ fileSize(f.size) }}</span>
              <button type="button" class="ml-auto shrink-0 rounded p-0.5 text-slate-400 hover:text-danger-600" :aria-label="`Remove ${f.name}`" @click="form.files.splice(i, 1)"><XMarkIcon class="h-4 w-4" /></button>
            </li>
          </ul>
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
          <AppButton variant="secondary" @click="show = false">Cancel</AppButton>
          <AppButton @click="toPreview"><EyeIcon class="h-4 w-4" /> Review</AppButton>
        </template>
      </template>
    </AppModal>
  </div>
</template>
