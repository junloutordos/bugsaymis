<script setup>
import { computed, ref } from 'vue'
import { Head, useForm, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import StudentSearchInput from '@/Components/StudentSearchInput.vue'
import { ArrowLeftIcon, PaperClipIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import {
  DISCIPLINE_FILE_ACCEPT, DISCIPLINE_MAX_FILES, DISCIPLINE_MAX_TOTAL,
  prepareDisciplineFile, readAsDataUri, formatSize, annexLabel,
} from '@/Composables/useDisciplineFiles.js'

const props = defineProps({ offenses: Array })

const form = useForm({
  student_id: null,
  offense_id: '',
  offense_level: '',
  nature_of_offense: '',
  incident_date: '',
  incident_time: '',
  place: '',
  other_witnesses: '',
  narrative: '',
  interventions_done: '',
  is_bullying: false,
  files: [],
})

// Picked files kept as File objects for preview; encoded to base64 JSON on submit (Cloudflare blocks multipart)
const picked = ref([])
const fileError = ref('')
const fileInput = ref(null)

const preparing = ref(false)
async function onPick(e) {
  fileError.value = ''
  preparing.value = true
  try {
    for (const f of Array.from(e.target.files || [])) {
      if (picked.value.length >= DISCIPLINE_MAX_FILES) { fileError.value = `You can attach up to ${DISCIPLINE_MAX_FILES} files. Add more from the case page after filing.`; break }
      const { file, error } = await prepareDisciplineFile(f)
      if (error) { fileError.value = error; continue }
      if (picked.value.reduce((n, x) => n + x.file.size, 0) + file.size > DISCIPLINE_MAX_TOTAL) { fileError.value = 'Total attachment size must not exceed 14 MB.'; continue }
      picked.value.push({ file, caption: '', url: file.type.startsWith('image/') ? URL.createObjectURL(file) : null })
    }
  } finally {
    preparing.value = false
    if (fileInput.value) fileInput.value.value = ''
  }
}
function removePicked(i) {
  const [x] = picked.value.splice(i, 1)
  if (x?.url) URL.revokeObjectURL(x.url)
  fileError.value = ''
}

const offensesByLevel = computed(() => {
  const g = { 1: [], 2: [], 3: [] }
  for (const o of props.offenses) (g[o.level] ||= []).push(o)
  return g
})

function onOffenseChange() {
  const o = props.offenses.find(x => String(x.id) === String(form.offense_id))
  if (o) form.offense_level = o.level
}

async function submit() {
  if (picked.value.some(x => !x.caption.trim())) {
    fileError.value = 'Describe each attachment (caption) so it can be identified in the printed report.'
    return
  }
  try {
    form.files = await Promise.all(picked.value.map(async x => ({ name: x.file.name, caption: x.caption.trim(), data: await readAsDataUri(x.file) })))
  } catch {
    fileError.value = 'Could not read one of the selected files. Remove it and try again.'
    return
  }
  form.post(route('discipline.cases.store'), { preserveScroll: true })
}
</script>

<template>
  <Head title="File Anecdotal Report" />
  <AdminLayout title="File Anecdotal Report">
    <div class="max-w-3xl mx-auto space-y-5">
      <Link :href="route('discipline.cases.index')" class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-700">
        <ArrowLeftIcon class="w-4 h-4" /> Back to cases
      </Link>

      <div>
        <h1 class="text-xl font-semibold text-slate-800">Anecdotal Report</h1>
        <p class="text-sm text-slate-500">File a report against a student. The Discipline Office will receive and process it.</p>
      </div>

      <AppCard>
        <form @submit.prevent="submit" class="space-y-5">
          <StudentSearchInput
            v-model="form.student_id"
            search-route-name="discipline.cases.students.search"
            label="Filed Against (Student)"
            :error="form.errors.student_id"
          />

          <div class="grid sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Offense (from catalog)</label>
              <select v-model="form.offense_id" @change="onOffenseChange"
                      class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <option value="">— Select offense —</option>
                <optgroup v-for="lvl in [1,2,3]" :key="lvl" :label="`Level ${lvl}`">
                  <option v-for="o in offensesByLevel[lvl]" :key="o.id" :value="o.id">{{ o.title }}</option>
                </optgroup>
              </select>
            </div>
            <AppSelect v-model="form.offense_level" label="Level" :show-blank="true" placeholder="—">
              <option value="1">Level 1</option>
              <option value="2">Level 2</option>
              <option value="3">Level 3</option>
            </AppSelect>
          </div>

          <AppInput
            v-model="form.nature_of_offense"
            label="Nature of the Offense (if not in catalog)"
            placeholder="Consult Code of Conduct"
            :error="form.errors.nature_of_offense"
          />

          <div class="grid sm:grid-cols-3 gap-4">
            <AppInput v-model="form.incident_date" type="date" label="Date of Incident" />
            <AppInput v-model="form.incident_time" type="text" label="Time of Incident" placeholder="e.g. 10:30 AM" />
            <AppInput v-model="form.place" label="Place" />
          </div>

          <AppInput v-model="form.other_witnesses" label="Other Witnesses" />

          <AppTextarea
            v-model="form.narrative"
            :rows="6"
            label="Narrative Report"
            required
            placeholder="Be specific and detailed in recounting the incident…"
            :error="form.errors.narrative"
          />

          <div>
            <div class="flex items-center justify-between">
              <label class="block text-xs font-medium text-slate-600">Attach photos / files</label>
              <label class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:text-indigo-800 cursor-pointer">
                <PaperClipIcon class="w-4 h-4" /> {{ preparing ? 'Preparing…' : 'Add files' }}
                <input ref="fileInput" type="file" multiple :accept="DISCIPLINE_FILE_ACCEPT" class="hidden" :disabled="preparing" @change="onPick" />
              </label>
            </div>
            <p class="text-xs text-slate-400 mt-1">Up to {{ DISCIPLINE_MAX_FILES }} files, 5 MB each (JPG, PNG, WEBP, HEIC, PDF, DOCX, XLSX). Photos are optimised automatically. Each file becomes an Annex in the printed report. You can cite it in your narrative (e.g. “see Annex A”).</p>
            <ul v-if="picked.length" class="mt-2 space-y-2">
              <li v-for="(x, i) in picked" :key="i" class="rounded-lg border border-slate-200 px-3 py-2 text-sm space-y-2">
                <div class="flex items-center gap-3">
                  <span class="shrink-0 rounded bg-indigo-50 px-2 py-0.5 text-xs font-semibold text-indigo-700">Annex {{ annexLabel(i + 1) }}</span>
                  <img v-if="x.url" :src="x.url" alt="" class="w-10 h-10 rounded object-cover" />
                  <PaperClipIcon v-else class="w-5 h-5 text-slate-400" />
                  <span class="flex-1 truncate text-slate-700">{{ x.file.name }}</span>
                  <span class="text-xs text-slate-400">{{ formatSize(x.file.size) }}</span>
                  <button type="button" class="text-slate-400 hover:text-rose-600" aria-label="Remove file" @click="removePicked(i)">
                    <XMarkIcon class="w-4 h-4" />
                  </button>
                </div>
                <input v-model="x.caption" type="text" maxlength="255" required
                       placeholder="What does this show? (required) e.g. Broken window, photographed 10:40 AM"
                       class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              </li>
            </ul>
            <p v-if="fileError || form.errors.files" class="text-xs text-rose-600 mt-1">{{ fileError || form.errors.files }}</p>
            <template v-for="(msg, key) in form.errors" :key="key">
              <p v-if="String(key).startsWith('files.')" class="text-xs text-rose-600 mt-1">{{ msg }}</p>
            </template>
          </div>

          <AppTextarea
            v-model="form.interventions_done"
            :rows="2"
            label="Interventions Done"
          />

          <label class="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" v-model="form.is_bullying" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            This incident involves bullying
          </label>

          <div class="flex justify-end gap-3 pt-2 border-t border-slate-100">
            <AppButton as="link" variant="secondary" :href="route('discipline.cases.index')">Cancel</AppButton>
            <AppButton type="submit" :loading="form.processing">
              {{ form.processing ? 'Filing…' : 'File Report' }}
            </AppButton>
          </div>
        </form>
      </AppCard>
    </div>
  </AdminLayout>
</template>
