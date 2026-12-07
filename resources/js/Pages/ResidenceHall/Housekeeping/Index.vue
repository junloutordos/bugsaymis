<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import WatSignModal from '@/Pages/ClassRecord/Wat/components/WatSignModal.vue'
import { CalendarDaysIcon, CheckCircleIcon, ExclamationTriangleIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  hall: String, halls: Array, date: String, isWorkday: Boolean,
  items: Object, rooms: Array, inspectors: Array, batch: Object, can: Object, hasPin: Boolean, window: Array,
})

const LABELS = { 4: 'Very Good', 3: 'Good', 2: 'Fair', 1: 'Needs Improvement' }
const fmtDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })
const fmtDateTime = (d) => d ? new Date(d).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : ''
const hallName = (h) => (h === 'BRH' ? 'Boys Residence Hall' : h === 'GRH' ? 'Girls Residence Hall' : h)

const hall = ref(props.hall)
const date = ref(props.date)
function go() {
  router.get(route('rh.housekeeping.index'), { hall: hall.value, date: date.value }, { preserveState: false, replace: true })
}

// ── State ─────────────────────────────────────────────────────────────────
const status = computed(() => props.batch?.status ?? 'draft')
const editable = computed(() => props.can.submit && props.isWorkday && ['draft', 'returned'].includes(status.value))
const done = computed(() => props.rooms.filter(r => r.check).length)
const returnedRooms = computed(() => props.rooms.filter(r => r.check?.returned))
const allScored = computed(() => props.rooms.length > 0 && done.value === props.rooms.length)
const canSubmit = computed(() => editable.value && allScored.value && returnedRooms.value.length === 0)
const average = computed(() => {
  const c = props.rooms.filter(r => r.check)
  return c.length ? (c.reduce((a, r) => a + r.check.average, 0) / c.length).toFixed(2) : '—'
})
const needs = computed(() => props.rooms.filter(r => r.check && !r.check.passed).length)

const STATUS = {
  draft:     { label: 'In progress', color: 'slate' },
  submitted: { label: 'Waiting for the SSD Chief', color: 'amber' },
  returned:  { label: 'Returned — correct the rooms', color: 'red' },
  conformed: { label: 'Conformed by the SSD Chief', color: 'green' },
}

// ── Room scoring ──────────────────────────────────────────────────────────
const open = ref(null)
const scores = ref({})
const saving = ref(false)
const saveError = ref('')

function openRoom(room) {
  open.value = room
  saveError.value = ''
  scores.value = {}
  for (const n of Object.keys(props.items)) scores.value[n] = room.check?.scores?.[`item_${n}`] ?? 0
}
const itemKeys = computed(() => Object.keys(props.items))
const missing = computed(() => itemKeys.value.filter(n => !scores.value[n]))
const total = computed(() => itemKeys.value.reduce((a, n) => a + (scores.value[n] || 0), 0))
const avg = computed(() => (missing.value.length ? null : total.value / itemKeys.value.length))

function saveRoom() {
  if (missing.value.length) { saveError.value = 'Score every item (' + missing.value.join(', ') + ' still blank).'; return }
  saving.value = true
  router.post(route('rh.housekeeping.store'), { hall: props.hall, date: props.date, room_id: open.value.id, scores: scores.value }, {
    preserveScroll: true,
    onSuccess: () => { open.value = null },
    onError: (e) => { saveError.value = e.scores || e.status || e.room || e.date || 'Could not save this room.' },
    onFinish: () => { saving.value = false },
  })
}

// ── Submit ────────────────────────────────────────────────────────────────
const inspectorId = ref('')
const showSign = ref(false)
const signing = ref(false)
const signError = ref('')

function askSubmit() {
  if (!inspectorId.value) { signError.value = ''; document.getElementById('inspector')?.focus(); return }
  signError.value = ''
  showSign.value = true
}
function submitBatch({ pin }) {
  signing.value = true
  router.post(route('rh.housekeeping.submit'), { hall: props.hall, date: props.date, inspector_id: inspectorId.value, pin }, {
    preserveScroll: true,
    onSuccess: () => { showSign.value = false },
    onError: (e) => { signError.value = e.pin || e.status || e.inspector || e.date || 'Could not submit.' },
    onFinish: () => { signing.value = false },
  })
}
</script>

<template>
  <Head title="Good Housekeeping Checklist" />
  <AdminLayout title="Good Housekeeping Checklist">
    <AppPageHeader title="Good Housekeeping Checklist" :subtitle="`${hallName(hall)} · PSHS-00-F-RHU-05`"
      :breadcrumb="[{ label: 'Residence Hall', href: route('rh.dashboard') }, { label: 'Good Housekeeping Checklist' }]">
      <template #actions>
        <Link :href="route('rh.housekeeping.weekly', { hall, date })" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
          <CalendarDaysIcon class="h-4 w-4" /> Weekly summary
        </Link>
        <Link v-if="can.review" :href="route('rh.housekeeping.review', { hall, date })" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700">
          Review batches
        </Link>
      </template>
    </AppPageHeader>

    <!-- Hall / date -->
    <div class="mb-4 flex flex-wrap items-end gap-3">
      <div v-if="halls.length > 1">
        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Residence hall</label>
        <select v-model="hall" @change="go" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option v-for="h in halls" :key="h" :value="h">{{ hallName(h) }}</option>
        </select>
      </div>
      <div>
        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Date</label>
        <input v-model="date" type="date" @change="go" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>
      <AppBadge :color="STATUS[status].color" class="mb-1.5">{{ STATUS[status].label }}</AppBadge>
      <AppBadge v-if="batch.is_late" color="amber" class="mb-1.5">Submitted late</AppBadge>
    </div>

    <div v-if="!isWorkday" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
      {{ fmtDate(date) }} is a weekend. The checklist is done Monday to Friday, {{ window[0] }}–{{ window[1] }} AM while dormers are out of the rooms.
    </div>

    <template v-else>
      <!-- Status banners -->
      <div v-if="status === 'returned'" class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
        <p class="font-semibold">The SSD Chief returned {{ returnedRooms.length }} room(s) for correction.</p>
        <p v-if="batch.review_remarks" class="mt-1">{{ batch.review_remarks }}</p>
        <p class="mt-1 text-xs">Correct the highlighted rooms, then submit again.</p>
      </div>
      <div v-else-if="status === 'submitted'" class="mb-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span>Submitted {{ fmtDateTime(batch.submitted_at) }} · inspected by {{ batch.inspected_by }}. Rooms are locked while the SSD Chief reviews.</span>
      </div>
      <div v-else-if="status === 'conformed'" class="mb-4 flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
        <CheckCircleIcon class="mt-0.5 h-4 w-4 shrink-0" />
        <span>Conformed by {{ batch.reviewed_by }} on {{ fmtDateTime(batch.reviewed_at) }}.<template v-if="batch.review_remarks"> “{{ batch.review_remarks }}”</template></span>
      </div>
      <div v-else-if="!can.submit" class="mb-4 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">You can view this checklist but not fill it in.</div>

      <EmptyState v-if="!rooms.length" title="No rooms in this hall" subtitle="Add rooms under Residence Hall → Rooms first." />

      <template v-else>
        <!-- Progress -->
        <div class="mb-3 flex flex-wrap items-center gap-x-5 gap-y-1 text-sm text-slate-600">
          <span><b class="text-slate-900">{{ done }}</b> of {{ rooms.length }} rooms scored</span>
          <span>Average of all rooms <b class="text-slate-900">{{ average }}</b></span>
          <span v-if="needs"><b class="text-red-600">{{ needs }}</b> need improvement</span>
        </div>
        <div class="mb-4 h-1.5 overflow-hidden rounded-full bg-slate-100"><div class="h-full bg-indigo-500 transition-all" :style="{ width: (rooms.length ? done / rooms.length * 100 : 0) + '%' }"></div></div>

        <!-- Rooms -->
        <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
          <button v-for="r in rooms" :key="r.id" type="button" @click="openRoom(r)"
            :disabled="!r.check && !editable"
            class="rounded-xl border p-3 text-left transition focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:cursor-default"
            :class="r.check?.returned ? 'border-red-300 bg-red-50' : r.check ? (r.check.passed ? 'border-emerald-200 bg-white hover:bg-emerald-50/40' : 'border-amber-300 bg-amber-50/50') : 'border-dashed border-slate-300 bg-white hover:bg-slate-50'">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Room</p>
            <p class="text-xl font-bold text-slate-900">{{ r.room_number }}</p>
            <p v-if="r.check?.returned" class="mt-1 text-xs font-semibold text-red-600">Returned</p>
            <template v-else-if="r.check">
              <p class="mt-1 text-xs text-slate-600">Total {{ r.check.total }} · Avg {{ r.check.average.toFixed(2) }}</p>
              <p class="text-xs font-semibold" :class="r.check.passed ? 'text-emerald-600' : 'text-amber-600'">{{ r.check.passed ? 'Passed' : 'Needs improvement' }}</p>
            </template>
            <p v-else class="mt-1 text-xs text-slate-400">Not scored</p>
            <p v-if="r.check?.returned && r.check.return_remarks" class="mt-1 line-clamp-2 text-xs text-red-700">{{ r.check.return_remarks }}</p>
          </button>
        </div>

        <!-- Submit -->
        <div v-if="editable" class="mt-6 rounded-xl border border-slate-200 bg-white p-4">
          <h3 class="text-sm font-semibold text-slate-900">Submit the day</h3>
          <p class="mt-0.5 text-xs text-slate-500">All {{ rooms.length }} rooms are submitted together to the SSD Chief with your signing PIN.</p>
          <div class="mt-3 max-w-md">
            <label for="inspector" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Inspected by (Dorm In-Charge)</label>
            <select id="inspector" v-model="inspectorId" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              <option value="">Select the Dorm In-Charge…</option>
              <option v-for="i in inspectors" :key="i.id" :value="i.id">{{ i.name }}</option>
            </select>
            <p v-if="!inspectors.length" class="mt-1 text-xs text-amber-600">No active Dorm Manager is listed for this hall. Ask HR/Admin to add one under Clinic Referral referrers.</p>
          </div>
          <p v-if="!allScored" class="mt-3 text-xs text-slate-500">Score the remaining {{ rooms.length - done }} room(s) to enable Submit.</p>
          <p v-else-if="returnedRooms.length" class="mt-3 text-xs text-red-600">Correct the {{ returnedRooms.length }} returned room(s) first.</p>
          <div class="mt-3">
            <AppButton :disabled="!canSubmit || !inspectorId" @click="askSubmit">Submit to SSD Chief</AppButton>
          </div>
        </div>
      </template>
    </template>

    <!-- Room scoring -->
    <AppModal :show="!!open" :title="open ? `Room ${open.room_number}` : ''" :subtitle="fmtDate(date)" size="lg" @close="open = null">
      <div v-if="open" class="space-y-3">
        <p class="text-xs text-slate-500">4 – Very Good · 3 – Good · 2 – Fair · 1 – Needs Improvement. Passing score: average of 3.</p>
        <p v-if="open.check?.returned && open.check.return_remarks" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"><b>SSD Chief:</b> {{ open.check.return_remarks }}</p>

        <div v-for="(text, n) in items" :key="n" class="rounded-lg border px-3 py-2" :class="scores[n] ? 'border-slate-200' : 'border-slate-300 bg-slate-50'">
          <p class="text-sm text-slate-800"><span class="mr-1 font-semibold text-slate-500">{{ n }}.</span>{{ text }}</p>
          <div class="mt-2 grid grid-cols-4 gap-1.5">
            <button v-for="s in [4, 3, 2, 1]" :key="s" type="button" :disabled="!editable" @click="scores[n] = s"
              :aria-pressed="scores[n] === s" :title="LABELS[s]"
              class="rounded-lg border px-1 py-2 text-center text-xs font-semibold transition disabled:opacity-70"
              :class="scores[n] === s ? (s >= 3 ? 'border-emerald-500 bg-emerald-500 text-white' : 'border-amber-500 bg-amber-500 text-white') : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'">
              <span class="block text-base leading-none">{{ s }}</span>
              <span class="mt-0.5 block text-[10px] font-medium leading-tight">{{ LABELS[s] }}</span>
            </button>
          </div>
        </div>

        <div class="sticky bottom-0 -mx-1 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 bg-white px-1 pt-3">
          <p class="text-sm text-slate-600">
            Total <b class="text-slate-900">{{ total }}</b>
            · Average <b class="text-slate-900">{{ avg === null ? '—' : avg.toFixed(2) }}</b>
            <span v-if="avg !== null" class="ml-1 font-semibold" :class="avg >= 3 ? 'text-emerald-600' : 'text-amber-600'">{{ avg >= 3 ? 'PASSED' : 'NEEDS IMPROVEMENT' }}</span>
          </p>
          <div class="flex gap-2">
            <AppButton variant="secondary" @click="open = null">Close</AppButton>
            <AppButton v-if="editable" :loading="saving" :disabled="missing.length > 0" @click="saveRoom">Save room</AppButton>
          </div>
        </div>
        <p v-if="saveError" class="flex items-center gap-1.5 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600"><ExclamationTriangleIcon class="h-4 w-4" />{{ saveError }}</p>
      </div>
    </AppModal>

    <WatSignModal
      :show="showSign"
      title="Submit the Good Housekeeping Checklist"
      :subtitle="`${hallName(hall)} · ${fmtDate(date)}`"
      :summary="[{ label: 'Rooms', value: String(rooms.length) }, { label: 'Average of all rooms', value: String(average) }, { label: 'Need improvement', value: String(needs) }, { label: 'Inspected by', value: inspectors.find(i => i.id === inspectorId)?.name ?? '' }]"
      consequence="All rooms are submitted together to the SSD Chief and locked until they conform or return them."
      :has-pin="hasPin"
      :loading="signing"
      :server-error="signError"
      confirm-label="Sign & submit"
      @confirm="submitBatch"
      @cancel="showSign = false"
    />
  </AdminLayout>
</template>
