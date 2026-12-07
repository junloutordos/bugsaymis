<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import WatSignModal from '@/Pages/ClassRecord/Wat/components/WatSignModal.vue'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  hall: String, halls: Array, date: String, items: Object, pending: Array, batch: Object, rooms: Array,
  hasPin: Boolean, signatureUri: String,
})

const fmtDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })
const fmtShort = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })
const fmtDateTime = (d) => d ? new Date(d).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : ''
const hallName = (h) => (h === 'BRH' ? 'Boys Residence Hall' : h === 'GRH' ? 'Girls Residence Hall' : h)

const hall = ref(props.hall)
const date = ref(props.date)
function go() { router.get(route('rh.housekeeping.review'), { hall: hall.value, date: date.value }, { replace: true }) }

const isOpen = computed(() => props.batch?.status === 'submitted')
const canAct = computed(() => isOpen.value && !props.batch.own)
const average = computed(() => props.rooms.length ? (props.rooms.reduce((a, r) => a + r.average, 0) / props.rooms.length).toFixed(2) : '—')
const needs = computed(() => props.rooms.filter(r => !r.passed).length)

// Return: tick rooms, remark each
const ret = ref({})            // room id => remark (key present = ticked)
const overall = ref('')
const tickedCount = computed(() => Object.keys(ret.value).length)
function toggle(id) {
  if (id in ret.value) { const c = { ...ret.value }; delete c[id]; ret.value = c } else ret.value = { ...ret.value, [id]: '' }
}
const returnError = ref('')
const returning = ref(false)
function returnRooms() {
  const rooms = {}
  for (const [id, r] of Object.entries(ret.value)) {
    if (!r.trim()) { returnError.value = 'Give a remark for every room you return.'; return }
    rooms[id] = r.trim()
  }
  if (!Object.keys(rooms).length) { returnError.value = 'Tick at least one room to return.'; return }
  returnError.value = ''
  returning.value = true
  router.post(route('rh.housekeeping.return', { batchId: props.batch.id }), { rooms, remarks: overall.value }, {
    preserveScroll: true,
    onSuccess: () => { ret.value = {}; overall.value = '' },
    onError: (e) => { returnError.value = e.rooms || e.status || 'Could not return the batch.' },
    onFinish: () => { returning.value = false },
  })
}

// Conform
const showSign = ref(false)
const signing = ref(false)
const signError = ref('')
function conform({ pin, remarks }) {
  signing.value = true
  router.post(route('rh.housekeeping.conform', { batchId: props.batch.id }), { pin, remarks }, {
    preserveScroll: true,
    onSuccess: () => { showSign.value = false },
    onError: (e) => { signError.value = e.pin || e.status || 'Could not conform the batch.' },
    onFinish: () => { signing.value = false },
  })
}
const expanded = ref(null)
</script>

<template>
  <Head title="Review Good Housekeeping Checklist" />
  <AdminLayout title="Review Good Housekeeping Checklist">
    <AppPageHeader title="Review the Good Housekeeping Checklist" subtitle="Check every room of the day in one review, then conform it or return rooms with remarks."
      :breadcrumb="[{ label: 'Residence Hall', href: route('rh.dashboard') }, { label: 'Good Housekeeping Checklist', href: route('rh.housekeeping.index') }, { label: 'Review' }]" />

    <!-- Waiting -->
    <div v-if="pending.length" class="mb-4 flex flex-wrap items-center gap-2">
      <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Waiting for you</span>
      <Link v-for="p in pending" :key="p.id" :href="route('rh.housekeeping.review', { hall: p.hall, date: p.date })"
        class="rounded-full border border-amber-300 bg-amber-50 px-3 py-1 text-xs font-medium text-amber-800 hover:bg-amber-100">{{ p.hall }} · {{ fmtShort(p.date) }}</Link>
    </div>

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
    </div>

    <EmptyState v-if="!batch" :title="`Nothing submitted for ${hall} on ${fmtDate(date)}`" subtitle="The Dorm Assistant has not submitted this day yet." />

    <template v-else>
      <div class="mb-4 rounded-xl border border-slate-200 bg-white p-4">
        <div class="flex flex-wrap items-center gap-2">
          <h2 class="text-base font-semibold text-slate-900">{{ hallName(hall) }} · {{ fmtDate(date) }}</h2>
          <AppBadge :color="{ submitted: 'amber', returned: 'red', conformed: 'green' }[batch.status]">{{ { submitted: 'Waiting for review', returned: 'Returned to Dorm Assistant', conformed: 'Conformed' }[batch.status] }}</AppBadge>
          <AppBadge v-if="batch.is_late" color="amber">Late</AppBadge>
          <AppBadge v-if="batch.cycle > 1" color="slate">Resubmission {{ batch.cycle - 1 }}</AppBadge>
        </div>
        <p class="mt-1 text-sm text-slate-600">
          Submitted by {{ batch.submitted_by }} · {{ fmtDateTime(batch.submitted_at) }} · inspected by {{ batch.inspected_by }}
        </p>
        <p class="mt-1 text-sm text-slate-600">{{ rooms.length }} rooms · average of all rooms <b class="text-slate-900">{{ average }}</b> · <b :class="needs ? 'text-red-600' : 'text-slate-900'">{{ needs }}</b> need improvement</p>
        <p v-if="batch.status === 'conformed'" class="mt-1 text-sm text-emerald-700">Conformed by {{ batch.reviewed_by }} · {{ fmtDateTime(batch.reviewed_at) }}<template v-if="batch.review_remarks"> · “{{ batch.review_remarks }}”</template></p>
        <p v-if="batch.own && isOpen" class="mt-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">You submitted this batch, so someone else must review it.</p>
      </div>

      <!-- Rooms -->
      <div class="space-y-2">
        <div v-for="r in rooms" :key="r.id" class="rounded-xl border bg-white" :class="r.returned ? 'border-red-300' : (r.id in ret) ? 'border-amber-300' : 'border-slate-200'">
          <div class="flex flex-wrap items-center gap-3 px-3 py-2.5">
            <label v-if="canAct" class="flex items-center gap-2 text-xs text-slate-500">
              <input type="checkbox" :checked="r.id in ret" @change="toggle(r.id)" class="h-4 w-4 rounded border-slate-300 text-indigo-600" />
              <span class="sr-only">Return room {{ r.room_number }}</span>
            </label>
            <button type="button" class="flex flex-1 items-center gap-3 text-left" @click="expanded = expanded === r.id ? null : r.id">
              <span class="w-16 text-sm font-bold text-slate-900">Room {{ r.room_number }}</span>
              <span class="text-sm text-slate-600">Total {{ r.total }} · Avg {{ r.average.toFixed(2) }}</span>
              <span class="text-xs font-semibold" :class="r.passed ? 'text-emerald-600' : 'text-amber-600'">{{ r.passed ? 'Passed' : 'Needs improvement' }}</span>
              <span v-if="r.returned" class="text-xs font-semibold text-red-600">Returned</span>
              <ChevronDownIcon class="ml-auto h-4 w-4 text-slate-400 transition" :class="expanded === r.id ? 'rotate-180' : ''" />
            </button>
          </div>
          <div v-if="r.returned && r.return_remarks" class="border-t border-red-100 bg-red-50 px-3 py-2 text-xs text-red-700">{{ r.return_remarks }}</div>
          <div v-if="r.id in ret" class="border-t border-amber-100 px-3 py-2">
            <input v-model="ret[r.id]" type="text" maxlength="1000" placeholder="What must be corrected in this room?" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div v-if="expanded === r.id" class="border-t border-slate-100 px-3 py-2">
            <div v-for="(text, n) in items" :key="n" class="flex items-start justify-between gap-3 py-1 text-xs">
              <span class="text-slate-600"><b class="text-slate-400">{{ n }}.</b> {{ text }}</span>
              <span class="shrink-0 rounded px-1.5 py-0.5 font-semibold" :class="r.scores['item_' + n] >= 3 ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'">{{ r.scores['item_' + n] }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Decision -->
      <div v-if="canAct" class="mt-5 rounded-xl border border-slate-200 bg-white p-4">
        <h3 class="text-sm font-semibold text-slate-900">Your decision</h3>
        <div class="mt-3 flex flex-wrap items-center gap-2">
          <AppButton @click="signError = ''; showSign = true" :disabled="tickedCount > 0">Conform the whole batch</AppButton>
          <span class="text-xs text-slate-400">or</span>
          <AppButton variant="secondary" :loading="returning" :disabled="tickedCount === 0" @click="returnRooms">Return {{ tickedCount || '' }} room{{ tickedCount === 1 ? '' : 's' }} with remarks</AppButton>
        </div>
        <p class="mt-2 text-xs text-slate-500">To return rooms, tick them above and write what must be corrected. Only those rooms reopen for the Dorm Assistant.</p>
        <textarea v-if="tickedCount" v-model="overall" rows="2" maxlength="2000" placeholder="Note to the Dorm Assistant (optional)" class="mt-3 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
        <p v-if="returnError" class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600">{{ returnError }}</p>
      </div>
    </template>

    <WatSignModal
      :show="showSign"
      title="Conform the Good Housekeeping Checklist"
      :subtitle="`${hallName(hall)} · ${fmtDate(date)}`"
      :summary="[{ label: 'Rooms', value: String(rooms.length) }, { label: 'Average of all rooms', value: String(average) }, { label: 'Need improvement', value: String(needs) }]"
      consequence="Your e-signature, date and time are stamped on every room of this day, and the day is archived."
      :has-pin="hasPin"
      :signature-uri="signatureUri"
      :loading="signing"
      :server-error="signError"
      with-remarks
      confirm-label="Sign & conform"
      tone="emerald"
      @confirm="conform"
      @cancel="showSign = false"
    />
  </AdminLayout>
</template>
