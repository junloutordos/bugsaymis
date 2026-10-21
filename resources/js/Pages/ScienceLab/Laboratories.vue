<script setup>
import { computed, ref } from 'vue'
import { Head, useForm, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppModal from '@/Components/AppModal.vue'
import { PlusIcon, PencilIcon, TrashIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'

const MAX_PDF_BYTES = 10 * 1024 * 1024

const props = defineProps({
  profiles: Array,
  availableRooms: Array,
  staff: Array,
})

const showModal = ref(false)
const editing = ref(null)
const fileName = ref('')
const fileError = ref('')

const form = useForm({
  room_id: '', in_charge_user_id: '',
  status: 'active', remarks: '', safety_procedure_base64: null,
})

// ── Filter by in-charge: everyone, all SRS, all SRA, one person, or unassigned ──
const inChargeFilter = ref('all')

const assignedStaff = computed(() => {
  const ids = new Set(props.profiles.map(p => p.in_charge_user_id).filter(Boolean))
  return props.staff.filter(s => ids.has(s.id))
})
const srsStaff = computed(() => assignedStaff.value.filter(s => s.type === 'SRS'))
const sraStaff = computed(() => assignedStaff.value.filter(s => s.type === 'SRA'))

const filtered = computed(() => {
  const f = inChargeFilter.value
  if (f === 'all') return props.profiles
  if (f === 'SRS' || f === 'SRA') return props.profiles.filter(p => p.in_charge_type === f)
  if (f === 'none') return props.profiles.filter(p => !p.in_charge_user_id)
  return props.profiles.filter(p => String(p.in_charge_user_id) === f.replace('user:', ''))
})

// ── Room → building / floor (read-only, from Room Data Management) ──────────
const selectedRoom = computed(() => props.availableRooms.find(r => String(r.id) === String(form.room_id)) ?? null)

function floorLabel(floor) {
  return floor === null || floor === undefined || floor === '' ? '—' : `Floor ${floor}`
}

function resetFile() {
  fileName.value = ''
  fileError.value = ''
  form.safety_procedure_base64 = null
}

function openCreate() {
  editing.value = null
  form.reset()
  form.clearErrors()
  resetFile()
  showModal.value = true
}
function openEdit(p) {
  editing.value = p
  form.clearErrors()
  form.room_id = p.room_id
  form.in_charge_user_id = p.in_charge_user_id || ''
  form.status = p.status
  form.remarks = p.remarks || ''
  resetFile()
  showModal.value = true
}
function onFile(e) {
  const f = e.target.files[0]
  resetFile()
  if (!f) return
  if (f.type !== 'application/pdf') {
    fileError.value = 'Upload a single PDF file.'
    e.target.value = ''
    return
  }
  if (f.size > MAX_PDF_BYTES) {
    fileError.value = 'The PDF must be 10 MB or smaller.'
    e.target.value = ''
    return
  }
  const reader = new FileReader()
  reader.onload = () => {
    form.safety_procedure_base64 = reader.result
    fileName.value = f.name
  }
  reader.readAsDataURL(f)
}
function submit() {
  if (fileError.value) return
  const opts = { preserveScroll: true, onSuccess: () => (showModal.value = false) }
  if (editing.value) form.put(route('science-lab.laboratories.update', editing.value.id), opts)
  else form.post(route('science-lab.laboratories.store'), opts)
}
function remove(p) {
  if (confirm(`Remove ${p.room} from the laboratories?`)) {
    router.delete(route('science-lab.laboratories.destroy', p.id), { preserveScroll: true })
  }
}
</script>

<template>
  <Head title="Laboratories" />
  <AdminLayout title="Laboratories">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-slate-500">Add rooms as managed laboratories and assign the in-charge SRS/SRA.</p>
      <div class="flex flex-wrap items-center gap-3">
        <select v-model="inChargeFilter" aria-label="Filter by in-charge" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="all">All in-charge</option>
          <option value="SRS">All SRS</option>
          <option value="SRA">All SRA</option>
          <option value="none">Unassigned</option>
          <optgroup v-if="srsStaff.length" label="SRS">
            <option v-for="s in srsStaff" :key="s.id" :value="`user:${s.id}`">{{ s.name }}</option>
          </optgroup>
          <optgroup v-if="sraStaff.length" label="SRA">
            <option v-for="s in sraStaff" :key="s.id" :value="`user:${s.id}`">{{ s.name }}</option>
          </optgroup>
        </select>
        <button @click="openCreate" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">
          <PlusIcon class="h-4 w-4" /> Add Laboratory
        </button>
      </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <table class="min-w-full divide-y divide-slate-100 text-sm">
        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr>
            <th class="px-4 py-3 text-left">Laboratory</th>
            <th class="px-4 py-3 text-left">Building</th>
            <th class="px-4 py-3 text-left">Floor</th>
            <th class="px-4 py-3 text-left">In-charge (SRS/SRA)</th>
            <th class="px-4 py-3 text-left">Safety Documents (PDF)</th>
            <th class="px-4 py-3 text-left">Status</th>
            <th class="px-4 py-3"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-50">
          <tr v-for="p in filtered" :key="p.id" class="hover:bg-slate-50/50">
            <td class="px-4 py-3">
              <div class="font-medium text-slate-800">{{ p.room }}</div>
              <div class="text-xs text-slate-400">{{ p.code }}<span v-if="p.capacity"> · cap {{ p.capacity }}</span></div>
            </td>
            <td class="px-4 py-3">{{ p.building || '—' }}</td>
            <td class="px-4 py-3">{{ floorLabel(p.floor) }}</td>
            <td class="px-4 py-3">
              {{ p.in_charge || '—' }}
              <span v-if="p.in_charge_type" class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-500">{{ p.in_charge_type }}</span>
            </td>
            <td class="px-4 py-3">
              <a v-if="p.has_safety_doc" :href="p.safety_doc_url" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-indigo-600 hover:underline">
                <DocumentTextIcon class="h-4 w-4" /> View PDF
              </a>
              <span v-else class="text-slate-400">—</span>
            </td>
            <td class="px-4 py-3">
              <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', p.status === 'active' ? 'bg-emerald-50 text-emerald-600' : 'bg-slate-100 text-slate-500']">{{ p.status }}</span>
            </td>
            <td class="px-4 py-3 text-right">
              <button @click="openEdit(p)" class="mr-1 rounded p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Edit laboratory"><PencilIcon class="h-4 w-4" /></button>
              <button @click="remove(p)" class="rounded p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label="Remove laboratory"><TrashIcon class="h-4 w-4" /></button>
            </td>
          </tr>
          <tr v-if="!filtered.length">
            <td colspan="7" class="px-4 py-10 text-center text-slate-400">
              {{ profiles.length ? 'No laboratories match this filter.' : 'No laboratories added yet.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <AppModal :show="showModal" :title="editing ? 'Edit Laboratory' : 'Add Laboratory'" size="lg" @close="showModal = false">
      <form @submit.prevent="submit" class="space-y-4">
        <div v-if="!editing">
          <label class="mb-1 block text-sm font-medium text-slate-600">Room</label>
          <select v-model="form.room_id" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
            <option value="">Select room…</option>
            <option v-for="r in availableRooms" :key="r.id" :value="r.id">{{ r.label }}</option>
          </select>
          <p v-if="form.errors.room_id" class="mt-1 text-xs text-rose-600">{{ form.errors.room_id }}</p>
        </div>
        <div v-else class="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-600">{{ editing.room }}</div>

        <!-- Building / floor come from the room's own record (Room Data Management) -->
        <div class="grid grid-cols-2 gap-4">
          <div>
            <label class="mb-1 block text-sm font-medium text-slate-600">Building</label>
            <div class="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-600">{{ (editing ? editing.building : selectedRoom?.building) || '—' }}</div>
          </div>
          <div>
            <label class="mb-1 block text-sm font-medium text-slate-600">Floor</label>
            <div class="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-600">{{ floorLabel(editing ? editing.floor : selectedRoom?.floor) }}</div>
          </div>
        </div>
        <p class="-mt-2 text-xs text-slate-400">Building and floor are managed in Room Data Management.</p>

        <div class="grid grid-cols-2 gap-4">
          <div>
            <label class="mb-1 block text-sm font-medium text-slate-600">In-charge (SRS/SRA)</label>
            <select v-model="form.in_charge_user_id" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">
              <option value="">—</option>
              <option v-for="s in staff" :key="s.id" :value="s.id">{{ s.name }} ({{ s.type }})</option>
            </select>
            <p v-if="form.errors.in_charge_user_id" class="mt-1 text-xs text-rose-600">{{ form.errors.in_charge_user_id }}</p>
          </div>
          <div>
            <label class="mb-1 block text-sm font-medium text-slate-600">Status</label>
            <select v-model="form.status" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
        </div>

        <div>
          <label class="mb-1 block text-sm font-medium text-slate-600">Safety Documents (PDF)</label>
          <input type="file" accept="application/pdf" @change="onFile" class="block w-full text-sm text-slate-500 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-1.5 file:text-indigo-600" />
          <p class="mt-1 text-xs text-slate-400">
            One PDF file only, up to 10 MB.
            <span v-if="editing?.has_safety_doc">Choosing a file replaces the current one.</span>
          </p>
          <p v-if="fileName" class="mt-1 text-xs text-emerald-600">Ready to upload: {{ fileName }}</p>
          <p v-if="fileError || form.errors.safety_procedure_base64" class="mt-1 text-xs text-rose-600">{{ fileError || form.errors.safety_procedure_base64 }}</p>
        </div>
        <div>
          <label class="mb-1 block text-sm font-medium text-slate-600">Remarks</label>
          <textarea v-model="form.remarks" rows="2" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm"></textarea>
        </div>
      </form>
      <template #footer>
        <button @click="showModal = false" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancel</button>
        <button @click="submit" :disabled="form.processing || !!fileError" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">Save</button>
      </template>
    </AppModal>
  </AdminLayout>
</template>
