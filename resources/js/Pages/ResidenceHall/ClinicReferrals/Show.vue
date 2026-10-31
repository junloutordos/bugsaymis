<script setup>
import { ref, computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import ReferralStatus from './components/ReferralStatus.vue'
import {
  PrinterIcon, PencilSquareIcon, ChatBubbleLeftEllipsisIcon, CheckIcon, ClockIcon, ShieldCheckIcon,
  FingerPrintIcon, PaperAirplaneIcon, ClipboardDocumentCheckIcon, CheckBadgeIcon, ExclamationTriangleIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  referral: Object,
  events:   Array,
  nurses:   Array,
  hasPin:   Boolean,
  can:      Object,
})

const r = computed(() => props.referral)

const fmtDateTime = (d) => d
  ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' })
  : null

// ── Timeline ───────────────────────────────────────────────────────────────
const steps = computed(() => [
  {
    key: 'filed', title: 'Filed', done: true, icon: PaperAirplaneIcon,
    who: r.value.submitted_by_name, at: r.value.referred_at,
    note: `Referred by ${r.value.referred_by_name}`,
  },
  {
    key: 'ack', title: 'Acknowledged', done: !!r.value.acknowledged_at, icon: ClipboardDocumentCheckIcon,
    who: r.value.acknowledged_by_name, at: r.value.acknowledged_at,
    note: r.value.acknowledged_at ? r.value.acknowledgment_remarks : `Waiting for ${r.value.nurse_name}`,
    pin: r.value.acknowledged_at ? r.value.acknowledged_pin_verified : null,
  },
  {
    key: 'concur', title: 'Concurred', done: !!r.value.concurred_at, icon: CheckBadgeIcon,
    who: r.value.concurred_by_name, at: r.value.concurred_at,
    note: r.value.concurred_at ? r.value.concurrence_remarks : (r.value.acknowledged_at ? 'Waiting for the SSD Chief' : 'After acknowledgment'),
    pin: r.value.concurred_at ? r.value.concurred_pin_verified : null,
  },
])
const currentIdx = computed(() => steps.value.findIndex(s => !s.done))

// ── Acknowledge / concur ───────────────────────────────────────────────────
const actionKind = computed(() => props.can.acknowledge ? 'acknowledge' : props.can.concur ? 'concur' : null)
const act = useForm({ remarks: '', pin: '' })

function submitAction() {
  if (props.hasPin && !/^\d{6}$/.test(act.pin)) { act.setError('pin', 'Enter your 6-digit signature PIN.'); return }
  act.clearErrors()
  act.transform(d => ({ ...d, pin: props.hasPin ? d.pin : null }))
    .post(route(`rh.clinic-referrals.${actionKind.value}`, r.value.id), {
      preserveScroll: true,
      onSuccess: () => act.reset(),
      onError: () => { act.pin = '' },
    })
}

// ── Edit / addendum ────────────────────────────────────────────────────────
const showEdit = ref(false)
const edit = useForm({ referred_at: '', complaints: '', intervention: '', remarks: '', referred_to_user_id: '' })
function openEdit() {
  Object.assign(edit, {
    referred_at: r.value.referred_at_input, complaints: r.value.complaints, intervention: r.value.intervention,
    remarks: r.value.remarks || '', referred_to_user_id: r.value.referred_to_user_id,
  })
  edit.clearErrors()
  showEdit.value = true
}
const saveEdit = () => edit.put(route('rh.clinic-referrals.update', r.value.id), { preserveScroll: true, onSuccess: () => { showEdit.value = false } })

const showAddendum = ref(false)
const addendum = useForm({ note: '' })
const saveAddendum = () => addendum.post(route('rh.clinic-referrals.addendum', r.value.id), {
  preserveScroll: true, onSuccess: () => { showAddendum.value = false; addendum.reset() },
})

// ── Photos ─────────────────────────────────────────────────────────────────
const lightbox = ref(null)

// ── History ────────────────────────────────────────────────────────────────
const EVENT_LABEL = {
  submitted: 'Filed', edited: 'Edited', addendum: 'Addendum', acknowledged: 'Acknowledged', concurred: 'Concurred',
  viewed: 'Opened', reminded: 'Reminder sent', escalated: 'Escalated', exported: 'Printed or exported',
}
const EVENT_TONE = {
  submitted: 'indigo', edited: 'amber', addendum: 'purple', acknowledged: 'blue', concurred: 'green',
  viewed: 'slate', reminded: 'slate', escalated: 'red', exported: 'slate',
}
const showHistory = ref(false)
const addenda = computed(() => props.events.filter(e => e.action === 'addendum'))
</script>

<template>
  <Head :title="`Referral ${r.reference_no}`" />
  <AdminLayout title="Residence Hall">
    <div class="mx-auto max-w-6xl space-y-6">

      <AppPageHeader :title="r.student_name"
        :subtitle="`${r.reference_no} · ${r.grade_section || 'Grade and section not set'}${r.hall ? ' · ' + r.hall : ''}`"
        :breadcrumb="[{ label: 'Clinic Referrals', href: route('rh.clinic-referrals.index') }, { label: r.reference_no }]">
        <template #actions>
          <ReferralStatus :status="r.status" />
          <AppButton v-if="can.addendum" variant="secondary" data-help="crf-addendum" @click="showAddendum = true">
            <ChatBubbleLeftEllipsisIcon class="w-4 h-4" /> Add Addendum
          </AppButton>
          <AppButton v-if="can.edit" variant="secondary" @click="openEdit"><PencilSquareIcon class="w-4 h-4" /> Edit</AppButton>
          <AppButton v-if="can.export" as="a" variant="secondary" data-help="crf-print" target="_blank"
                     :href="route('rh.clinic-referrals.pdf', r.id)"><PrinterIcon class="w-4 h-4" /> Print</AppButton>
        </template>
      </AppPageHeader>

      <!-- Progress -->
      <ol class="app-card grid grid-cols-1 divide-y divide-slate-100 sm:grid-cols-3 sm:divide-x sm:divide-y-0" data-help="crf-timeline">
        <li v-for="(s, i) in steps" :key="s.key" class="relative flex gap-3 p-5">
          <span :class="['flex h-10 w-10 shrink-0 items-center justify-center rounded-full ring-1 transition',
                         s.done ? 'bg-success-50 text-success-600 ring-success-200'
                                : i === currentIdx ? 'bg-warning-50 text-warning-600 ring-warning-200'
                                : 'bg-slate-50 text-slate-300 ring-slate-200']">
            <CheckIcon v-if="s.done" class="h-5 w-5" />
            <ClockIcon v-else-if="i === currentIdx" class="h-5 w-5" />
            <component :is="s.icon" v-else class="h-5 w-5" />
          </span>
          <div class="min-w-0">
            <p :class="['text-[11px] font-semibold uppercase tracking-wider', s.done ? 'text-success-700' : i === currentIdx ? 'text-warning-700' : 'text-slate-400']">{{ s.title }}</p>
            <p v-if="s.done" class="mt-0.5 truncate text-sm font-semibold text-slate-900">{{ s.who }}</p>
            <p v-if="s.done" class="text-xs text-slate-500">{{ fmtDateTime(s.at) }}</p>
            <p v-if="s.note" :class="['mt-1 text-xs', s.done ? 'text-slate-600' : 'italic text-slate-400']">{{ s.note }}</p>
            <p v-if="s.pin === false" class="mt-1 flex items-center gap-1 text-[11px] text-slate-400"><ExclamationTriangleIcon class="h-3.5 w-3.5" />No signature PIN used</p>
            <p v-else-if="s.pin" class="mt-1 flex items-center gap-1 text-[11px] text-success-700"><FingerPrintIcon class="h-3.5 w-3.5" />Signature PIN verified</p>
          </div>
        </li>
      </ol>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">

        <!-- Record -->
        <div class="space-y-6 lg:col-span-2">
          <section class="app-card p-5 sm:p-6" data-help="crf-details">
            <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
              <div><dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Date and time</dt>
                <dd class="mt-1 text-sm text-slate-900">{{ fmtDateTime(r.referred_at) }}</dd></div>
              <div><dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Residence hall</dt>
                <dd class="mt-1 text-sm text-slate-900">{{ r.hall === 'GRH' ? 'Girls Residence Hall' : r.hall === 'BRH' ? 'Boys Residence Hall' : '—' }}</dd></div>
              <div><dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Referred by</dt>
                <dd class="mt-1 text-sm text-slate-900">{{ r.referred_by_name }}</dd></div>
              <div><dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Referred to Clinic Nurse</dt>
                <dd class="mt-1 text-sm text-slate-900">{{ r.nurse_name }}</dd></div>
            </dl>

            <div class="mt-6 space-y-5 border-t border-slate-100 pt-6">
              <div>
                <h3 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Complaints / symptoms</h3>
                <p class="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-slate-800">{{ r.complaints }}</p>
              </div>
              <div>
                <h3 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Medication given / intervention done</h3>
                <p class="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-slate-800">{{ r.intervention }}</p>
              </div>
              <div v-if="r.remarks">
                <h3 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Remarks</h3>
                <p class="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-slate-800">{{ r.remarks }}</p>
              </div>
              <div v-if="r.photos.length">
                <h3 class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Photos</h3>
                <div class="mt-2 flex flex-wrap gap-3">
                  <button v-for="(src, i) in r.photos" :key="i" type="button"
                          class="h-28 w-28 overflow-hidden rounded-xl ring-1 ring-slate-200 transition hover:ring-indigo-400" @click="lightbox = src">
                    <img :src="src" alt="Attached photo" loading="lazy" class="h-full w-full object-cover" />
                  </button>
                </div>
              </div>
            </div>
          </section>

          <!-- Addenda -->
          <section v-if="addenda.length" class="app-card p-5 sm:p-6">
            <h3 class="font-heading text-sm font-semibold text-slate-900">Addenda</h3>
            <p class="text-xs text-slate-500">Corrections and notes added after filing. The original text above is unchanged.</p>
            <ul class="mt-4 space-y-3">
              <li v-for="a in addenda" :key="a.id" class="rounded-lg bg-purple-50/50 px-4 py-3 ring-1 ring-purple-100">
                <p class="whitespace-pre-line text-sm text-slate-800">{{ a.note }}</p>
                <p class="mt-1.5 text-xs text-slate-500">{{ a.user_name }} · {{ fmtDateTime(a.created_at) }}</p>
              </li>
            </ul>
          </section>
        </div>

        <!-- Action + history -->
        <div class="space-y-6">
          <section v-if="actionKind" class="app-card overflow-hidden" data-help="crf-action">
            <div class="h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" />
            <form class="space-y-4 p-5" @submit.prevent="submitAction">
              <div>
                <h2 class="font-heading text-base font-semibold text-slate-900">
                  {{ actionKind === 'acknowledge' ? 'Acknowledge this referral' : 'Concur with this referral' }}
                </h2>
                <p class="mt-1 text-xs text-slate-500">
                  {{ actionKind === 'acknowledge'
                    ? 'Your name and the time are recorded in place of the paper signature.'
                    : 'Confirms you have reviewed the referral and the nurse’s acknowledgment.' }}
                </p>
              </div>

              <div>
                <label class="app-label">{{ actionKind === 'acknowledge' ? 'Nurse’s remarks' : 'Remarks' }} <span class="font-normal text-slate-400">(optional)</span></label>
                <textarea v-model="act.remarks" rows="3" maxlength="2000" class="app-input"
                          :placeholder="actionKind === 'acknowledge' ? 'Action taken, advice given…' : 'Any notes from the SSD Chief'" />
              </div>

              <div v-if="hasPin">
                <label class="app-label flex items-center gap-1.5"><FingerPrintIcon class="h-3.5 w-3.5" /> Signature PIN</label>
                <input v-model="act.pin" type="password" inputmode="numeric" maxlength="6" autocomplete="off" placeholder="••••••"
                       class="app-input tracking-[0.4em]" />
              </div>
              <p v-else class="flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">
                <ShieldCheckIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
                You have no signature PIN. You can still confirm, but the record will show that no PIN was used. Set one under Profile, Digital Signature.
              </p>

              <p v-if="act.errors.pin || act.errors.status" class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600">{{ act.errors.pin || act.errors.status }}</p>

              <AppButton type="submit" block size="lg" :loading="act.processing" :variant="actionKind === 'concur' ? 'success' : 'primary'">
                <CheckIcon class="h-4 w-4" /> {{ actionKind === 'acknowledge' ? 'Acknowledge' : 'Concur' }}
              </AppButton>
            </form>
          </section>

          <section class="app-card p-5">
            <div class="flex items-center justify-between">
              <h3 class="font-heading text-sm font-semibold text-slate-900">History</h3>
              <button type="button" class="text-xs font-medium text-indigo-600 hover:underline" @click="showHistory = !showHistory">
                {{ showHistory ? 'Show less' : 'Show all' }}
              </button>
            </div>
            <ol class="mt-4 space-y-4 border-l border-slate-200 pl-4">
              <li v-for="e in (showHistory ? events : events.filter(x => !['viewed', 'reminded', 'exported'].includes(x.action)))" :key="e.id" class="relative">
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

    <!-- Edit (pending only) -->
    <AppModal :show="showEdit" title="Edit referral" subtitle="Allowed until the Clinic Nurse acknowledges it" size="xl" @close="showEdit = false">
      <div class="space-y-4">
        <div>
          <label class="app-label">Date and time</label>
          <input v-model="edit.referred_at" type="datetime-local" class="app-input" />
          <p v-if="edit.errors.referred_at" class="mt-1 text-xs text-red-500">{{ edit.errors.referred_at }}</p>
        </div>
        <div>
          <label class="app-label">Referred to Clinic Nurse</label>
          <select v-model="edit.referred_to_user_id" class="app-input">
            <option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option>
          </select>
          <p v-if="edit.errors.referred_to_user_id" class="mt-1 text-xs text-red-500">{{ edit.errors.referred_to_user_id }}</p>
        </div>
        <div>
          <label class="app-label">Complaints / symptoms</label>
          <textarea v-model="edit.complaints" rows="3" maxlength="2000" class="app-input" />
          <p v-if="edit.errors.complaints" class="mt-1 text-xs text-red-500">{{ edit.errors.complaints }}</p>
        </div>
        <div>
          <label class="app-label">Medication given / intervention done</label>
          <textarea v-model="edit.intervention" rows="2" maxlength="2000" class="app-input" />
          <p v-if="edit.errors.intervention" class="mt-1 text-xs text-red-500">{{ edit.errors.intervention }}</p>
        </div>
        <div>
          <label class="app-label">Remarks</label>
          <textarea v-model="edit.remarks" rows="2" maxlength="2000" class="app-input" />
        </div>
        <p v-if="edit.errors.status" class="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600">{{ edit.errors.status }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showEdit = false">Cancel</AppButton>
        <AppButton :loading="edit.processing" @click="saveEdit">Save changes</AppButton>
      </template>
    </AppModal>

    <!-- Addendum -->
    <AppModal :show="showAddendum" title="Add an addendum" subtitle="The original referral stays as filed. This note is added to its record."
              size="lg" @close="showAddendum = false">
      <label class="app-label">Note</label>
      <textarea v-model="addendum.note" rows="4" maxlength="1000" class="app-input" placeholder="Correction or additional information" />
      <p v-if="addendum.errors.note" class="mt-1 text-xs text-red-500">{{ addendum.errors.note }}</p>
      <template #footer>
        <AppButton variant="secondary" @click="showAddendum = false">Cancel</AppButton>
        <AppButton :loading="addendum.processing" @click="saveAddendum">Add addendum</AppButton>
      </template>
    </AppModal>

    <!-- Photo viewer -->
    <AppModal :show="!!lightbox" title="Attached photo" size="3xl" @close="lightbox = null">
      <img v-if="lightbox" :src="lightbox" alt="Attached photo" class="mx-auto max-h-[70vh] rounded-lg" />
    </AppModal>
  </AdminLayout>
</template>
