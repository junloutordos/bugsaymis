<script setup>
import { ref, computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import {
  PrinterIcon, PencilSquareIcon, ChatBubbleLeftEllipsisIcon, CheckIcon, FingerPrintIcon, ShieldCheckIcon,
  ExclamationTriangleIcon, CheckBadgeIcon, PlusIcon, ClockIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  date:      String,
  hall:      String,
  hallLabel: String,
  summary:   Object,
  records:   Array,
  review:    Object,
  events:    Array,
  hasPin:    Boolean,
  can:       Object,
})

const fmtDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })
const fmtDateTime = (d) => d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : null
const fmtTime = (d) => new Date(d).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })

const confirmed = computed(() => props.review?.status === 'confirmed')

// ── Confirm ────────────────────────────────────────────────────────────────
const act = useForm({ remarks: '', pin: '' })
function confirmNight() {
  if (props.hasPin && !/^\d{6}$/.test(act.pin)) { act.setError('pin', 'Enter your 6-digit signature PIN.'); return }
  act.clearErrors()
  act.transform(d => ({ ...d, pin: props.hasPin ? d.pin : null }))
    .post(route('rh.nightly.confirm', [props.date, props.hall]), {
      preserveScroll: true, onSuccess: () => act.reset(), onError: () => { act.pin = '' },
    })
}

// ── Addendum ───────────────────────────────────────────────────────────────
const showAddendum = ref(false)
const addendum = useForm({ note: '' })
const saveAddendum = () => addendum.post(route('rh.nightly.addendum', [props.date, props.hall]), {
  preserveScroll: true, onSuccess: () => { showAddendum.value = false; addendum.reset() },
})

// ── Misc ───────────────────────────────────────────────────────────────────
const lightbox = ref(null)
const showPresent = ref(false)
const EVENT_LABEL = { submitted: 'Submitted', edited: 'Edited', addendum: 'Addendum', confirmed: 'Confirmed', viewed: 'Opened', exported: 'Printed or exported', notified: 'SSD Chief notified' }
const EVENT_TONE = { submitted: 'indigo', edited: 'amber', addendum: 'purple', confirmed: 'green', viewed: 'slate', exported: 'slate', notified: 'blue' }
const showHistory = ref(false)
const shownEvents = computed(() => showHistory.value ? props.events : props.events.filter(e => !['viewed', 'exported', 'notified'].includes(e.action)))
const addenda = computed(() => props.events.filter(e => e.action === 'addendum'))
</script>

<template>
  <Head :title="`${hall} night ${date}`" />
  <AdminLayout title="Residence Hall">
    <div class="mx-auto max-w-5xl space-y-6">

      <AppPageHeader :title="hallLabel" :subtitle="`Night of ${fmtDate(date)}`"
        :breadcrumb="[{ label: 'Nightly Monitoring', href: route('rh.nightly.index', { date }) }, { label: `${hall} · ${date}` }]">
        <template #actions>
          <AppBadge v-if="confirmed" color="green">Confirmed</AppBadge>
          <AppBadge v-else-if="summary.forms === 3" color="blue">Awaiting SSD Chief</AppBadge>
          <AppBadge v-else color="amber">{{ summary.forms }} of 3 forms</AppBadge>
          <AppButton v-if="can.addendum && review" variant="secondary" @click="showAddendum = true">
            <ChatBubbleLeftEllipsisIcon class="h-4 w-4" /> Add Addendum
          </AppButton>
          <AppButton v-if="can.export && review" as="a" variant="secondary" target="_blank" :href="route('rh.nightly.pdf', [date, hall])">
            <PrinterIcon class="h-4 w-4" /> Print
          </AppButton>
        </template>
      </AppPageHeader>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2" data-help="nm-record">

          <section v-for="f in records" :key="f.type" class="app-card overflow-hidden">
            <header class="flex items-center justify-between border-b border-slate-100 bg-slate-50/60 px-5 py-3">
              <div>
                <h2 class="font-heading text-sm font-semibold text-slate-900">{{ f.label }} <span class="font-normal text-slate-400">· {{ f.time }}</span></h2>
                <p v-if="f.record" class="text-xs text-slate-500">
                  Submitted {{ fmtTime(f.record.submitted_at) }}<template v-if="f.record.updated"> · corrected afterwards</template>
                </p>
              </div>
              <div class="flex items-center gap-2">
                <AppBadge v-if="f.record?.is_late" color="amber"><ClockIcon class="mr-1 inline h-3 w-3" />Late</AppBadge>
                <AppButton v-if="f.record?.can_edit" as="link" variant="secondary" size="sm" :href="route('rh.nightly.edit', f.record.id)">
                  <PencilSquareIcon class="h-4 w-4" /> Edit
                </AppButton>
              </div>
            </header>

            <div v-if="!f.record" class="flex items-center justify-between gap-3 px-5 py-5">
              <p class="flex items-center gap-1.5 text-sm text-red-600"><ExclamationTriangleIcon class="h-4 w-4" /> Not submitted</p>
              <AppButton v-if="can.fileNow" as="link" size="sm" :href="route('rh.nightly.create', { type: f.type, hall })"><PlusIcon class="h-4 w-4" /> File now</AppButton>
            </div>

            <div v-else class="space-y-4 p-5">
              <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                <div><dt class="text-xs text-slate-500">Checked / Monitored by</dt><dd class="font-medium text-slate-900">{{ f.record.checked_by_name }}</dd></div>
                <div><dt class="text-xs text-slate-500">Submitted from account</dt><dd class="text-slate-700">{{ f.record.submitted_by_name }}</dd></div>
              </dl>

              <div v-if="f.type === 'headcount'">
                <div class="flex flex-wrap items-center gap-2 text-xs font-medium">
                  <span class="rounded-full bg-success-50 px-2.5 py-1 text-success-700">{{ f.record.present_count }} present</span>
                  <span class="rounded-full bg-red-50 px-2.5 py-1 text-red-700">{{ f.record.absent_count }} absent</span>
                </div>
                <div v-if="f.record.absent_count" class="max-sm:overflow-x-auto"><table v-stack-table class="mt-3 w-full text-sm">
                  <thead><tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <th class="py-1.5 pr-3">Absent dormer</th><th class="py-1.5 pr-3">Grade</th><th class="py-1.5">Remarks</th>
                  </tr></thead>
                  <tbody class="divide-y divide-slate-100">
                    <tr v-for="(l, i) in f.record.lines.filter(x => !x.present)" :key="i">
                      <td class="py-2 pr-3 text-slate-900">{{ l.name }}</td>
                      <td class="py-2 pr-3 text-slate-500">{{ l.grade }}</td>
                      <td class="py-2 text-slate-700">{{ l.remarks }}</td>
                    </tr>
                  </tbody>
                </table></div>
                <button type="button" class="mt-3 text-xs font-medium text-indigo-600 hover:underline" @click="showPresent = !showPresent">
                  {{ showPresent ? 'Hide' : 'Show' }} the dormers marked present
                </button>
                <p v-if="showPresent" class="mt-2 text-xs leading-relaxed text-slate-600">
                  {{ f.record.lines.filter(x => x.present).map(x => x.name).join(' · ') }}
                </p>
              </div>

              <div v-if="f.record.remarks">
                <p class="text-xs text-slate-500">Remarks</p>
                <p class="mt-0.5 whitespace-pre-line text-sm text-slate-800">{{ f.record.remarks }}</p>
              </div>

              <div v-if="f.record.photos.length" class="flex flex-wrap gap-3">
                <button v-for="(u, i) in f.record.photos" :key="i" type="button"
                        class="h-24 w-24 overflow-hidden rounded-lg ring-1 ring-slate-200 transition hover:ring-indigo-400" @click="lightbox = u">
                  <img :src="u" :alt="`${f.label} photo ${i + 1}`" class="h-full w-full object-cover" loading="lazy" />
                </button>
              </div>
            </div>
          </section>

          <section v-if="addenda.length" class="app-card p-5">
            <h3 class="font-heading text-sm font-semibold text-slate-900">Addenda</h3>
            <ul class="mt-3 space-y-3">
              <li v-for="a in addenda" :key="a.id" class="rounded-lg bg-purple-50/60 px-3 py-2.5 text-sm text-slate-800">
                <p class="whitespace-pre-line">{{ a.note }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ a.user_name }} · {{ fmtDateTime(a.created_at) }}</p>
              </li>
            </ul>
          </section>
        </div>

        <!-- Review + history -->
        <div class="space-y-6">
          <section class="app-card overflow-hidden" data-help="nm-review">
            <div class="h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" />
            <div class="p-5">
              <h2 class="font-heading text-base font-semibold text-slate-900">SSD Chief review</h2>

              <template v-if="confirmed">
                <p class="mt-3 flex items-center gap-2 text-sm text-slate-800"><CheckBadgeIcon class="h-5 w-5 text-success-600" /> Checked by <strong>{{ review.confirmed_by }}</strong></p>
                <p class="mt-1 text-xs text-slate-500">{{ fmtDateTime(review.confirmed_at) }}<template v-if="!review.pin_verified"> · no PIN used</template></p>
                <p v-if="review.remarks" class="mt-3 whitespace-pre-line rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ review.remarks }}</p>
                <p class="mt-3 text-xs text-slate-400">The night is locked. Use Add Addendum for any later note.</p>
              </template>

              <form v-else-if="can.confirm" class="mt-3 space-y-4" @submit.prevent="confirmNight">
                <div v-if="summary.missing.length" class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                  <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" /> Not submitted: {{ summary.missing.join(', ') }}. You can still confirm and note it below.
                </div>
                <div>
                  <label class="app-label">Remarks <span class="font-normal text-slate-400">(optional)</span></label>
                  <textarea v-model="act.remarks" rows="3" maxlength="2000" class="app-input" placeholder="Remarks: " />
                </div>
                <div v-if="hasPin">
                  <label class="app-label flex items-center gap-1.5"><FingerPrintIcon class="h-3.5 w-3.5" /> Signature PIN</label>
                  <input v-model="act.pin" type="password" inputmode="numeric" maxlength="6" autocomplete="off" placeholder="••••••" class="app-input tracking-[0.4em]" />
                </div>
                <p v-else class="flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">
                  <ShieldCheckIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
                  You have no signature PIN. You can still confirm, but the record will show that no PIN was used.
                </p>
                <p v-if="act.errors.pin || act.errors.status" class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600">{{ act.errors.pin || act.errors.status }}</p>
                <AppButton type="submit" block size="lg" variant="success" :loading="act.processing"><CheckIcon class="h-4 w-4" /> Confirm night</AppButton>
              </form>

              <p v-else class="mt-3 text-sm text-slate-500">
                {{ can.confirmBlockedReason || 'Waiting for the SSD Chief to review this night.' }}
              </p>
            </div>
          </section>

          <section v-if="events.length" class="app-card p-5">
            <div class="flex items-center justify-between">
              <h3 class="font-heading text-sm font-semibold text-slate-900">History</h3>
              <button type="button" class="text-xs font-medium text-indigo-600 hover:underline" @click="showHistory = !showHistory">{{ showHistory ? 'Show less' : 'Show all' }}</button>
            </div>
            <ol class="mt-4 space-y-4 border-l border-slate-200 pl-4">
              <li v-for="e in shownEvents" :key="e.id" class="relative">
                <span class="absolute -left-[21px] top-1.5 h-2.5 w-2.5 rounded-full bg-white ring-2 ring-indigo-400" />
                <div class="flex flex-wrap items-center gap-2">
                  <AppBadge :color="EVENT_TONE[e.action] || 'slate'">{{ EVENT_LABEL[e.action] || e.action }}</AppBadge>
                  <span class="text-xs text-slate-500">{{ e.user_name || 'System' }}</span>
                </div>
                <p class="mt-0.5 text-[11px] text-slate-400">{{ fmtDateTime(e.created_at) }}</p>
                <p v-if="e.note && e.action !== 'addendum'" class="mt-0.5 text-xs text-slate-500">{{ e.note }}</p>
              </li>
            </ol>
          </section>
        </div>
      </div>
    </div>

    <AppModal :show="showAddendum" title="Add an addendum" subtitle="The records stay as filed. This note is added to the night." size="lg" @close="showAddendum = false">
      <label class="app-label">Note</label>
      <textarea v-model="addendum.note" rows="4" maxlength="1000" class="app-input" placeholder="Correction or additional information" />
      <p v-if="addendum.errors.note" class="mt-1 text-xs text-red-500">{{ addendum.errors.note }}</p>
      <template #footer>
        <AppButton variant="secondary" @click="showAddendum = false">Cancel</AppButton>
        <AppButton :loading="addendum.processing" @click="saveAddendum">Add addendum</AppButton>
      </template>
    </AppModal>

    <AppModal :show="!!lightbox" title="Photo proof" size="3xl" @close="lightbox = null">
      <img v-if="lightbox" :src="lightbox" alt="Photo proof" class="mx-auto max-h-[70vh] rounded-lg" />
    </AppModal>
  </AdminLayout>
</template>
