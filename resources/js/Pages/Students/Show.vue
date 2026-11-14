<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { ref, computed } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppCard from '@/Components/AppCard.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import EmptyState from '@/Components/EmptyState.vue'
import StudentPhotoCropModal from '@/Components/Students/StudentPhotoCropModal.vue'
import { ArrowLeftIcon, IdentificationIcon, PencilSquareIcon, CameraIcon, UserCircleIcon } from '@heroicons/vue/24/outline'
import { viewAs } from '@/Composables/useImpersonation.js'
import { storageUrl } from '@/Composables/useStorage.js'

const props = defineProps({
  student: { type: Object, required: true },
  enrollments: { type: Array, default: () => [] },
  writable_columns: { type: Array, default: () => [] },
  can_manage_students: Boolean,
})

const s = computed(() => props.student)

const fullName = computed(() => {
  const mid = s.value.middlename ? ` ${s.value.middlename}` : ''
  return `${s.value.lastname ?? ''}, ${s.value.firstname ?? ''}${mid}`.trim()
})
const initials = computed(() => `${(s.value.firstname ?? '')[0] ?? ''}${(s.value.lastname ?? '')[0] ?? ''}`.toUpperCase())

const photoVersion = ref(0)
const photo = computed(() => {
  const img = s.value.img
  if (!img) return null
  if (img.includes('/')) return route('students.photo', { id: s.value.id }) + (photoVersion.value ? `?v=${photoVersion.value}` : '')
  return storageUrl(`students_profile_picture/${encodeURIComponent(img)}`)
})

const current = computed(() => props.enrollments.find(e => e.is_current) ?? null)

const STATUS_LABELS = {
  enrolled: 'Enrolled', dropped: 'Dropped', transferred_out: 'Transferred out',
  on_leave: 'On leave', completed: 'Completed', withdrawn: 'Withdrawn',
}
const STATUS_COLORS = {
  enrolled: 'green', dropped: 'red', transferred_out: 'amber',
  on_leave: 'blue', completed: 'slate', withdrawn: 'slate',
}
const statusLabel = (st) => STATUS_LABELS[st] ?? st ?? '—'
const statusColor = (st) => STATUS_COLORS[st] ?? 'slate'

const fmtDate = (d) => {
  if (!d) return null
  const dt = new Date(d)
  if (isNaN(dt)) return d
  return dt.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}
const age = computed(() => {
  const b = s.value.birthday
  if (!b) return null
  const d = new Date(b)
  if (isNaN(d)) return null
  const now = new Date()
  let a = now.getFullYear() - d.getFullYear()
  if (now < new Date(now.getFullYear(), d.getMonth(), d.getDate())) a--
  return a >= 0 ? a : null
})

const DATE_FIELDS = new Set(['birthday', 'mbirthday', 'fbirthday', 'dateofgraduation'])

// Each section lists [column, label, span-full?]. Empty values show an em dash.
const SECTIONS = {
  personal: [
    { title: 'Identity', fields: [
      ['lastname', 'Last name'], ['firstname', 'First name'], ['middlename', 'Middle name'], ['nickname', 'Nickname'],
      ['sex', 'Sex'], ['birthday', 'Date of birth'], ['birthplace', 'Place of birth'], ['bloodtype', 'Blood type'],
      ['religion', 'Religion'], ['ethnic', 'Ethnic group'], ['nationality', 'Nationality'], ['studentcitizenship', 'Citizenship'],
    ] },
    { title: 'Contact', fields: [
      ['student_email', 'Official email'], ['studentcontact', 'Mobile number'], ['lrn', 'LRN'],
    ] },
    { title: 'Home address', fields: [
      ['houseno', 'House no. / street'], ['barangay', 'Barangay'], ['municipal', 'City / municipality'], ['province', 'Province'],
      ['district', 'District'], ['region', 'Region'], ['zipcode', 'Zip code'], ['homeaddresstype', 'Address type'], ['dormer', 'Dormer'],
    ] },
  ],
  family: [
    { title: 'Mother', fields: [
      ['mother_name', 'Name'], ['mbirthday', 'Date of birth'], ['mcitizenship', 'Citizenship'], ['meduc', 'Education'],
      ['moccupation', 'Occupation'], ['mcompany', 'Employer'], ['mcpno', 'Mobile number'], ['memailaddress', 'Email'], ['mschool', 'School attended'], ['malumnus', 'Alumna of PSHS'],
      ['motheraddress', 'Home address', true], ['mofcaddress', 'Office address', true], ['mofctelno', 'Office phone'],
    ] },
    { title: 'Father', fields: [
      ['father_name', 'Name'], ['fbirthday', 'Date of birth'], ['fcitizenship', 'Citizenship'], ['feduc', 'Education'],
      ['foccupation', 'Occupation'], ['fcompany', 'Employer'], ['fcpno', 'Mobile number'], ['femailaddress', 'Email'], ['fschool', 'School attended'], ['falumnus', 'Alumnus of PSHS'],
      ['fatheraddress', 'Home address', true], ['fofcaddress', 'Office address', true], ['fofctelno', 'Office phone'],
    ] },
    { title: 'Guardians and emergency contacts', fields: [
      ['parentsstatus', 'Parents’ status'], ['socioeconomic', 'Socioeconomic status'],
      ['contactperson', 'Contact person'], ['relation1', 'Relationship'], ['contactno1', 'Contact number'],
      ['contact_address1', 'Address', true], ['contact_ofc_address1', 'Office address', true], ['contact_ofc_telno1', 'Office phone'],
      ['contactperson2', 'Second contact'], ['relation2', 'Relationship'], ['contactno2', 'Contact number'],
      ['contact_address2', 'Address', true], ['contact_ofc_address2', 'Office address', true], ['contact_ofc_telno2', 'Office phone'],
    ] },
  ],
  background: [
    { title: 'Previous school', fields: [
      ['elemschool', 'Elementary school'], ['schooltype', 'School type'], ['schooladdress', 'School address', true],
      ['schoolType1', 'School type (1)'], ['schoolType2', 'School type (2)'], ['regiongraduated', 'Region graduated'], ['dateofgraduation', 'Date of graduation'], ['noofgraduates', 'No. of graduates'],
      ['average', 'General average'], ['honors', 'Honors received'],
    ] },
    { title: 'Admission', fields: [
      ['entrytype', 'Entry type'], ['batch', 'Batch'], ['schocat', 'Scholarship category'], ['status', 'Record status'], ['dormer1', 'Dormer (alt.)'],
      ['math', 'Math score'], ['verbal', 'Verbal score'], ['science', 'Science score'], ['abtract', 'Abstract score'],
    ] },
    { title: 'Notes', fields: [['remarks', 'Remarks', true]] },
  ],
}

const SEX_LABELS = { M: 'Male', F: 'Female' }
const display = (key) => {
  const v = s.value[key]
  if (v === null || v === undefined || String(v).trim() === '') return null
  if (key === 'sex') return SEX_LABELS[v] ?? v
  return DATE_FIELDS.has(key) ? fmtDate(v) : v
}
const sectionHasValue = (sec) => sec.fields.some(([k]) => display(k) !== null)

const showPhotoModal = ref(false)
const onPhotoUploaded = () => {
  photoVersion.value = Date.now()
  router.reload({ only: ['student'] })
}

// ── Edit ─────────────────────────────────────────────────────────
const dateFields = new Set(['birthday', 'dateofgraduation', 'mbirthday', 'fbirthday'])
const emailFields = new Set(['student_email', 'memailaddress', 'femailaddress'])
const numberFields = new Set(['noofgraduates', 'average', 'math', 'verbal', 'science', 'abtract'])
const inputType = (f) => dateFields.has(f) ? 'date' : emailFields.has(f) ? 'email' : numberFields.has(f) ? 'number' : 'text'

const writable = computed(() => new Set(props.writable_columns))
const editSections = computed(() => Object.values(SECTIONS).flat()
  .map(sec => ({ title: sec.title, fields: sec.fields.filter(([k]) => writable.value.has(k)) }))
  .filter(sec => sec.fields.length))

const showEdit = ref(false)
const form = ref({})
const original = ref({})
const formError = ref('')
const saving = ref(false)

const openEdit = () => {
  form.value = {}
  props.writable_columns.forEach(f => { form.value[f] = s.value[f] ?? '' })
  original.value = { ...form.value }
  formError.value = ''
  showEdit.value = true
}
const submitEdit = () => {
  const changes = Object.fromEntries(
    Object.entries(form.value).filter(([f, v]) => String(v ?? '') !== String(original.value[f] ?? ''))
  )
  if (!Object.keys(changes).length) { formError.value = 'No changes to save.'; return }
  saving.value = true
  router.put(route('students.update', s.value.id), changes, {
    preserveScroll: true,
    onFinish: () => { saving.value = false },
    onSuccess: () => { showEdit.value = false },
    onError: (errors) => { formError.value = Object.values(errors)[0] ?? 'Unable to update the student.' },
  })
}

const tabs = [
  { key: 'personal', label: 'Personal' },
  { key: 'family', label: 'Family' },
  { key: 'background', label: 'Background' },
  { key: 'enrollment', label: 'Enrollment' },
]
const activeTab = ref('personal')
const canViewAs = computed(() => !!usePage().props.canImpersonate && props.student?.status !== 'Withdrawn')
</script>

<template>
  <Head :title="fullName" />
  <AdminLayout title="Student profile">
    <div class="space-y-5">
      <Link :href="route('students.index')" class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-indigo-600">
        <ArrowLeftIcon class="h-4 w-4" /> Students
      </Link>

      <!-- Header -->
      <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
        <div class="flex flex-col gap-5 sm:flex-row sm:items-center">
          <div class="relative h-20 w-20 shrink-0 sm:h-28 sm:w-28">
            <div class="h-full w-full overflow-hidden rounded-2xl bg-slate-100 ring-1 ring-slate-200">
              <img v-if="photo" :src="photo" :alt="fullName" class="h-full w-full object-cover" />
              <div v-else class="flex h-full w-full items-center justify-center font-heading text-2xl font-semibold text-indigo-600 sm:text-3xl">{{ initials }}</div>
            </div>
            <button v-if="can_manage_students" type="button" aria-label="Change photo" title="Change photo"
              class="absolute -bottom-2 -right-2 flex h-8 w-8 items-center justify-center rounded-full bg-white text-slate-600 shadow-sm ring-1 ring-slate-200 hover:text-indigo-600 focus:outline-none focus:ring-2 focus:ring-indigo-500"
              @click="showPhotoModal = true">
              <CameraIcon class="h-4 w-4" />
            </button>
          </div>

          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
              <h1 class="font-heading text-2xl font-semibold text-indigo-900">{{ fullName }}</h1>
              <AppBadge v-if="current" :color="statusColor(current.status)">{{ statusLabel(current.status) }}</AppBadge>
              <AppBadge v-else color="slate">Not enrolled this year</AppBadge>
            </div>
            <p v-if="current" class="mt-1 text-sm text-slate-600">
              Grade {{ current.grade_level }}<template v-if="current.section"> — {{ current.section }}</template>
              <span class="text-slate-400"> · </span>{{ current.school_year }}
            </p>

            <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-[auto_auto_auto_1fr]">
              <div>
                <dt class="text-xs text-slate-500">PISAY ID</dt>
                <dd class="mt-0.5 text-sm font-medium text-indigo-900">{{ s.pisaysystemID ?? '—' }}</dd>
              </div>
              <div>
                <dt class="text-xs text-slate-500">LRN</dt>
                <dd class="mt-0.5 text-sm font-medium text-indigo-900">{{ s.lrn ?? '—' }}</dd>
              </div>
              <div>
                <dt class="text-xs text-slate-500">Age</dt>
                <dd class="mt-0.5 text-sm font-medium text-indigo-900">{{ age ?? '—' }}</dd>
              </div>
              <div class="min-w-0">
                <dt class="text-xs text-slate-500">Official email</dt>
                <dd class="mt-0.5 break-all text-sm font-medium text-indigo-900">{{ s.student_email ?? '—' }}</dd>
              </div>
            </dl>
          </div>

          <div class="flex shrink-0 gap-2 sm:flex-col">
            <AppButton v-if="canViewAs" variant="secondary" @click="viewAs({ id: s.id, name: fullName, kind: 'student' })">
              <UserCircleIcon class="h-4 w-4" /> Proxy as student
            </AppButton>
            <AppButton v-if="can_manage_students" variant="secondary" @click="openEdit">
              <PencilSquareIcon class="h-4 w-4" /> Edit
            </AppButton>
            <AppButton as="a" :href="route('students.id-card', s.id)" target="_blank">
              <IdentificationIcon class="h-4 w-4" /> Print ID card
            </AppButton>
          </div>
        </div>
      </div>

      <AppTabs v-model="activeTab" :tabs="tabs">
        <template v-for="key in ['personal', 'family', 'background']" #[`tab-${key}`] :key="key">
          <div class="grid gap-5 lg:grid-cols-2">
            <template v-for="sec in SECTIONS[key]" :key="sec.title">
              <AppCard v-if="sectionHasValue(sec)" :class="key === 'personal' ? 'lg:col-span-2' : ''">
                <h3 class="mb-4 font-heading text-sm font-semibold text-indigo-900">{{ sec.title }}</h3>
                <dl class="grid grid-cols-1 gap-x-8 gap-y-4 sm:grid-cols-2" :class="key === 'personal' ? 'lg:grid-cols-3' : ''">
                  <div v-for="[k, label, full] in sec.fields" :key="k" :class="full ? 'sm:col-span-2' : ''">
                    <dt class="text-xs text-slate-500">{{ label }}</dt>
                    <dd class="mt-0.5 break-words text-sm" :class="display(k) === null ? 'text-slate-300' : 'text-slate-700'">{{ display(k) ?? '—' }}</dd>
                  </div>
                </dl>
              </AppCard>
            </template>
          </div>
        </template>

        <template #tab-enrollment>
          <AppCard padding="none">
            <EmptyState v-if="!enrollments.length" title="No enrollment records" />
            <ul v-else class="divide-y divide-slate-100">
              <li v-for="e in enrollments" :key="e.id" class="flex flex-wrap items-center gap-x-6 gap-y-1 px-5 py-4">
                <div class="w-28 shrink-0 text-sm font-medium text-indigo-900">{{ e.school_year ?? '—' }}</div>
                <div class="min-w-0 flex-1 text-sm text-slate-700">
                  Grade {{ e.grade_level }}<template v-if="e.section"> — {{ e.section }}</template>
                  <span v-if="e.enrollment_type" class="text-slate-400"> · </span><span v-if="e.enrollment_type" class="capitalize text-slate-500">{{ e.enrollment_type }}</span>
                </div>
                <div class="text-xs text-slate-500">{{ fmtDate(e.enrollment_date) ?? '' }}</div>
                <AppBadge :color="statusColor(e.status)">{{ statusLabel(e.status) }}</AppBadge>
                <p v-if="e.notes" class="w-full text-xs text-slate-500">{{ e.notes }}</p>
              </li>
            </ul>
          </AppCard>
        </template>
      </AppTabs>

      <StudentPhotoCropModal :show="showPhotoModal" :student-id="s.id" @close="showPhotoModal = false" @uploaded="onPhotoUploaded" />

      <AppModal :show="showEdit" title="Edit student" :subtitle="fullName" size="2xl" @close="showEdit = false">
        <div class="max-h-[60vh] space-y-6 overflow-auto pr-1">
          <section v-for="sec in editSections" :key="sec.title">
            <h3 class="mb-3 text-sm font-semibold text-indigo-900">{{ sec.title }}</h3>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <AppInput v-for="[k, label] in sec.fields" :key="k" v-model="form[k]" :label="label" :type="inputType(k)" />
            </div>
          </section>
        </div>
        <p v-if="formError" class="mt-3 text-sm text-danger-600">{{ formError }}</p>
        <template #footer>
          <AppButton variant="secondary" @click="showEdit = false">Cancel</AppButton>
          <AppButton :loading="saving" @click="submitEdit">Save changes</AppButton>
        </template>
      </AppModal>
    </div>
  </AdminLayout>
</template>
