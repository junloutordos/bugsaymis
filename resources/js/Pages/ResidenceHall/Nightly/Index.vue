<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import {
  ChevronLeftIcon, ChevronRightIcon, PrinterIcon, PlusIcon, PencilSquareIcon, EyeIcon, UserGroupIcon,
  CheckBadgeIcon, ClockIcon, ExclamationTriangleIcon, MoonIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  date:        String,
  isTonight:   Boolean,
  board:       Array,
  fileNight:   String,    // the night a form filed right now would belong to, or null while forms are closed
  needsReview: Array,
  can:         Object,
  halls:       Array,
})

const fmtTime = (d) => new Date(d).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
const fmtDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })
const fmtShort = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

function shift(days) {
  const d = new Date(props.date + 'T00:00:00')
  d.setDate(d.getDate() + days)
  const p = (n) => String(n).padStart(2, '0')
  go(`${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`)
}
const go = (date) => router.get(route('rh.nightly.index'), { date }, { preserveScroll: true })

const canFileHere = computed(() => props.can.submit && props.fileNight === props.date)

// The hall to open a form for: always the user's own, or the card's hall when they work both.
const createUrl = (type, hall) => route('rh.nightly.create', { type, hall })

// ── Monthly register ───────────────────────────────────────────────────────
const showRegister = ref(false)
const reg = ref({ month: props.date.slice(0, 7), hall: props.halls[0], format: 'pdf' })
const registerUrl = computed(() => route('rh.nightly.register', reg.value))
</script>

<template>
  <Head title="Nightly Monitoring" />
  <AdminLayout title="Residence Hall">
    <div class="mx-auto max-w-5xl space-y-6">

      <AppPageHeader title="Nightly Monitoring" subtitle="6 PM Headcount, 7 PM Study Time and 10 PM Lights Off"
        :breadcrumb="[{ label: 'Residence Hall', href: route('rh.dashboard') }, { label: 'Nightly Monitoring' }]">
        <template #actions>
          <AppButton v-if="can.export" variant="secondary" data-help="nm-register" @click="showRegister = true">
            <PrinterIcon class="h-4 w-4" /> Monthly Register
          </AppButton>
          <AppButton v-if="can.names" as="link" variant="secondary" :href="route('rh.clinic-referrals.index')">
            <UserGroupIcon class="h-4 w-4" /> Checked By Names
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Night picker -->
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white px-4 py-3 shadow-sm ring-1 ring-slate-200/70" data-help="nm-date">
        <div class="flex items-center gap-1">
          <button type="button" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100" aria-label="Previous night" @click="shift(-1)"><ChevronLeftIcon class="h-5 w-5" /></button>
          <div class="px-2">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Night of</p>
            <p class="font-heading text-sm font-semibold text-slate-900">{{ fmtDate(date) }}</p>
          </div>
          <button type="button" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100" aria-label="Next night" @click="shift(1)"><ChevronRightIcon class="h-5 w-5" /></button>
        </div>
        <div class="flex items-center gap-2">
          <input type="date" :value="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                 @change="go($event.target.value)" />
          <AppButton v-if="!isTonight" variant="secondary" size="sm" @click="go('')">Latest night</AppButton>
        </div>
      </div>

      <!-- Nights waiting for the SSD Chief -->
      <div v-if="needsReview.length" class="rounded-xl border border-blue-200 bg-blue-50/60 px-4 py-3">
        <p class="flex items-center gap-1.5 text-sm font-medium text-blue-800"><ClockIcon class="h-4 w-4" /> Waiting for your confirmation</p>
        <div class="mt-2 flex flex-wrap gap-2">
          <Link v-for="n in needsReview" :key="n.date + n.hall" :href="route('rh.nightly.show', [n.date, n.hall])"
                class="rounded-full bg-white px-3 py-1 text-xs font-medium text-blue-700 ring-1 ring-blue-200 hover:bg-blue-100">
            {{ fmtShort(n.date) }} · {{ n.hall }}
          </Link>
        </div>
      </div>

      <!-- Halls -->
      <div class="grid grid-cols-1 gap-6" :class="board.length > 1 ? 'lg:grid-cols-2' : ''" data-help="nm-board">
        <section v-for="h in board" :key="h.hall" class="app-card overflow-hidden">
          <header class="flex items-center justify-between border-b border-slate-100 bg-slate-50/60 px-5 py-3">
            <div>
              <h2 class="font-heading text-sm font-semibold text-slate-900">{{ h.label }}</h2>
              <p class="text-xs text-slate-500">{{ h.summary.forms }} of 3 forms<template v-if="h.summary.absent !== null"> · {{ h.summary.absent }} absent at headcount</template></p>
            </div>
            <AppBadge v-if="h.review?.status === 'confirmed'" color="green">Confirmed</AppBadge>
            <AppBadge v-else-if="h.summary.forms === 3" color="blue">Awaiting SSD Chief</AppBadge>
            <AppBadge v-else color="amber">Incomplete</AppBadge>
          </header>

          <ul class="divide-y divide-slate-100">
            <li v-for="f in h.forms" :key="f.type" class="flex items-center justify-between gap-3 px-5 py-3.5">
              <div class="min-w-0">
                <p class="text-sm font-medium text-slate-900">{{ f.label }} <span class="font-normal text-slate-400">· {{ f.time }}</span></p>
                <p v-if="f.record" class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-500">
                  <span>{{ fmtTime(f.record.submitted_at) }} · {{ f.record.checked_by_name }}</span>
                  <span v-if="f.type === 'headcount'">· {{ f.record.present_count }} present, {{ f.record.absent_count }} absent</span>
                  <AppBadge v-if="f.record.is_late" color="amber">Late</AppBadge>
                </p>
                <p v-else class="mt-0.5 flex items-center gap-1 text-xs text-slate-400"><ExclamationTriangleIcon class="h-3.5 w-3.5" /> Not submitted</p>
              </div>
              <div class="flex shrink-0 items-center gap-1.5">
                <AppButton v-if="!f.record && canFileHere" as="link" size="sm" :href="createUrl(f.type, h.hall)">
                  <PlusIcon class="h-4 w-4" /> File
                </AppButton>
                <AppButton v-if="f.record?.can_edit" as="link" variant="secondary" size="sm" :href="route('rh.nightly.edit', f.record.id)">
                  <PencilSquareIcon class="h-4 w-4" /> Edit
                </AppButton>
              </div>
            </li>
          </ul>

          <footer class="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/40 px-5 py-3">
            <p v-if="h.review?.status === 'confirmed'" class="flex items-center gap-1.5 text-xs text-slate-600">
              <CheckBadgeIcon class="h-4 w-4 text-success-600" /> Checked by {{ h.review.confirmed_by }}
            </p>
            <p v-else class="text-xs text-slate-400">Not yet confirmed by the SSD Chief</p>
            <AppButton as="link" variant="secondary" size="sm" :href="route('rh.nightly.show', [date, h.hall])">
              <EyeIcon class="h-4 w-4" /> Open night
            </AppButton>
          </footer>
        </section>
      </div>

      <p v-if="!board.length" class="rounded-xl bg-white p-8 text-center text-sm text-slate-500 shadow-sm ring-1 ring-slate-200/70">
        <MoonIcon class="mx-auto mb-2 h-8 w-8 text-slate-300" /> No hall is assigned to your account.
      </p>
      <p v-else-if="can.submit && !fileNight" class="text-center text-xs text-slate-400">Forms open at 5:00 PM and a night can still be filed until 12 NN the next day.</p>
    </div>

    <AppModal :show="showRegister" title="Monthly register" subtitle="Day 1 to 31 of the month, for printing and the ISO audit" size="md" @close="showRegister = false">
      <div class="space-y-4">
        <div>
          <label class="app-label">Month</label>
          <input v-model="reg.month" type="month" class="app-input" />
        </div>
        <div>
          <label class="app-label">Hall</label>
          <select v-model="reg.hall" class="app-input">
            <option v-for="h in halls" :key="h" :value="h">{{ h === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall' }}</option>
          </select>
        </div>
        <div>
          <label class="app-label">Format</label>
          <select v-model="reg.format" class="app-input">
            <option value="pdf">PDF (print)</option>
            <option value="csv">CSV (spreadsheet)</option>
          </select>
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showRegister = false">Close</AppButton>
        <AppButton as="a" :href="registerUrl" target="_blank"><PrinterIcon class="h-4 w-4" /> Download</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
