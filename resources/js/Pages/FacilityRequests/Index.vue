<script setup>
import { Head, usePage, useForm, router } from "@inertiajs/vue3";
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { ref, reactive, computed, watch } from "vue";
import axios from "axios";
import { PencilSquareIcon, TrashIcon, PrinterIcon, XCircleIcon } from "@heroicons/vue/24/outline";
import CsmForm from '@/Components/CsmForm.vue'
import Swal from 'sweetalert2'
import AdminLayout from "@/Layouts/AdminLayout.vue";
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'

const props = defineProps({
  requests:     Object,
  facilities:   Array,
  misUsers:     Array,
  filters:      { type: Object, default: () => ({}) },
  hasPin:       { type: Boolean, default: false },
  signatureUri: { type: String,  default: null },
});
const page = usePage();
const roleName = computed(() => page.props.auth?.user?.role?.name ?? '');
const roleNames = computed(() => page.props.auth?.user?.roleNames ?? (roleName.value ? [roleName.value] : []));
const hasRole = (role) => roleNames.value.includes(role);
const hasAnyRole = (...roles) => roles.some(r => roleNames.value.includes(r));

const usersList = ref(props.misUsers || [])

const searchQuery = ref(props.filters?.search ?? '')
const isLoading = ref(false)

const buildParams = (pageNum = undefined) => ({
  search: searchQuery.value || undefined,
  per_page: props.filters?.per_page || undefined,
  page: pageNum || undefined,
})

function applyFilters() {
    isLoading.value = true
    router.get(route('facility-requests.index'), buildParams(), {
      preserveState: true,
      replace: true,
      only: ['requests', 'filters'],
      onFinish: () => { isLoading.value = false },
    })
}

function clearFilters() {
  searchQuery.value = ''
  isLoading.value = true
  router.get(route('facility-requests.index'), {}, {
    preserveState: true,
    replace: true,
    only: ['requests', 'filters'],
    onFinish: () => { isLoading.value = false },
  })
}

function goToPage(pageNum) {
  isLoading.value = true
  router.get(route('facility-requests.index'), buildParams(pageNum), {
    preserveState: true,
    replace: true,
    only: ['requests', 'filters'],
    onFinish: () => { isLoading.value = false },
  })
}

const filteredRequests = computed(() => props.requests?.data ?? [])
const currentPage = computed(() => props.requests?.current_page ?? 1)
const totalPages = computed(() => props.requests?.last_page ?? 1)

// Column count varies with role — mirrors which columns are actually rendered below.
const emptyColspan = computed(() => hasAnyRole('Staff','Faculty','GSU Head','Administrator','DivisionChief') ? 8 : 9)

// ── Status badge color mapping (AppBadge color keywords) ─────────────────────
function statusColor(status) {
  const s = (status ?? '').toString().toLowerCase().trim()
  if (['approved', 'ocd approved', 'fad approved'].includes(s)) return 'green'
  if (['pending', 'pending division chief approval', 'pending fad approval', 'pending ocd approval'].includes(s)) return 'amber'
  if (['declined', 'rejected', 'cancelled'].includes(s)) return 'red'
  return 'slate'
}

const showModal = ref(false);
const editingRequest = ref(null);
const form = useForm({
  unit: '',
  activity: '',
  purpose: '',
  requires_it_assistance: false,
  assigned_mis_user: null,
  venue: [],
  date_start: '',
  date_end: '',
  time_start: '',
  time_end: '',
  equipment: [],
  equipment_quantities: {},
  others: '',
  nature: '',
  nature_other: '',
  participants: '',
  male: null,
  female: null,
});

// Client-side inline validation state
const fieldErrors = reactive({
  activity: '',
  purpose: '',
  nature: '',
  nature_other: '',
  participants: '',
  date_start: '',
  date_end: '',
  time_start: '',
  time_end: '',
  venue: '',
  equipment_quantities: {},
});

const validateField = (field) => {
  switch (field) {
    case 'activity':
      fieldErrors.activity = form.activity && String(form.activity).trim() ? '' : 'Activity is required';
      break;
    case 'purpose':
      fieldErrors.purpose = form.purpose && String(form.purpose).trim() ? '' : 'Purpose is required';
      break;
    case 'nature':
      fieldErrors.nature = form.nature ? '' : 'Nature of activity is required';
      if (form.nature !== 'Others') fieldErrors.nature_other = '';
      break;
    case 'nature_other':
      fieldErrors.nature_other = (form.nature === 'Others' && (!form.nature_other || !String(form.nature_other).trim())) ? 'Please specify nature' : '';
      break;
    case 'participants':
      fieldErrors.participants = form.participants && String(form.participants).trim() ? '' : 'Participants description is required';
      break;
    case 'date_start':
      fieldErrors.date_start = form.date_start ? '' : 'Start date is required';
      if (form.date_start) {
        const [y, m, d] = form.date_start.split('-').map(Number)
        const picked = new Date(y, m - 1, d)
        const minD   = new Date(minEventDate.value)
        if (picked < minD) fieldErrors.date_start = 'Event date must be at least 2 days from today.'
      }
      if (form.date_start && form.date_end) {
        fieldErrors.date_end = (new Date(form.date_end) < new Date(form.date_start)) ? 'End date cannot be before start date' : '';
      }
      break;
    case 'date_end':
      fieldErrors.date_end = form.date_end ? '' : 'End date is required';
      if (form.date_start && form.date_end) {
        fieldErrors.date_end = (new Date(form.date_end) < new Date(form.date_start)) ? 'End date cannot be before start date' : '';
      }
      break;
    case 'time_start':
      fieldErrors.time_start = form.time_start ? '' : 'Start time is required';
      if (form.time_start && form.time_end) {
        fieldErrors.time_end = (form.time_end <= form.time_start) ? 'End time must be after start time' : '';
      }
      break;
    case 'time_end':
      fieldErrors.time_end = form.time_end ? '' : 'End time is required';
      if (form.time_start && form.time_end) {
        fieldErrors.time_end = (form.time_end <= form.time_start) ? 'End time must be after start time' : '';
      }
      break;
    case 'venue':
      fieldErrors.venue = Array.isArray(form.venue) && form.venue.length > 0 ? '' : 'Select at least one venue';
      break;
    case 'equipment_quantities':
      // ensure quantities for selected equipment are >=1 if provided
      fieldErrors.equipment_quantities = {};
      for (const eq of form.equipment || []) {
        const q = Number(form.equipment_quantities?.[eq] ?? 0);
        fieldErrors.equipment_quantities[eq] = q >= 1 ? '' : 'Enter quantity >= 1';
      }
      break;
  }
};

const validateAll = () => {
  ['activity','purpose','nature','nature_other','participants','date_start','date_end','time_start','time_end','venue','equipment_quantities'].forEach(f => validateField(f));
  // check if any errors exist
  const hasFieldErr = Object.values(fieldErrors).some(v => {
    if (typeof v === 'string') return v && v.length > 0;
    return false;
  });
  // check equipment quantities errors
  const eqErr = Object.values(fieldErrors.equipment_quantities || {}).some(v => v && v.length > 0);
  return !hasFieldErr && !eqErr;
};

const facilityMap = (props.facilities || []).reduce((m, f) => {
  m[f.id] = f.name;
  return m;
}, {});

const venueDisplay = (venue) => {
  if (!venue) return '—';
  const arr = Array.isArray(venue) ? venue : [venue];
  if (arr.length === 0) return '—';
  return arr.map(v => facilityMap[v] ?? v).join(', ');
};

const openModal = (req = null) => {
  editingRequest.value = req ?? null;
  if (req) {
    form.reset();
    form.requestor = req.requester?.name ?? req.requestor;
    form.unit = req.requester?.division?.division_name ?? req.unit;
    form.activity = req.activity;
    form.purpose = req.purpose;
    // parse stored nature: may contain "Others: detail"
    if (req.nature && req.nature.toString().startsWith('Others:')) {
      form.nature = 'Others';
      form.nature_other = req.nature.toString().replace(/^Others:\s*/i, '');
    } else {
      form.nature = req.nature ?? '';
      form.nature_other = '';
    }
    form.participants = req.participants ?? '';
    form.male = req.male ?? null;
    form.female = req.female ?? null;
    form.venue = Array.isArray(req.venue) ? req.venue : (req.venue ? req.venue : []);
    form.equipment = Array.isArray(req.equipment) ? req.equipment : (req.equipment ? req.equipment : []);
    form.equipment_quantities = req.equipment_quantities ?? {};
    form.others = req.others ?? '';
    form.date_start = req.date_start;
    form.date_end = req.date_end;
    form.time_start = req.time_start ?? '';
    form.time_end = req.time_end ?? '';
    form.assigned_mis_user = req.assigned_mis_user ?? null;
  } else {
    form.reset();
  }
  // reset client-side field errors when opening modal
  Object.keys(fieldErrors).forEach(k => {
    if (k === 'equipment_quantities') fieldErrors[k] = {};
    else fieldErrors[k] = '';
  });
  showModal.value = true;
};

const closeModal = () => { showModal.value = false; editingRequest.value = null; form.reset(); };

// Layer 1: min date for event date pickers — today + 2 days
const minEventDate = computed(() => {
  const d = new Date()
  d.setDate(d.getDate() + 2)
  return d.toISOString().slice(0, 10)
})

// ── CSM ───────────────────────────────────────────────────────────────────────
const showCsmModal   = ref(false)
const requestToCsm   = ref(null)
const showCsmPin     = ref(false)
const csmPinLoading  = ref(false)

function openCsmModal(req) {
  requestToCsm.value = req
  if (props.hasPin) {
    showCsmPin.value = true
  } else {
    handleCsmPinConfirm(null)
  }
}

async function handleCsmPinConfirm(pin) {
  showCsmPin.value = false
  if (!requestToCsm.value) return
  csmPinLoading.value = true
  try {
    await axios.post(route('facility-requests.sign-completion', requestToCsm.value.id), { pin })
  } catch {
    // non-blocking — signature failure doesn't block CSM survey
  } finally {
    csmPinLoading.value = false
  }
  showCsmModal.value = true
}

const hasPendingConfirmation = computed(() => {
  const uid = page.props.auth?.user?.id
  if (!uid) return false
  return requestsList.value.some(r => r.status === 'Approved' && r.requestor_id === uid)
})

async function handleNewRequest() {
  if (hasPendingConfirmation.value) {
    await Swal.fire({
      icon: 'warning',
      title: 'Action Required',
      text: 'You have a Facility Request that has been approved and is pending your confirmation. Please rate the service first before submitting a new request.',
      confirmButtonText: 'OK',
    })
    return
  }
  openModal()
}

const onItAssistanceChange = async () => {
  if (!form.requires_it_assistance) return  // unchecking — nothing to check

  try {
    const { data } = await axios.get(route('jobrequests.check-pending'))
    if (data.has_pending) {
      form.requires_it_assistance = false
      form.assigned_mis_user = null
      await Swal.fire({
        icon: 'warning',
        title: 'Cannot Require Technical Assistance',
        html: `You have <strong>${data.count}</strong> unrated IT Job Request${data.count > 1 ? 's' : ''} with status <em>Acted by MIS</em>.<br><br>
               Please go to <strong>IT Job Requests</strong>, confirm completion, and rate the service first before requesting technical assistance.`,
        confirmButtonText: 'Understood',
      })
    }
  } catch {
    // silently ignore network errors
  }
}

// ── PIN modal for submission ──────────────────────────────────────────────────
const showSubmitPin = ref(false)
const pinLoading    = ref(false)
function handlePinCancel() { showSubmitPin.value = false }
function handlePinConfirm(pin) {
  pinLoading.value = true
  if (pin) form.pin = pin
  doPostStore()
}

function openPinModal() {
  if (!validateAll()) { Swal.fire({ icon: 'error', title: 'Validation failed', text: 'Please fix the highlighted errors before submitting.' }); return }
  if (form.date_start) {
    const [y, m, d] = form.date_start.split('-').map(Number)
    const picked = new Date(y, m - 1, d)
    const minD   = new Date(); minD.setDate(minD.getDate() + 2); minD.setHours(0, 0, 0, 0)
    if (picked < minD) { Swal.fire('Filing Not Allowed', 'Facility requests must be filed at least 2 days before the event date.', 'error'); return }
  }
  showSubmitPin.value = true
}

function doPostStore() {
  const onError = (errors) => {
    const venueErr = errors?.venue ?? page.props.errors?.venue
    const text = venueErr ? (Array.isArray(venueErr) ? venueErr.join(', ') : venueErr) : (Object.values(errors || {}).flat().join(', ') || 'Failed to submit')
    Swal.fire({ icon: 'error', title: 'Failed to submit', text })
    pinLoading.value = false; showSubmitPin.value = false
  }
  form.post(route('facility-requests.store'), {
    onSuccess: () => { closeModal(); showSubmitPin.value = false; Swal.fire({ icon: 'success', title: 'Request submitted', timer: 1200, showConfirmButton: false }).then(() => { window.location.reload() }) },
    onError,
    onFinish: () => { pinLoading.value = false },
  })
}

const submit = () => {
  if (!validateAll()) { Swal.fire({ icon: 'error', title: 'Validation failed', text: 'Please fix the highlighted errors before submitting.' }); return }

  // Layer 2: pre-submit guard — catches manually typed dates that bypass the min attribute
  if (form.date_start) {
    const [y, m, d] = form.date_start.split('-').map(Number)
    const picked = new Date(y, m - 1, d)
    const minD   = new Date(); minD.setDate(minD.getDate() + 2); minD.setHours(0, 0, 0, 0)
    if (picked < minD) {
      Swal.fire('Filing Not Allowed', 'Facility requests must be filed at least 2 days before the event date.', 'error')
      return
    }
  }
  const onError = (errors) => {
    const venueErr = errors?.venue ?? page.props.errors?.venue;
    const text = venueErr ? (Array.isArray(venueErr) ? venueErr.join(', ') : venueErr) : (Object.values(errors || {}).flat().join(', ') || 'Failed to submit');
    Swal.fire({ icon: 'error', title: editingRequest.value ? 'Failed to update' : 'Failed to submit', text })
  }
  if (editingRequest.value) {
    form.put(route('facility-requests.update', editingRequest.value.id), {
      onSuccess: () => { closeModal(); Swal.fire({ icon: 'success', title: 'Request updated', timer: 1200, showConfirmButton: false }).then(() => { window.location.reload() }) },
      onError,
    })
  } else {
    form.post(route('facility-requests.store'), {
      onSuccess: () => { closeModal(); Swal.fire({ icon: 'success', title: 'Request submitted', timer: 1200, showConfirmButton: false }).then(() => { window.location.reload() }) },
      onError,
    })
  }
}

const destroy = (req) => {
  Swal.fire({ title: 'Delete this facility request?', text: 'This action cannot be undone.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Yes, delete', cancelButtonText: 'Cancel' }).then((res) => {
    if (!res.isConfirmed) return
    import('@inertiajs/vue3').then(({ router }) => {
      router.delete(route('facility-requests.destroy', req.id), {
        onSuccess: () => { Swal.fire({ icon: 'success', title: 'Deleted', timer: 1000, showConfirmButton: false }).then(() => { window.location.reload() }) },
        onError: () => { Swal.fire({ icon: 'error', title: 'Failed to delete' }) }
      })
    })
  })
}

const cancelRequest = (req) => {
  const isOwner = req.requestor_id === page.props.auth.user.id
  Swal.fire({
    title: 'Cancel this facility request?',
    text: 'The venue will become available for other requesters.',
    icon: 'warning',
    input: 'textarea',
    inputLabel: isOwner ? 'Reason (optional)' : 'Reason (required — the requester will be notified)',
    inputPlaceholder: 'e.g. event postponed, no longer needed…',
    inputValidator: (value) => {
      if (!isOwner && !value?.trim()) return 'A reason is required when cancelling on someone else\'s behalf.'
    },
    showCancelButton: true,
    confirmButtonText: 'Yes, cancel request',
    cancelButtonText: 'Back',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.post(route('facility-requests.cancel', req.id), { cancel_reason: res.value || null }, {
      preserveScroll: true,
      onSuccess: () => { Swal.fire({ icon: 'success', title: 'Request cancelled', timer: 1200, showConfirmButton: false }).then(() => { window.location.reload() }) },
      onError: () => { Swal.fire({ icon: 'error', title: 'Failed to cancel request' }) },
    })
  })
}


const openPrint = (req) => {
  let url;
  try {
    url = route('facility-requests.print', req.id);
  } catch (e) {
    url = `/facility-requests/${req.id}/print`;
  }
  window.open(url, '_blank');
};

// Calendar modal state (facility bookings)
const showCalendar = ref(false);
const calendarMonth = ref(new Date());
const bookings = ref([]);

const monthLabel = computed(() => calendarMonth.value.toLocaleString(undefined, { month: 'long', year: 'numeric' }));

const fetchBookings = async () => {
  try {
    const res = await fetch('/facility-bookings');
    const data = await res.json();
    bookings.value = Array.isArray(data) ? data : [];
  } catch (e) {
    console.error('Failed to load facility bookings', e);
    bookings.value = [];
  }
};

const openCalendar = async () => {
  await fetchBookings();
  showCalendar.value = true;
};

const prevMonth = () => {
  const d = calendarMonth.value;
  calendarMonth.value = new Date(d.getFullYear(), d.getMonth() - 1, 1);
};

const nextMonth = () => {
  const d = calendarMonth.value;
  calendarMonth.value = new Date(d.getFullYear(), d.getMonth() + 1, 1);
};

const monthDays = computed(() => {
  const d = calendarMonth.value;
  const year = d.getFullYear();
  const month = d.getMonth();
  const days = [];
  const firstWeekday = new Date(year, month, 1).getDay();
  for (let i = 0; i < firstWeekday; i++) days.push(null);
  const last = new Date(year, month + 1, 0).getDate();
  for (let i = 1; i <= last; i++) {
    days.push(new Date(year, month, i));
  }
  while (days.length % 7 !== 0) days.push(null);
  return days;
});

const pad2 = (n) => (n < 10 ? '0' + n : String(n));
const formatYMD = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
const bookingsForDate = (dt) => {
  if (!dt) return [];
  const key = formatYMD(dt);
  return bookings.value.filter(b => (b.date || '').toString().slice(0,10) === key);
};

</script>

<template>
  <Head title="Facility Requests" />
  <AdminLayout title="Facility Requests">
    <div class="space-y-5">

      <AppPageHeader title="Facility Requests" subtitle="Manage facility and venue booking requests">
        <template #actions>
          <AppButton v-if="!hasRole('GSU Head')" @click.prevent="handleNewRequest()">
            + New Request
          </AppButton>
          <AppButton variant="secondary" @click.prevent="openCalendar()">
            View Calendar
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Search -->
      <AppFilterBar>
        <div class="relative flex-1 min-w-[180px] sm:w-72 sm:flex-none">
          <input
            v-model="searchQuery"
            type="text"
            placeholder="Search facility requests…"
            @keydown.enter.prevent="applyFilters"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400"
          />
          <span v-if="isLoading" class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs">Searching…</span>
        </div>
        <template #actions>
          <AppButton :disabled="isLoading" @click="applyFilters">Search</AppButton>
          <AppButton v-if="searchQuery" variant="secondary" :disabled="isLoading" @click="clearFilters">Clear</AppButton>
        </template>
      </AppFilterBar>

      <!-- Table card -->
      <AppTable :is-empty="filteredRequests.length === 0" :skeleton-cols="emptyColspan">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">#</th>
            <th v-if="!hasAnyRole('Staff','Faculty')" class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Requestor</th>
            <th v-if="!hasAnyRole('Staff','Faculty','GSU Head','Administrator','DivisionChief')" class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Unit</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Activity</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Date(s)</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Time(s)</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Venue</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Status</th>
            <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Action</th>
          </tr>
        </template>

        <tr v-for="req in filteredRequests" :key="req.id" class="hover:bg-indigo-50/40">
          <td class="px-4 py-3 text-sm text-slate-700">{{ req.id }}</td>
          <td v-if="!hasAnyRole('Staff','Faculty')" class="px-4 py-3 text-sm text-slate-700">{{ req.requester?.name ?? req.requestor ?? '—' }}</td>
          <td v-if="!hasAnyRole('Staff','Faculty','GSU Head','Administrator','DivisionChief')" class="px-4 py-3 text-sm text-slate-700">{{ req.requester?.division?.division_name ?? req.unit ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ req.activity ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-slate-700 whitespace-nowrap">
            {{ req.date_start ? new Date(req.date_start).toLocaleDateString() : '—' }}
            <span v-if="req.date_end"> — {{ new Date(req.date_end).toLocaleDateString() }}</span>
          </td>
          <td class="px-4 py-3 text-sm text-slate-700 whitespace-nowrap">
            <span v-if="req.time_start">{{ (req.time_start || '').slice(0,5) }}</span>
            <span v-if="req.time_end"> <span v-if="req.time_start">—</span> {{ (req.time_end || '').slice(0,5) }}</span>
            <span v-if="!req.time_start && !req.time_end">—</span>
          </td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ venueDisplay(req.venue) }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">
            <AppBadge :color="statusColor(req.status)">{{ req.status }}</AppBadge>
          </td>
          <td class="px-4 py-3 text-center">
            <div class="flex items-center gap-1.5 justify-center">
              <AppIconButton v-if="hasRole('Administrator')" label="Edit facility request" @click.prevent="openModal(req)">
                <PencilSquareIcon class="w-4 h-4" />
              </AppIconButton>
              <AppIconButton v-if="hasRole('Administrator')" label="Delete facility request" variant="danger" @click.prevent="destroy(req)">
                <TrashIcon class="w-4 h-4" />
              </AppIconButton>
              <AppIconButton
                v-if="(hasRole('Administrator') && (req.status === 'OCD Approved' || req.status === 'FAD Approved')) || (hasRole('GSU Head') && (req.status === 'OCD Approved' || req.status === 'FAD Approved'))"
                label="Print facility request"
                @click.prevent="openPrint(req)">
                <PrinterIcon class="w-4 h-4" />
              </AppIconButton>
              <AppIconButton
                v-if="(req.requestor_id === page.props.auth.user.id || hasAnyRole('Administrator','GSU Head')) && !['Declined','Cancelled'].includes(req.status)"
                label="Cancel facility request"
                variant="danger"
                @click.prevent="cancelRequest(req)">
                <XCircleIcon class="w-4 h-4" />
              </AppIconButton>
              <!-- CSM Survey button — shown to requestor when FAD approves -->
              <AppButton
                v-if="req.status === 'Approved' && req.requestor_id === page.props.auth.user.id"
                size="sm" variant="success"
                @click.prevent="openCsmModal(req)">
                Confirm &amp; Rate
              </AppButton>
            </div>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="req in filteredRequests" :key="req.id" class="p-4 space-y-2">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <p class="text-xs text-slate-500">Request #{{ req.id }}</p>
                <p class="text-sm font-semibold text-slate-800 mt-0.5 truncate">{{ req.activity ?? '—' }}</p>
                <p class="text-xs text-slate-600 mt-1">
                  <span v-if="!hasAnyRole('Staff','Faculty')">{{ req.requester?.name ?? req.requestor ?? '—' }}</span>
                  <span v-if="!hasAnyRole('Staff','Faculty','GSU Head','Administrator','DivisionChief')"> — {{ req.requester?.division?.division_name ?? req.unit ?? '—' }}</span>
                </p>
              </div>
              <div class="shrink-0 text-right text-xs text-slate-600">
                {{ req.date_start ? new Date(req.date_start).toLocaleDateString() : '—' }}
                <div v-if="req.date_end">— {{ new Date(req.date_end).toLocaleDateString() }}</div>
              </div>
            </div>
            <div class="mt-2 space-y-1 text-xs text-slate-700">
              <div><span class="font-medium text-slate-500">Time:</span> {{ req.time_start ? (req.time_start || '').slice(0,5) : '—' }}<span v-if="req.time_end"> — {{ (req.time_end || '').slice(0,5) }}</span></div>
              <div><span class="font-medium text-slate-500">Venue:</span> {{ venueDisplay(req.venue) }}</div>
              <div class="flex items-center gap-2"><span class="font-medium text-slate-500">Status:</span>
                <AppBadge :color="statusColor(req.status)">{{ req.status }}</AppBadge>
              </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-2">
              <AppButton v-if="hasRole('Administrator')" size="sm" @click.prevent="openModal(req)">
                <PencilSquareIcon class="w-3.5 h-3.5" /> Edit
              </AppButton>
              <AppButton v-if="hasRole('Administrator')" size="sm" variant="danger" @click.prevent="destroy(req)">
                <TrashIcon class="w-3.5 h-3.5" />
              </AppButton>
              <AppButton
                v-if="(hasRole('Administrator') && (req.status === 'OCD Approved' || req.status === 'FAD Approved')) || (hasRole('GSU Head') && (req.status === 'OCD Approved' || req.status === 'FAD Approved'))"
                size="sm" variant="secondary"
                @click.prevent="openPrint(req)">
                <PrinterIcon class="w-3.5 h-3.5" /> Print
              </AppButton>
              <AppButton
                v-if="(req.requestor_id === page.props.auth.user.id || hasAnyRole('Administrator','GSU Head')) && !['Declined','Cancelled'].includes(req.status)"
                size="sm" variant="danger"
                @click.prevent="cancelRequest(req)">
                <XCircleIcon class="w-3.5 h-3.5" /> Cancel
              </AppButton>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState title="No facility requests found" />
        </template>

        <template #footer>
          <PaginationControl
            :current-page="currentPage"
            :total-pages="totalPages"
            :total="props.requests?.total ?? 0"
            @prev="goToPage(currentPage - 1)"
            @next="goToPage(currentPage + 1)"
            @page="goToPage"
          />
        </template>
      </AppTable>

      <!-- Calendar Modal -->
      <AppModal :show="showCalendar" size="4xl" body-class="p-4" @close="showCalendar = false">
        <template #header>
          <div class="flex items-center gap-2">
            <AppIconButton label="Previous month" size="sm" @click.prevent="prevMonth">‹</AppIconButton>
            <span class="text-sm font-semibold text-slate-800">{{ monthLabel }}</span>
            <AppIconButton label="Next month" size="sm" @click.prevent="nextMonth">›</AppIconButton>
          </div>
        </template>
        <div class="grid grid-cols-7 gap-1 mb-1">
          <div v-for="d in ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']" :key="d" class="text-center text-xs font-semibold text-slate-500 py-1">{{ d }}</div>
        </div>
        <div class="grid grid-cols-7 gap-1">
          <template v-for="(d, idx) in monthDays" :key="d ? d.toISOString() : 'blank-' + idx">
            <div class="border border-slate-100 rounded-lg p-1.5 min-h-[72px] bg-white">
              <div class="text-xs text-slate-500 mb-1">{{ d ? d.getDate() : '' }}</div>
              <div class="space-y-0.5 text-xs">
                <div v-if="d" v-for="b in bookingsForDate(d)" :key="b.id" class="bg-indigo-50 text-indigo-700 p-1 rounded text-[10px]">
                  <div class="font-medium truncate">{{ b.facility_name ?? '—' }}</div>
                  <div class="text-indigo-500">{{ b.start_time ?? '—' }} — {{ b.end_time ?? '—' }}</div>
                </div>
              </div>
            </div>
          </template>
        </div>
        <template #footer>
          <AppButton variant="secondary" size="sm" @click.prevent="fetchBookings">Refresh</AppButton>
        </template>
      </AppModal>

      <!-- Create / Edit Modal -->
      <AppModal
        :show="showModal"
        :title="editingRequest ? 'Edit Facility Request' : 'New Facility Request'"
        size="lg"
        body-class="px-6 py-5 space-y-4"
        @close="closeModal"
      >
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Activity</label>
            <input v-model="form.activity" @input="validateField('activity')" type="text" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.activity ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.activity" class="mt-1 text-xs text-red-600">{{ fieldErrors.activity }}</p>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Purpose</label>
            <input v-model="form.purpose" @input="validateField('purpose')" type="text" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.purpose ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.purpose" class="mt-1 text-xs text-red-600">{{ fieldErrors.purpose }}</p>
          </div>
        </div>

        <div class="mt-2">
          <label class="inline-flex items-center gap-3">
            <input type="checkbox" v-model="form.requires_it_assistance" class="h-4 w-4"
                   @change="onItAssistanceChange" />
            <span class="text-sm text-slate-700">Requires IT Technical Assistance</span>
          </label>
          <p class="text-xs text-slate-500 mt-1">If enabled, an IT Job Request will be automatically created for this event.</p>
        </div>

        <div v-if="form.requires_it_assistance" class="mt-3">
          <label class="block text-xs font-medium text-slate-600 mb-1">Assign IT Personnel</label>
          <select v-model="form.assigned_mis_user" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400">
            <option :value="null">-- Assign Personnel--</option>
            <option v-for="u in usersList" :key="u.id" :value="u.id">{{ u.name }} - {{ u.position ?? '' }}</option>
          </select>
        </div>

        <div class="grid grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Nature of Activity</label>
            <select v-model="form.nature" @change="validateField('nature')" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.nature ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']">
              <option value="">-- Select Nature --</option>
              <option value="Curricular">Curricular</option>
              <option value="Co-Curricular">Co-Curricular</option>
              <option value="Others">Others (please specify)</option>
            </select>
            <p v-if="fieldErrors.nature" class="mt-1 text-xs text-red-600">{{ fieldErrors.nature }}</p>
          </div>

          <div v-if="form.nature === 'Others'">
            <label class="block text-xs font-medium text-slate-600 mb-1">Please specify</label>
            <input v-model="form.nature_other" @input="validateField('nature_other')" type="text" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.nature_other ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.nature_other" class="mt-1 text-xs text-red-600">{{ fieldErrors.nature_other }}</p>
          </div>

          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Participants (description)</label>
            <input v-model="form.participants" @input="validateField('participants')" type="text" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.participants ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" placeholder="e.g. Students, Faculty" />
            <p v-if="fieldErrors.participants" class="mt-1 text-xs text-red-600">{{ fieldErrors.participants }}</p>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Number of Male Participants</label>
            <input v-model.number="form.male" type="number" min="0" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Number of Female Participants</label>
            <input v-model.number="form.female" type="number" min="0" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400" />
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Start Date</label>
            <input v-model="form.date_start" @change="validateField('date_start')" type="date" :min="minEventDate" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.date_start ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.date_start" class="mt-1 text-xs text-red-600">{{ fieldErrors.date_start }}</p>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">End Date</label>
            <input v-model="form.date_end" @change="validateField('date_end')" type="date" :min="form.date_start || minEventDate" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.date_end ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.date_end" class="mt-1 text-xs text-red-600">{{ fieldErrors.date_end }}</p>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Start Time</label>
            <input v-model="form.time_start" @change="validateField('time_start')" type="time" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.time_start ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.time_start" class="mt-1 text-xs text-red-600">{{ fieldErrors.time_start }}</p>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">End Time</label>
            <input v-model="form.time_end" @change="validateField('time_end')" type="time" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.time_end ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" />
            <p v-if="fieldErrors.time_end" class="mt-1 text-xs text-red-600">{{ fieldErrors.time_end }}</p>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Venue</label>
            <select v-model="form.venue" multiple @change="validateField('venue')" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.venue ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']">
              <option v-for="f in props.facilities" :key="f.id" :value="f.id">{{ f.name }}</option>
            </select>
            <p v-if="fieldErrors.venue" class="mt-1 text-xs text-red-600">{{ fieldErrors.venue }}</p>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Equipment Needed</label>
            <select v-model="form.equipment" multiple @change="validateField('equipment_quantities')" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400">
              <option value="Chairs">Chairs</option>
              <option value="Tables">Tables</option>
              <option value="Microphone">Microphone</option>
              <option value="Whiteboard">Whiteboard</option>
              <option value="Projector">Projector</option>
              <option value="Electric Fans">Electric Fans</option>
              <option value="Airconditioner">Airconditioner</option>
              <option value="Trashbins">Trashbins</option>
            </select>
          </div>
        </div>

        <div v-if="form.equipment && form.equipment.length" class="space-y-2">
          <label class="block text-xs font-medium text-slate-600">Equipment Quantities</label>
          <div v-for="eq in form.equipment" :key="eq" class="flex flex-col sm:flex-row items-start sm:items-center gap-2">
            <div class="w-full sm:w-1/2 text-sm text-slate-700">{{ eq }}</div>
            <div class="w-full sm:w-1/2">
              <input type="number" min="1" v-model.number="form.equipment_quantities[eq]" @input="validateField('equipment_quantities')" :class="['w-full rounded-lg border bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500', fieldErrors.equipment_quantities?.[eq] ? 'border-red-400' : 'border-slate-200 focus:border-indigo-400']" placeholder="Quantity" />
              <p v-if="fieldErrors.equipment_quantities?.[eq]" class="mt-1 text-xs text-red-600">{{ fieldErrors.equipment_quantities[eq] }}</p>
            </div>
          </div>
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Other Equipment (describe)</label>
          <input v-model="form.others" type="text" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400" placeholder="e.g. podium, stage lights" />
        </div>

        <template #footer>
          <AppButton variant="secondary" @click.prevent="closeModal">Cancel</AppButton>
          <AppButton :loading="form.processing" :disabled="form.processing || pinLoading" @click.prevent="editingRequest ? submit() : openPinModal()">
            <span v-if="form.processing">Submitting…</span>
            <span v-else>Submit</span>
          </AppButton>
        </template>
      </AppModal>

    </div>
    <CsmForm
      :show="showCsmModal"
      respondable-type="facility-request"
      :respondable-id="requestToCsm?.id ?? 0"
      :transaction-date="requestToCsm?.date_filed?.slice(0,10) ?? requestToCsm?.created_at?.slice(0,10) ?? ''"
      office-availed="General Services Unit"
      service-key="facility"
      service-other-label=""
      @close="showCsmModal = false"
      @submitted="showCsmModal = false"
    />
    <DigitalSignaturePin
      :show="showSubmitPin"
      :hasPin="props.hasPin"
      :signatureUri="props.signatureUri"
      :loading="pinLoading"
      confirmLabel="Sign & Submit"
      @confirm="handlePinConfirm"
      @cancel="handlePinCancel"
    />
    <DigitalSignaturePin
      :show="showCsmPin"
      :hasPin="props.hasPin"
      :signatureUri="props.signatureUri"
      :loading="csmPinLoading"
      confirmLabel="Sign & Confirm"
      @confirm="handleCsmPinConfirm"
      @cancel="showCsmPin = false"
    />
  </AdminLayout>
</template>
