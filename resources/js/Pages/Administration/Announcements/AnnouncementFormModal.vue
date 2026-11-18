<script setup>
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { storageUrl } from '@/Composables/useStorage'
import Swal from 'sweetalert2'
import { MagnifyingGlassIcon, PhotoIcon, XMarkIcon, UsersIcon, EnvelopeIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show:           { type: Boolean, default: false },
  announcement:   { type: Object, default: null },   // null = create
  employees:      { type: Array, default: () => [] },
  audienceCounts: { type: Object, default: null },   // { employees, students, parents }
})
const emit = defineEmits(['close', 'saved'])

const audienceOptions = [
  { value: 'all', label: 'Everyone' },
  { value: 'employees', label: 'Employees' },
  { value: 'students', label: 'Students' },
  { value: 'parents', label: 'Parents' },
  { value: 'specific', label: 'Specific users' },
]

const form = useForm({
  id: null, title: '', body: '', audience: 'all', targets: [], poster_base64: null, poster_mime: null,
})

const existingPosterPath = ref(null)
const tab = ref('edit') // edit | preview
const targetQuery = ref('')
const dragging = ref(false)

watch(() => props.show, (open) => {
  if (!open) return
  form.reset()
  form.clearErrors()
  existingPosterPath.value = null
  targetQuery.value = ''
  tab.value = 'edit'
  const a = props.announcement
  if (a?.id) {
    Object.assign(form, { id: a.id, title: a.title, body: a.body, audience: a.audience, targets: [...(a.target_ids ?? [])] })
    existingPosterPath.value = a.poster_path
  }
})

const posterPreview = computed(() => form.poster_base64
  ?? (existingPosterPath.value ? storageUrl(existingPosterPath.value) : null))

function readFile(file) {
  if (!file) return
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
    Swal.fire({ icon: 'error', title: 'Unsupported image', text: 'Please choose a JPEG, PNG or WebP image.' })
    return
  }
  if (file.size > 5 * 1024 * 1024) {
    Swal.fire({ icon: 'error', title: 'Image too large', text: 'Please choose an image under 5 MB.' })
    return
  }
  const reader = new FileReader()
  reader.onload = () => { form.poster_base64 = reader.result; form.poster_mime = file.type }
  reader.readAsDataURL(file)
}
function onPick(e) { const f = e.target.files?.[0]; e.target.value = ''; readFile(f) }
function onDrop(e) { dragging.value = false; readFile(e.dataTransfer?.files?.[0]) }
function clearPoster() { form.poster_base64 = null; form.poster_mime = null }

const targetResults = computed(() => {
  const q = targetQuery.value.trim().toLowerCase()
  if (q.length < 2) return []
  return props.employees.filter(e => !form.targets.includes(e.id) && e.name.toLowerCase().includes(q)).slice(0, 12)
})
const employeeName = (id) => props.employees.find(e => e.id === id)?.name ?? `User ${id}`
function addTarget(e) { form.targets.push(e.id); targetQuery.value = '' }

/** "Will reach 214 employees, 530 students, 480 parents" */
const reach = computed(() => {
  const c = props.audienceCounts
  const a = form.audience
  if (a === 'specific') return `${form.targets.length} selected user${form.targets.length === 1 ? '' : 's'}`
  if (!c) return null
  const parts = []
  if (a === 'all' || a === 'employees') parts.push(`${c.employees.toLocaleString('en-PH')} employees`)
  if (a === 'all' || a === 'students')  parts.push(`${c.students.toLocaleString('en-PH')} students`)
  if (a === 'all' || a === 'parents')   parts.push(`${c.parents.toLocaleString('en-PH')} parents`)
  return parts.join(' · ')
})

const today = new Date().toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

function save() {
  const opts = { preserveScroll: true, onSuccess: () => { emit('saved'); emit('close') } }
  form.id ? form.put(route('announcements.update', form.id), opts) : form.post(route('announcements.store'), opts)
}
</script>

<template>
  <AppModal :show="show" :title="(form.id ? 'Edit' : 'New') + ' announcement'" size="2xl"
    body-class="px-4 py-4 sm:px-6 space-y-5" @close="emit('close')">

    <!-- Edit / Preview switch -->
    <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-sm">
      <button v-for="t in [['edit', 'Write'], ['preview', 'Preview']]" :key="t[0]" type="button"
        class="min-h-9 rounded-md px-4 font-medium transition-colors"
        :class="tab === t[0] ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'"
        @click="tab = t[0]">{{ t[1] }}</button>
    </div>

    <div v-if="Object.keys(form.errors).length"
      class="rounded-lg border border-danger-100 bg-danger-50 px-3 py-2 text-xs text-danger-600 space-y-0.5">
      <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
    </div>

    <template v-if="tab === 'edit'">
      <AppInput v-model="form.title" label="Title" required placeholder="e.g. Campus-wide General Assembly" />
      <AppTextarea v-model="form.body" label="Details" :rows="6" required placeholder="Write the announcement details..." />

      <!-- Poster dropzone -->
      <div>
        <label class="app-label">Poster (optional)</label>
        <div v-if="posterPreview" class="relative overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
          <img :src="posterPreview" class="mx-auto max-h-56 w-auto max-w-full object-contain" alt="" />
          <div class="absolute right-2 top-2 flex gap-1.5">
            <label class="inline-flex min-h-9 cursor-pointer items-center rounded-lg bg-white/95 px-3 text-xs font-medium text-slate-700 shadow-sm ring-1 ring-slate-200 hover:bg-white">
              Replace<input type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="onPick" />
            </label>
            <button v-if="form.poster_base64" type="button" aria-label="Remove new image"
              class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-white/95 text-slate-500 shadow-sm ring-1 ring-slate-200 hover:text-danger-600"
              @click="clearPoster"><XMarkIcon class="h-4 w-4" /></button>
          </div>
        </div>
        <label v-else
          class="flex min-h-28 cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed px-4 py-6 text-center transition-colors"
          :class="dragging ? 'border-indigo-400 bg-indigo-50/60' : 'border-slate-200 bg-slate-50/50 hover:border-slate-300'"
          @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onDrop">
          <PhotoIcon class="h-6 w-6 text-slate-400" />
          <span class="text-sm font-medium text-slate-700">Tap to choose an image</span>
          <span class="text-xs text-slate-400">or drop it here · JPEG, PNG or WebP · max 5 MB</span>
          <input type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="onPick" />
        </label>
      </div>

      <!-- Audience -->
      <div>
        <label class="app-label">Audience *</label>
        <div class="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0">
          <div class="flex w-max gap-2 sm:w-auto sm:flex-wrap">
            <button v-for="opt in audienceOptions" :key="opt.value" type="button"
              class="min-h-10 whitespace-nowrap rounded-full border px-4 text-sm font-medium transition-colors"
              :class="form.audience === opt.value
                ? 'border-indigo-600 bg-indigo-600 text-white'
                : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'"
              @click="form.audience = opt.value">{{ opt.label }}</button>
          </div>
        </div>
      </div>

      <div v-if="form.audience === 'specific'" class="space-y-2">
        <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Recipients</p>
        <div class="relative">
          <MagnifyingGlassIcon class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input v-model="targetQuery" type="text" placeholder="Search employee by name..."
            class="w-full rounded-lg border border-slate-200 py-2.5 pl-9 pr-3 text-sm focus:border-transparent focus:ring-2 focus:ring-indigo-500" />
          <div v-if="targetResults.length"
            class="absolute z-20 mt-1 max-h-48 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white shadow-lg">
            <button v-for="e in targetResults" :key="e.id" type="button" @click="addTarget(e)"
              class="flex min-h-11 w-full items-baseline justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-indigo-50">
              <span class="text-slate-700">{{ e.name }}</span>
              <span v-if="e.position" class="max-w-[45%] shrink-0 truncate text-xs text-slate-400">{{ e.position }}</span>
            </button>
          </div>
        </div>
        <div v-if="form.targets.length" class="flex flex-wrap gap-1.5">
          <span v-for="id in form.targets" :key="id"
            class="inline-flex items-center gap-1 rounded-full border border-indigo-100 bg-indigo-50 py-1 pl-2.5 pr-1.5 text-xs font-medium text-indigo-700">
            {{ employeeName(id) }}
            <button type="button" class="rounded-full p-0.5 hover:text-danger-600" :aria-label="`Remove ${employeeName(id)}`"
              @click="form.targets = form.targets.filter(t => t !== id)"><XMarkIcon class="h-3.5 w-3.5" /></button>
          </span>
        </div>
        <p v-else class="text-xs text-slate-400">No recipients added yet — search above to add.</p>
      </div>

      <div v-if="reach" class="flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2.5 text-xs text-slate-600">
        <UsersIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
        <span>Will reach <strong class="font-semibold text-slate-800">{{ reach }}</strong>. Everyone with an email on file also gets it by email when you publish.</span>
      </div>
    </template>

    <!-- Preview: what a recipient sees -->
    <template v-else>
      <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
        <img v-if="posterPreview" :src="posterPreview" alt="" class="mb-3 max-h-60 w-full rounded-lg border border-slate-100 object-contain" />
        <h3 class="font-heading text-base font-semibold text-slate-900 break-words">{{ form.title || 'Untitled announcement' }}</h3>
        <p class="mt-0.5 text-xs text-slate-400">{{ today }}</p>
        <p class="mt-3 whitespace-pre-line break-words text-sm text-slate-700">{{ form.body || 'Your details will appear here.' }}</p>
      </div>
      <p class="flex items-center gap-1.5 text-xs text-slate-400"><EnvelopeIcon class="h-4 w-4" /> The email uses the same title, details and poster.</p>
    </template>

    <template #footer>
      <AppButton variant="ghost" @click="emit('close')">Cancel</AppButton>
      <AppButton :loading="form.processing" @click="save">{{ form.id ? 'Update' : 'Save as draft' }}</AppButton>
    </template>
  </AppModal>
</template>
