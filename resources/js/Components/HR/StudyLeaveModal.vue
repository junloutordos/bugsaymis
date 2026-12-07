<template>
<AppModal :show="show" size="lg" title="Study Leave" :subtitle="employee?.name" @close="emit('close')">
  <div class="space-y-5">
    <div v-if="studyPeriods.length" class="space-y-2">
      <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Recorded</p>
      <div v-for="p in studyPeriods" :key="p.id" class="rounded-lg border border-slate-200 p-3 flex items-start justify-between gap-3">
        <div class="text-sm">
          <div class="flex flex-wrap items-center gap-2">
            <AppBadge :color="p.type === 'full' ? 'amber' : 'indigo'">{{ p.type === 'full' ? 'Full-time' : 'Partial' }}</AppBadge>
            <AppBadge v-if="p.needs_details" color="red">Needs details</AppBadge>
            <span v-else class="text-slate-700">{{ fmtDate(p.date_from) }} – {{ fmtDate(p.date_to) }}</span>
          </div>
          <p class="text-xs text-slate-500 mt-1">
            <template v-if="p.basis === 'system'">Approved leave application #{{ p.leave_application_id }}</template>
            <template v-else-if="p.basis === 'manual'">{{ p.reference }} &middot; {{ p.approving_authority }} &middot; approved {{ fmtDate(p.approved_on) }}</template>
            <template v-else>Carried over from the old toggle. Enter the dates and approval details.</template>
          </p>
          <a v-if="p.has_document" :href="route('hr.employees.study-leave.document', p.id)" target="_blank"
            class="text-xs text-indigo-600 hover:underline">View scan{{ p.document_name ? ` (${p.document_name})` : '' }}</a>
        </div>
        <div class="flex gap-1 shrink-0">
          <AppButton variant="secondary" size="sm" @click="editPeriod(p)">Edit</AppButton>
          <AppButton variant="secondary" size="sm" @click="removePeriod(p)">Remove</AppButton>
        </div>
      </div>
    </div>

    <form @submit.prevent="savePeriod" class="space-y-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
      <p class="text-sm font-medium text-slate-700">{{ studyForm.id ? 'Edit period' : 'Add a period' }}</p>

      <div class="grid sm:grid-cols-2 gap-3">
        <div>
          <label class="app-label">Type</label>
          <select v-model="studyForm.type" class="app-input">
            <option value="full">Full-time Study Leave</option>
            <option value="partial">Partial Study Leave</option>
          </select>
          <p class="text-xs text-slate-400 mt-1">
            {{ studyForm.type === 'full'
              ? 'Plotted on the DTR automatically; excluded from load assignments.'
              : 'Stays loadable. The employee tags the days in their penned entry; HR reviews them.' }}
          </p>
        </div>
        <div>
          <label class="app-label">Approval</label>
          <select v-model="studyForm.basis" class="app-input" @change="onBasisChange">
            <option value="system">Approved leave application in the MIS</option>
            <option value="manual">Manual approval (filed on paper)</option>
          </select>
        </div>
      </div>

      <div v-if="studyForm.basis === 'system'">
        <label class="app-label">Approved Study Leave application</label>
        <select v-model="studyForm.leave_application_id" class="app-input">
          <option value="">— Select —</option>
          <option v-for="a in applications" :key="a.id" :value="a.id">#{{ a.id }} · {{ fmtDate(a.from) }} – {{ fmtDate(a.to) }}</option>
        </select>
        <p v-if="!applications.length" class="text-xs text-amber-600 mt-1">No approved Study Leave application found for this employee. Use a manual approval instead.</p>
      </div>

      <template v-else>
        <div class="grid sm:grid-cols-2 gap-3">
          <AppInput v-model="studyForm.date_from" type="date" label="From" required />
          <AppInput v-model="studyForm.date_to" type="date" label="To" required />
          <AppInput v-model="studyForm.reference" label="Office order / memo no." required placeholder="e.g. OO No. 12 s. 2026" />
          <AppInput v-model="studyForm.approving_authority" label="Approved by" required placeholder="e.g. Campus Director" />
          <AppInput v-model="studyForm.approved_on" type="date" label="Date approved" required />
          <div>
            <label class="app-label">Signed order scan <span class="font-normal text-slate-400">(optional)</span></label>
            <input type="file" accept="application/pdf,image/jpeg,image/png" @change="pickScan" class="text-sm" />
            <p v-if="studyForm.document_name" class="text-xs text-slate-500 mt-1">{{ studyForm.document_name }}</p>
          </div>
        </div>
      </template>

      <AppInput v-model="studyForm.remarks" label="Remarks" placeholder="Optional" />

      <p v-if="studyError" class="text-sm text-red-600">{{ studyError }}</p>
      <div class="flex justify-end gap-2">
        <AppButton v-if="studyForm.id" variant="secondary" type="button" @click="resetStudyForm">Cancel edit</AppButton>
        <AppButton type="submit" :loading="studySaving">{{ studyForm.id ? 'Save changes' : 'Record study leave' }}</AppButton>
      </div>
    </form>
  </div>
</AppModal>
</template>

<script setup>
import { ref, computed, reactive, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppInput from '@/Components/AppInput.vue'

// Records Full-time / Partial study leave for one employee (List of Employees, HR).
const props = defineProps({
  show:     { type: Boolean, default: false },
  employee: { type: Object, default: null }, // { id, name, study_leave: [...] }
})
const emit = defineEmits(['close'])

const studyPeriods = computed(() => props.employee?.study_leave ?? [])
const applications = ref([])
const studySaving = ref(false)
const studyError  = ref('')
const blankStudy = () => ({
  id: null, type: 'full', basis: 'manual', leave_application_id: '', date_from: '', date_to: '',
  reference: '', approving_authority: '', approved_on: '', remarks: '', document_base64: '', document_name: '',
})
const studyForm = reactive(blankStudy())

function fmtDate(d) {
  return d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—'
}

function resetStudyForm() {
  Object.assign(studyForm, blankStudy())
  studyError.value = ''
}

// Each time the modal opens for an employee: clear the form, fetch their approved Study Leave applications
watch(() => [props.show, props.employee?.id], async ([open, id]) => {
  if (!open || !id) return
  resetStudyForm()
  applications.value = []
  const { data } = await axios.get(route('hr.employees.study-leave.applications', id))
  applications.value = data
}, { immediate: true })

function onBasisChange() { studyError.value = '' }

function editPeriod(p) {
  Object.assign(studyForm, blankStudy(), {
    id: p.id, type: p.type,
    basis: p.basis === 'system' ? 'system' : 'manual',
    leave_application_id: p.leave_application_id ?? '',
    date_from: p.date_from ?? '', date_to: p.date_to ?? '',
    reference: p.reference ?? '', approving_authority: p.approving_authority ?? '',
    approved_on: p.approved_on ?? '', remarks: p.remarks ?? '',
  })
}

// Files travel as base64 JSON: Cloudflare blocks multipart uploads on this app.
function pickScan(e) {
  const file = e.target.files?.[0]
  if (!file) { studyForm.document_base64 = ''; studyForm.document_name = ''; return }
  const reader = new FileReader()
  reader.onload = () => { studyForm.document_base64 = reader.result; studyForm.document_name = file.name }
  reader.readAsDataURL(file)
}

function savePeriod() {
  studyError.value = ''
  studySaving.value = true
  const payload = { ...studyForm }
  delete payload.id
  const done = {
    preserveScroll: true,
    onSuccess: () => { resetStudyForm() },
    onError: (errors) => { studyError.value = Object.values(errors)[0] ?? 'Could not save.' },
    onFinish: () => { studySaving.value = false },
  }
  if (studyForm.id) router.put(route('hr.employees.study-leave.update', studyForm.id), payload, done)
  else router.post(route('hr.employees.study-leave.store', props.employee.id), payload, done)
}

async function removePeriod(p) {
  const ok = await Swal.fire({
    title: 'Remove this study leave?',
    text: 'The DTR days it plotted go back to their normal status.',
    icon: 'warning', showCancelButton: true, confirmButtonText: 'Remove',
  })
  if (!ok.isConfirmed) return
  router.delete(route('hr.employees.study-leave.destroy', p.id), { preserveScroll: true })
}
</script>
