<script setup>
import { ref, computed } from 'vue'
import { router } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { DOC_CATEGORY_COLORS, formatDate, formatBytes, readAsDataUri } from '@/Composables/useCommitteeUi.js'
import {
  DocumentTextIcon, PlusIcon, MagnifyingGlassIcon, TrashIcon, ArrowTopRightOnSquareIcon,
  ArrowUpTrayIcon, PhotoIcon, TableCellsIcon, PresentationChartBarIcon, FolderOpenIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  committee:     { type: Object, required: true },
  documents:     { type: Array, default: () => [] },
  categories:    { type: Object, default: () => ({}) },
  canUpload:     { type: Boolean, default: false },
  canDeleteAny:  { type: Boolean, default: false },
  currentUserId: { type: Number, default: null },
})

const MAX_BYTES = 20 * 1024 * 1024
const canAdd = computed(() => props.canUpload && !props.committee.is_revoked)

// ── File type presentation ─────────────────────────────────────────────────
const extOf = (name = '') => (name.split('.').pop() || '').toLowerCase()
const fileKind = (doc) => {
  const ext = extOf(doc.file_name)
  const mime = doc.mime || ''
  if (ext === 'pdf' || mime.includes('pdf')) return 'pdf'
  if (['doc', 'docx'].includes(ext) || mime.includes('word')) return 'word'
  if (['xls', 'xlsx'].includes(ext) || mime.includes('excel') || mime.includes('spreadsheet')) return 'excel'
  if (['ppt', 'pptx'].includes(ext) || mime.includes('powerpoint') || mime.includes('presentation')) return 'ppt'
  if (['png', 'jpg', 'jpeg', 'gif', 'webp'].includes(ext) || mime.startsWith('image/')) return 'image'
  return 'other'
}
const KIND_STYLE = {
  pdf:   { tile: 'bg-danger-50 text-danger-600',   icon: DocumentTextIcon },
  word:  { tile: 'bg-blue-50 text-blue-700',       icon: DocumentTextIcon },
  excel: { tile: 'bg-success-50 text-success-700', icon: TableCellsIcon },
  ppt:   { tile: 'bg-orange-50 text-orange-700',   icon: PresentationChartBarIcon },
  image: { tile: 'bg-purple-50 text-purple-700',   icon: PhotoIcon },
  other: { tile: 'bg-slate-100 text-slate-600',    icon: DocumentTextIcon },
}
const kindStyle = (doc) => KIND_STYLE[fileKind(doc)]
const canDelete = (doc) => props.canDeleteAny || (props.currentUserId != null && doc.uploaded_by_id === props.currentUserId)
const categoryLabel = (code) => props.categories[code] ?? code
const docUrl = (doc) => route('pm-committees.documents.show', [props.committee.id, doc.id])

// ── Search & filter ────────────────────────────────────────────────────────
const search = ref('')
const category = ref('all')

const searched = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.documents
  return props.documents.filter((d) =>
    [d.title, d.file_name, d.version_note, d.uploaded_by].some((v) => (v ?? '').toLowerCase().includes(q)))
})
const categoryCounts = computed(() => {
  const counts = {}
  for (const d of searched.value) counts[d.category] = (counts[d.category] ?? 0) + 1
  return counts
})
const filtered = computed(() =>
  category.value === 'all' ? searched.value : searched.value.filter((d) => d.category === category.value))

// ── Delete ─────────────────────────────────────────────────────────────────
const removeDoc = async (doc) => {
  if (!(await confirmDelete(`Delete "${doc.title}"? This cannot be undone.`))) return
  router.delete(route('pm-committees.documents.destroy', [props.committee.id, doc.id]), { preserveScroll: true })
}

// ── Add modal ──────────────────────────────────────────────────────────────
const showAdd = ref(false)
const uploading = ref(false)
const dragging = ref(false)
const errors = ref({})
const fileInput = ref(null)
const file = ref(null)
const fileError = ref('')
const form = ref({ title: '', category: '', version_note: '' })

const openAdd = () => {
  form.value = { title: '', category: Object.keys(props.categories)[0] ?? '', version_note: '' }
  file.value = null
  fileError.value = ''
  errors.value = {}
  showAdd.value = true
}
const closeAdd = () => { if (!uploading.value) showAdd.value = false }

const setFile = (f) => {
  fileError.value = ''
  if (!f) { file.value = null; return }
  if (f.size > MAX_BYTES) {
    file.value = null
    fileError.value = `File is ${formatBytes(f.size)}; the limit is 20 MB.`
    return
  }
  file.value = f
  if (!form.value.title) form.value.title = f.name.replace(/\.[^.]+$/, '')
}
const onPick = (e) => setFile(e.target.files?.[0] ?? null)
const onDrop = (e) => { dragging.value = false; setFile(e.dataTransfer?.files?.[0] ?? null) }
const firstError = (e) => (Array.isArray(e) ? e[0] : e)

const submitAdd = async () => {
  if (uploading.value) return
  if (!form.value.title.trim()) { errors.value = { title: 'Title is required.' }; return }
  if (!file.value) { fileError.value = 'Choose a file to upload.'; return }
  uploading.value = true
  errors.value = {}
  let dataUri
  try {
    dataUri = await readAsDataUri(file.value)
  } catch (e) {
    uploading.value = false
    fileError.value = 'Could not read the selected file.'
    return
  }
  router.post(route('pm-committees.documents.store', props.committee.id), {
    title: form.value.title,
    category: form.value.category,
    version_note: form.value.version_note || null,
    file_base64: dataUri,
    file_name: file.value.name,
  }, {
    preserveScroll: true,
    onSuccess: () => { showAdd.value = false },
    onError: (e) => { errors.value = e },
    onFinish: () => { uploading.value = false },
  })
}
</script>

<template>
  <div class="space-y-5">
    <!-- Header -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div class="relative w-full sm:max-w-xs">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input v-model="search" type="search" placeholder="Search documents…" aria-label="Search documents"
               class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <AppButton v-if="canAdd" @click="openAdd"><PlusIcon class="h-4 w-4" /> Add document</AppButton>
    </div>

    <!-- Category chips -->
    <div class="flex flex-wrap gap-2" role="group" aria-label="Filter by category">
      <button type="button" :aria-pressed="category === 'all'"
              :class="['rounded-full px-3 py-1 text-xs font-medium ring-1 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
                category === 'all' ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50']"
              @click="category = 'all'">
        All <span class="ml-1 tabular-nums opacity-75">{{ searched.length }}</span>
      </button>
      <button v-for="(label, code) in categories" :key="code" type="button" :aria-pressed="category === code"
              :class="['rounded-full px-3 py-1 text-xs font-medium ring-1 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
                category === code ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50']"
              @click="category = code">
        {{ label }} <span class="ml-1 tabular-nums opacity-75">{{ categoryCounts[code] ?? 0 }}</span>
      </button>
    </div>

    <!-- List -->
    <EmptyState
      v-if="filtered.length === 0"
      :title="documents.length === 0 ? 'No documents yet' : 'No matching documents'"
      :subtitle="documents.length === 0 ? 'Resolutions, reports and references will be kept here.' : 'Try a different search or category.'"
      :icon="FolderOpenIcon"
    />
    <ul v-else class="divide-y divide-slate-100 overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <li v-for="doc in filtered" :key="doc.id" class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
        <div class="flex min-w-0 flex-1 items-start gap-3">
          <span :class="['flex h-11 w-11 shrink-0 items-center justify-center rounded-xl', kindStyle(doc).tile]">
            <component :is="kindStyle(doc).icon" class="h-6 w-6" />
          </span>
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <h3 class="truncate font-heading text-sm font-semibold text-slate-900">{{ doc.title }}</h3>
              <AppBadge :color="DOC_CATEGORY_COLORS[doc.category] ?? 'slate'">{{ categoryLabel(doc.category) }}</AppBadge>
            </div>
            <p class="mt-0.5 truncate text-xs text-slate-500">
              {{ doc.file_name }}<template v-if="doc.size != null"> · {{ formatBytes(doc.size) }}</template>
            </p>
            <p v-if="doc.version_note" class="mt-0.5 text-xs italic text-slate-500">{{ doc.version_note }}</p>
            <p class="mt-0.5 text-xs text-slate-400">Uploaded by {{ doc.uploaded_by }} · {{ formatDate(doc.created_at) }}</p>
          </div>
        </div>
        <div class="flex shrink-0 items-center gap-2 sm:justify-end">
          <AppButton as="a" :href="docUrl(doc)" target="_blank" variant="secondary" size="sm">
            <ArrowTopRightOnSquareIcon class="h-4 w-4" /> View
          </AppButton>
          <AppButton v-if="canDelete(doc)" variant="ghost" size="sm" :aria-label="`Delete ${doc.title}`" @click="removeDoc(doc)">
            <TrashIcon class="h-4 w-4 text-danger-600" /> Delete
          </AppButton>
        </div>
      </li>
    </ul>

    <!-- Add modal -->
    <AppModal :show="showAdd" title="Add document" subtitle="Share a file with all committee members." size="lg" @close="closeAdd">
      <form class="space-y-4" @submit.prevent="submitAdd">
        <AppInput v-model="form.title" label="Title" required :error="firstError(errors.title)" />
        <AppSelect v-model="form.category" label="Category" :show-blank="false" :error="firstError(errors.category)">
          <option v-for="(label, code) in categories" :key="code" :value="code">{{ label }}</option>
        </AppSelect>
        <AppInput v-model="form.version_note" label="Version note (optional)" placeholder="e.g. Final, v2" :error="firstError(errors.version_note)" />

        <div>
          <span class="app-label">File <span class="text-danger-600">*</span></span>
          <div
            :class="['mt-1 flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed px-4 py-6 text-center transition',
              dragging ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300 bg-slate-50/60 hover:border-indigo-400']"
            role="button" tabindex="0"
            @click="fileInput?.click()" @keydown.enter.prevent="fileInput?.click()" @keydown.space.prevent="fileInput?.click()"
            @dragover.prevent="dragging = true" @dragleave.prevent="dragging = false" @drop.prevent="onDrop"
          >
            <ArrowUpTrayIcon class="h-7 w-7 text-slate-400" />
            <p v-if="file" class="mt-2 text-sm font-medium text-slate-800">{{ file.name }} <span class="font-normal text-slate-500">· {{ formatBytes(file.size) }}</span></p>
            <p v-else class="mt-2 text-sm text-slate-600">Drop a file here or <span class="font-medium text-indigo-600">browse</span></p>
            <p class="mt-1 text-xs text-slate-500">PDF, Word, Excel, PowerPoint, images or text · up to 20 MB</p>
          </div>
          <input ref="fileInput" type="file" class="hidden" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.png,.jpg,.jpeg,.txt" @change="onPick" />
          <p v-if="fileError" class="mt-1 text-xs text-danger-600">{{ fileError }}</p>
          <p v-for="k in ['file_name', 'file_base64']" :key="k" v-show="errors[k]" class="mt-1 text-xs text-danger-600">{{ firstError(errors[k]) }}</p>
        </div>
      </form>
      <template #footer>
        <AppButton variant="secondary" :disabled="uploading" @click="closeAdd">Cancel</AppButton>
        <AppButton :disabled="uploading" @click="submitAdd">{{ uploading ? 'Uploading…' : 'Upload' }}</AppButton>
      </template>
    </AppModal>
  </div>
</template>
