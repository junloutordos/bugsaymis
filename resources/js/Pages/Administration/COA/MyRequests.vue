<template>
  <Head title="My COA Requests" />
  <AdminLayout title="My COA Requests">
    <div class="space-y-5">

      <AppPageHeader title="My COA Requests"
        subtitle="Request a Certificate of Appearance for your visitors — the Campus Director approves and issues it">
        <template #actions>
          <AppButton @click="openForm">
            <PlusIcon class="h-4 w-4" /> New Request
          </AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success"
        class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>

      <AppCard :padded="false">
        <AppTable :is-empty="displayed.length === 0" :skeleton-cols="5" :card="false">
          <template #head>
            <tr>
              <th class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Purpose</th>
              <th class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Date of Appearance</th>
              <th class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Visitors</th>
              <th class="px-4 py-2.5 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Status</th>
              <th class="px-4 py-2.5 text-right text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Actions</th>
            </tr>
          </template>

          <tr v-for="r in displayed" :key="r.id" class="hover:bg-indigo-50/40 align-top">
            <td class="px-4 py-3">
              <p class="text-sm font-medium text-slate-800">{{ r.purpose }}</p>
              <p v-if="r.office_visited" class="text-xs text-slate-500">{{ r.office_visited }}</p>
              <p class="text-xs text-slate-400">Filed {{ fmtDate(r.filed_at) }}</p>
            </td>
            <td class="px-4 py-3 text-sm text-slate-600 whitespace-nowrap">
              {{ fmtDate(r.date_from) }}<template v-if="r.date_to && r.date_to !== r.date_from"><br />– {{ fmtDate(r.date_to) }}</template>
            </td>
            <td class="px-4 py-3">
              <button type="button" @click="detail = r" class="text-sm text-indigo-600 hover:text-indigo-700 font-medium">
                {{ r.certificates.length }} visitor(s)
              </button>
              <p class="text-xs text-slate-400 truncate max-w-[180px]">{{ r.certificates.map(c => c.visitor_name).join(', ') }}</p>
            </td>
            <td class="px-4 py-3">
              <AppBadge :color="STATUS[r.status].color">{{ STATUS[r.status].label }}</AppBadge>
              <p v-if="r.status === 'declined' && r.decision_remarks" class="text-xs text-danger-600 mt-1 max-w-[220px]">
                {{ r.decision_remarks }}
              </p>
              <p v-if="r.decided_at" class="text-xs text-slate-400 mt-0.5">{{ fmtDate(r.decided_at) }}</p>
            </td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
              <button type="button" @click="detail = r"
                class="p-1.5 rounded-lg text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors">
                <EyeIcon class="h-4 w-4" />
              </button>
              <AppButton v-if="r.status === 'requested'" variant="secondary" size="sm" class="ml-1" @click="confirmCancel(r)">
                Cancel
              </AppButton>
            </td>
          </tr>

          <template #empty>
            <EmptyState title="No requests yet"
              subtitle="File a request when an outside visitor needs a Certificate of Appearance."
              :icon="IdentificationIcon" />
          </template>
        </AppTable>

        <div v-if="totalPages > 1" class="px-4 py-3 border-t border-slate-100 flex items-center justify-between">
          <p class="text-xs text-slate-500">{{ requests.length }} request(s) — page {{ currentPage }} of {{ totalPages }}</p>
          <div class="flex gap-1">
            <AppButton variant="secondary" size="sm" :disabled="currentPage === 1" @click="currentPage--">Prev</AppButton>
            <AppButton variant="secondary" size="sm" :disabled="currentPage === totalPages" @click="currentPage++">Next</AppButton>
          </div>
        </div>
      </AppCard>
    </div>

    <!-- Details modal -->
    <AppModal :show="!!detail" title="Request Details" size="2xl" body-class="px-6 py-4 space-y-4" @close="detail = null">
      <template v-if="detail">
        <div class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
          <div class="col-span-2">
            <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Purpose</p>
            <p class="text-slate-800">{{ detail.purpose }}</p>
          </div>
          <div>
            <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Date of Appearance</p>
            <p class="text-slate-800">
              {{ fmtDate(detail.date_from) }}<template v-if="detail.date_to && detail.date_to !== detail.date_from"> – {{ fmtDate(detail.date_to) }}</template>
            </p>
          </div>
          <div>
            <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Office / Unit Visited</p>
            <p class="text-slate-800">{{ detail.office_visited || '—' }}</p>
          </div>
          <div v-if="detail.status === 'declined'" class="col-span-2 bg-danger-50 border border-danger-100 rounded-lg px-3 py-2">
            <p class="text-[11px] font-semibold text-danger-600 uppercase tracking-wider">Declined{{ detail.decided_by ? ' by ' + detail.decided_by : '' }}</p>
            <p class="text-sm text-danger-700">{{ detail.decision_remarks }}</p>
          </div>
        </div>

        <div class="space-y-2">
          <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Visitors</p>
          <div v-for="c in detail.certificates" :key="c.id"
            class="border border-slate-100 rounded-lg px-3 py-2 flex items-center justify-between gap-3">
            <div class="min-w-0">
              <p class="text-sm font-medium text-slate-800 truncate">{{ c.visitor_name }}</p>
              <p class="text-xs text-slate-500 truncate">
                <template v-if="c.position">{{ c.position }} · </template><template v-if="c.organization">{{ c.organization }} · </template>{{ c.email }}
              </p>
            </div>
            <div v-if="detail.status === 'issued' && c.control_number" class="flex items-center gap-2 shrink-0">
              <span class="font-mono text-xs text-slate-600">{{ c.control_number }}</span>
              <a :href="route('coa.requests.pdf', c.id)" target="_blank"
                class="p-1.5 rounded-lg text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors">
                <DocumentArrowDownIcon class="h-4 w-4" />
              </a>
            </div>
          </div>
        </div>
      </template>
      <template #footer>
        <AppButton variant="ghost" @click="detail = null">Close</AppButton>
      </template>
    </AppModal>

    <!-- New request modal -->
    <AppModal :show="modal" title="New COA Request" size="2xl" body-class="px-6 py-4 space-y-4" @close="modal = false">
      <div v-if="Object.keys(form.errors).length"
        class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-3 py-2 text-xs space-y-0.5">
        <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
      </div>

      <div class="grid grid-cols-2 gap-3">
        <div class="col-span-2">
          <AppInput v-model="form.purpose" label="Purpose of Visit" required
            placeholder="e.g. Benchmarking on laboratory facilities" />
        </div>
        <AppInput v-model="form.office_visited" label="Office / Unit Visited" placeholder="e.g. Science Laboratory" />
        <div class="grid grid-cols-2 gap-2">
          <AppInput v-model="form.date_from" type="date" label="Date From" required />
          <AppInput v-model="form.date_to" type="date" label="Date To" />
        </div>
      </div>

      <div class="space-y-2">
        <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Visitors — each receives their own certificate by email</p>
        <div v-for="(row, i) in form.visitors" :key="i" class="border border-slate-100 rounded-lg p-3 space-y-2 relative">
          <button type="button" @click="form.visitors.splice(i, 1)" :disabled="form.visitors.length === 1"
            class="absolute top-2 right-2 p-1 rounded-lg text-slate-400 hover:text-danger-600 hover:bg-danger-50 disabled:opacity-30 transition-colors">
            <XMarkIcon class="h-4 w-4" />
          </button>
          <div class="grid grid-cols-2 gap-2 pr-8">
            <AppInput v-model="row.visitor_name" label="Full Name" required placeholder="e.g. Juan A. Dela Cruz" />
            <AppInput v-model="row.email" type="email" label="Email" required placeholder="visitor@example.com" />
            <AppInput v-model="row.organization" label="Organization / Agency" placeholder="e.g. DepEd Caraga" />
            <AppInput v-model="row.position" label="Position" placeholder="e.g. Education Program Supervisor" />
          </div>
        </div>
        <AppButton variant="secondary" size="sm"
          @click="form.visitors.push({ visitor_name: '', organization: '', position: '', email: '' })">
          <PlusIcon class="h-3 w-3" /> Add Visitor
        </AppButton>
      </div>

      <AppTextarea v-model="form.remarks" label="Remarks" :rows="2" />

      <template #footer>
        <AppButton variant="ghost" @click="modal = false">Close</AppButton>
        <AppButton :loading="form.processing" @click="submit">Submit Request</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import Swal from 'sweetalert2'
import {
  CheckCircleIcon, DocumentArrowDownIcon, EyeIcon, IdentificationIcon, PlusIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  requests: { type: Array, default: () => [] },
})

const STATUS = {
  requested: { label: 'Pending OCD', color: 'amber' },
  issued:    { label: 'Issued',      color: 'green' },
  declined:  { label: 'Declined',    color: 'red' },
  cancelled: { label: 'Cancelled',   color: 'slate' },
}

const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(props.requests.length / PER_PAGE)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return props.requests.slice(start, start + PER_PAGE)
})

function fmtDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}

const detail = ref(null)
watch(() => props.requests, (rows) => {
  if (detail.value) detail.value = rows.find(r => r.id === detail.value.id) ?? null
})

const modal = ref(false)
const form = useForm({
  purpose: '',
  office_visited: '',
  date_from: '',
  date_to: '',
  remarks: '',
  visitors: [{ visitor_name: '', organization: '', position: '', email: '' }],
})

function openForm() {
  form.reset()
  form.clearErrors()
  modal.value = true
}

function submit() {
  form.post(route('coa.requests.store'), {
    preserveScroll: true,
    onSuccess: () => { modal.value = false },
  })
}

function confirmCancel(r) {
  Swal.fire({
    icon: 'warning',
    title: 'Cancel this request?',
    text: `"${r.purpose}" will be withdrawn. You can file a new request anytime.`,
    showCancelButton: true,
    confirmButtonText: 'Cancel Request',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.post(route('coa.requests.cancel', r.id), {}, { preserveScroll: true })
  })
}
</script>
