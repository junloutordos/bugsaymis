<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import { PrinterIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import AppActionCell from '@/Components/AppActionCell.vue'

const props = defineProps({
  pending: { type: Array, default: () => [] },
  signed: { type: Array, default: () => [] },
  hasPin: { type: Boolean, default: false },
  hasSignatureImage: { type: Boolean, default: false },
  signatureUri: { type: String, default: null },
})

const tab = ref('pending')
const tabs = computed(() => [
  { key: 'pending', label: `To sign (${props.pending.length})` },
  { key: 'signed', label: `Signed (${props.signed.length})` },
])

const selected = ref([])
const allSelected = computed(() => props.pending.length > 0 && selected.value.length === props.pending.length)
function toggleAll() {
  selected.value = allSelected.value ? [] : props.pending.map((s) => s.id)
}

const showPin = ref(false)
const pinIds = ref([])
const signing = ref(false)
const pinError = ref('')
const progress = ref(0)

// The server signs at most this many slips per request (KMS call per slip); bigger selections go in chunks.
const CHUNK = 50

function formatDate(d) {
  return d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—'
}
function formatDateTime(d) {
  return d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—'
}

function start(ids) {
  if (!props.hasSignatureImage) {
    Swal.fire({ icon: 'info', title: 'Set your signature first', text: 'Add your signature image in Profile → Signature, then come back to sign.' })
    return
  }
  pinIds.value = ids
  pinError.value = ''
  showPin.value = true
}

async function confirm(pin) {
  signing.value = true
  pinError.value = ''
  progress.value = 0
  const ids = [...pinIds.value]
  let done = 0
  try {
    for (let i = 0; i < ids.length; i += CHUNK) {
      const chunk = ids.slice(i, i + CHUNK)
      const { data } = await axios.post(route('homeroom-attendance.signatures.sign'), { slip_ids: chunk, pin })
      done += data.signed.length
      progress.value = Math.min(i + chunk.length, ids.length)
    }
    showPin.value = false
    selected.value = []
    router.reload()
    await Swal.fire({ icon: 'success', title: done === 1 ? 'Slip signed.' : `${done} slips signed.`, timer: 1400, showConfirmButton: false })
  } catch (err) {
    const msg = err.response?.data?.errors?.pin?.[0] ?? err.response?.data?.message ?? 'Failed to sign.'
    pinError.value = progress.value > 0
      ? `${msg} ${progress.value} of ${ids.length} slips were signed before it stopped. Close this and sign again to continue with the rest.`
      : msg
    if (progress.value > 0) router.reload({ only: ['pending', 'signed'] })
  } finally {
    signing.value = false
  }
}

const open = (url) => window.open(url, '_blank')
</script>

<template>
  <Head title="For Signatures" />
  <AdminLayout title="For Signatures">
    <AppPageHeader
      title="For Signatures"
      subtitle="Class Admission Slips that need your digital signature"
    />

    <AppTabs v-model="tab" :tabs="tabs">
      <template #tab-pending>
        <div v-if="pending.length" class="flex items-center justify-between mb-3">
          <label class="flex items-center gap-2 text-sm text-slate-600">
            <input type="checkbox" :checked="allSelected" class="rounded border-slate-300" @change="toggleAll" />
            Select all {{ pending.length }}
          </label>
          <AppButton :disabled="!selected.length" @click="start(selected)">
            <PencilSquareIcon class="h-4 w-4 mr-1" /> Sign selected ({{ selected.length }})
          </AppButton>
        </div>

        <AppTable :is-empty="!pending.length" :skeleton-cols="6">
          <template #head>
            <tr>
              <th class="w-10 px-4 py-2.5"></th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Offense</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">You sign as</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Issued</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Actions</th>
            </tr>
          </template>
          <tr v-for="s in pending" :key="s.id" class="hover:bg-slate-50">
            <td class="px-4 py-3"><input v-model="selected" type="checkbox" :value="s.id" class="rounded border-slate-300" /></td>
            <td class="px-4 py-3 text-slate-700">
              {{ s.student_name }}
              <div class="text-xs text-slate-400">{{ s.section }}</div>
            </td>
            <td class="px-4 py-3 text-slate-500 text-sm">
              {{ s.infraction_type_label }}
              <span v-if="s.offense_count" class="text-xs text-slate-400">· {{ s.offense_count }} {{ s.offense_unit_label }}</span>
              <div class="text-xs text-slate-400">{{ formatDate(s.infraction_date) }}</div>
            </td>
            <td class="px-4 py-3 text-xs text-slate-500">
              <AppBadge v-for="r in s.roles" :key="r" color="slate" class="mr-1">{{ r }}</AppBadge>
              <div v-if="s.subjects.length" class="mt-1">{{ s.subjects.join(', ') }}</div>
            </td>
            <td class="px-4 py-3 text-slate-500 text-xs">{{ formatDate(s.issued_at) }}</td>
            <td class="px-4 py-3 text-right">
              <div class="flex items-center justify-end gap-1.5">
                <AppIconButton intent="view" label="View slip" @click="open(s.print_url)" />
                <AppButton size="sm" @click="start([s.id])">Sign</AppButton>
              </div>
            </td>
          </tr>
        </AppTable>
      </template>

      <template #tab-signed>
        <AppTable :is-empty="!signed.length" :skeleton-cols="5">
          <template #head>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Offense</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Signed as</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Signed</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Actions</th>
            </tr>
          </template>
          <tr v-for="s in signed" :key="s.id" class="hover:bg-slate-50">
            <td class="px-4 py-3 text-slate-700">
              {{ s.student_name }}
              <div class="text-xs text-slate-400">{{ s.section }}</div>
            </td>
            <td class="px-4 py-3 text-slate-500 text-sm">{{ s.infraction_type_label }} · {{ formatDate(s.infraction_date) }}</td>
            <td class="px-4 py-3 text-xs text-slate-500">
              <AppBadge v-for="r in s.roles" :key="r" color="green" class="mr-1">{{ r }}</AppBadge>
            </td>
            <td class="px-4 py-3 text-slate-500 text-xs">{{ formatDateTime(s.signed_at) }}</td>
            <td class="px-4 py-3 text-right">
              <AppActionCell>
                <AppIconButton intent="view" label="View slip" @click="open(s.print_url)" />
              </AppActionCell>
            </td>
          </tr>
        </AppTable>
      </template>
    </AppTabs>

    <DigitalSignaturePin
      :show="showPin"
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      :loading="signing"
      :server-error="pinError"
      :uses="Math.ceil(pinIds.length / CHUNK)"
      :confirm-label="signing && pinIds.length > 1 ? `Signing ${progress} of ${pinIds.length}…` : pinIds.length > 1 ? `Sign all ${pinIds.length} slips` : 'Sign slip'"
      @confirm="confirm"
      @cancel="showPin = false"
    />
  </AdminLayout>
</template>
