<script setup>
import { computed, reactive, ref } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import StatusStepper from './../components/StatusStepper.vue'
import DocTable from './../components/DocTable.vue'
import AttendanceChart from './../components/AttendanceChart.vue'
import NarrativeSection from './../components/NarrativeSection.vue'
import PerformanceFormSection from './../components/PerformanceFormSection.vue'
import CharacterGrid from './../components/CharacterGrid.vue'
import AdjustmentsPanel from './../components/AdjustmentsPanel.vue'
import { AdjustmentsHorizontalIcon, ArrowLeftIcon, ArrowDownTrayIcon, ChevronDownIcon, ExclamationTriangleIcon, InformationCircleIcon } from '@heroicons/vue/24/outline'
import { confirmAction } from '@/Composables/useConfirm.js'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { CheckCircleIcon, ClockIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  packet: Object, viewModel: Object, blocked: String, abilities: Object, docOrder: Array, docTitles: Object, tables: Object,
  adjustmentsPanel: { type: Object, default: null },
  signing: { type: Object, default: () => ({ roster: [], teachers: [], my_roles: [], pending: [], pending_teachers: [], has_pin: false, signature_uri: null }) },
})

const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'

const GROUPS = [
  { key: 'overview', label: 'Overview', docs: ['class_profile'] },
  { key: 'attendance', label: 'Attendance', docs: ['attendance_graph', 'attendance_infraction', 'attendance_summary', 'unexcused_summary'] },
  { key: 'academics', label: 'Academics', docs: ['grading_sheet', 'directors_list', 'low_grade_summary', 'low_grade_report', 'academic_performance_form', 'smct_gwa_summary'] },
  { key: 'conduct', label: 'Conduct', docs: ['anecdotal_report', 'academic_behavior_summary', 'character_rating'] },
]
const groups = computed(() => GROUPS.map((g) => ({ ...g, docs: g.docs.filter((d) => props.docOrder.includes(d)) })).filter((g) => g.docs.length))
const tab = ref(props.docOrder[0] || null)
const activeGroup = computed(() => groups.value.find((g) => g.docs.includes(tab.value)) ?? groups.value[0])
const exportOpen = ref(false)
const meta = computed(() => props.viewModel?.meta)
const doc = computed(() => (tab.value ? props.viewModel.documents[tab.value] : null))
const tabTables = computed(() => (tab.value ? props.tables?.[tab.value] ?? [] : []))
const frozen = computed(() => props.packet.status !== 'draft')
const busy = ref(false)
const adjustmentCount = computed(() => Object.values(props.viewModel?.adjustments ?? {}).reduce((n, list) => n + list.length, 0))
const panelRef = ref(null)
// Which Adjustments sub-tab fixes the data a document is built from. Grade documents follow the Class Record module.
const ADJUST_TARGET = {
  class_profile: ['profile', 'Scholar category (attendance rows follow the attendance counts)'],
  attendance_graph: ['attendance', 'Attendance counts'],
  attendance_infraction: ['reasons', 'Underlying reasons (counts follow the attendance counts)'],
  attendance_summary: ['attendance', 'Attendance counts'],
  unexcused_summary: ['attendance', 'Attendance counts'],
  directors_list: ['profile', "Scholar category (the attendance cap follows the attendance counts)"],
  academic_behavior_summary: ['cases', 'Discipline cases'],
}
const GRADE_DOCS = ['grading_sheet', 'low_grade_summary', 'low_grade_report', 'smct_gwa_summary', 'academic_performance_form']
const FORM_TAB = 'academic_performance_form'
const canOverride = computed(() => !!props.abilities.override)
const adjustTarget = computed(() => (canOverride.value ? ADJUST_TARGET[tab.value] ?? null : null))

const missing = ref([])
const reasonFor = ref(null)      // 'unlock' | 'return' | 'retract'
const reason = ref('')
const reasonError = ref('')

// ── Signing: Submit, Check, Lock and the sign-offs all need the signer's PIN and signature image ──
const pinModal = reactive({ show: false, loading: false, error: '', action: null })
const setupMissing = ref(false)
const acknowledge = ref(false)
const lockPanel = ref(false)
const checkPanel = ref(false)
const overrideReason = ref('')
const checkReason = ref('')
const PIN_ROUTES = { submit: 'scm.packets.submit', check: 'scm.packets.check', lock: 'scm.packets.lock', sign: 'scm.packets.sign' }
const PIN_LABELS = { submit: 'Sign and submit', check: 'Sign and mark checked', lock: 'Sign and lock', sign: 'Sign packet' }
const roleLabel = (r) => r.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())

function startSign(action) {
  setupMissing.value = !props.signing.has_pin || !props.signing.signature_uri
  if (setupMissing.value) return
  pinModal.action = action; pinModal.error = ''; pinModal.show = true
}
function lockClick() {
  if (props.signing.pending.length) { lockPanel.value = true; return }
  startSign('lock')
}
function checkClick() {
  if (props.signing.pending_teachers?.length) { checkPanel.value = true; return }
  startSign('check')
}
async function confirmPin(pin) {
  pinModal.loading = true; pinModal.error = ''
  try {
    const body = { pin }
    if (pinModal.action === 'submit') body.acknowledge_incomplete = acknowledge.value
    if (pinModal.action === 'lock' && overrideReason.value.trim()) body.override_reason = overrideReason.value.trim()
    if (pinModal.action === 'check' && checkReason.value.trim()) body.override_reason = checkReason.value.trim()
    await axios.post(route(PIN_ROUTES[pinModal.action], props.packet.id), body)
    pinModal.show = false; lockPanel.value = false; checkPanel.value = false; overrideReason.value = ''; checkReason.value = ''; acknowledge.value = false; missing.value = []
    router.reload({ preserveScroll: true })
  } catch (e) {
    const d = e.response?.data
    if (e.response?.status === 422 && d?.missing) { pinModal.show = false; missing.value = d.missing }
    else if (e.response?.status === 422 && d?.pending) { pinModal.show = false; pinModal.action === 'check' ? (checkPanel.value = true) : (lockPanel.value = true) }
    else pinModal.error = d?.errors?.pin?.[0] || d?.message || 'Could not sign.'
  } finally { pinModal.loading = false }
}
async function sendReason() {
  reasonError.value = ''
  try {
    await axios.post(route(`scm.packets.${reasonFor.value}`, props.packet.id), { reason: reason.value })
    reasonFor.value = null; reason.value = ''
    router.reload({ preserveScroll: true })
  } catch (e) { reasonError.value = e.response?.data?.errors?.reason?.[0] || e.response?.data?.message || 'Failed.' }
}

async function releaseGrades() {
  if (!(await confirmAction({ title: 'Release grades?', text: 'Release these grades to the students and notify them and their parents by push and email?', confirmText: 'Release' }))) return
  act('release')
}
function act(name) {
  busy.value = true
  router.post(route(`scm.packets.${name}`, props.packet.id), {}, { preserveScroll: true, onFinish: () => (busy.value = false) })
}
const when = (d) => (d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')
</script>

<template>
  <Head :title="`SCM — ${meta?.section ?? 'Packet'}`" />
  <AdminLayout title="SCM Documents">
    <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="sex" /></div>
    <div class="mx-auto max-w-7xl space-y-5 p-4 sm:p-6">
      <Link :href="route('scm.index', { school_year_id: packet.school_year_id, quarter: packet.quarter })" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-800">
        <ArrowLeftIcon class="h-4 w-4" /> Command Center
      </Link>

      <div v-if="blocked" class="rounded-xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-900">
        <div class="font-medium">This packet cannot be built yet</div>
        <p class="mt-1">{{ blocked }}</p>
        <Link v-if="abilities.settings" :href="route('scm.settings.index')" class="mt-2 inline-block text-indigo-700 underline">Open SCM Settings</Link>
      </div>

      <template v-else>
        <div class="rounded-xl border border-slate-200 bg-white">
          <div class="flex flex-wrap items-start justify-between gap-4 px-5 py-4">
            <div>
              <h1 class="font-heading text-xl sm:text-2xl font-semibold tracking-tight text-slate-900">Grade {{ meta.level }} – {{ meta.section }}</h1>
              <p class="mt-0.5 text-sm text-slate-500">{{ meta.quarter_label }} · S.Y. {{ meta.school_year }} · Adviser: {{ meta.adviser || '—' }}</p>
            </div>
            <StatusStepper :status="packet.status" />
          </div>
          <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-3">
            <p class="inline-flex items-center gap-2 text-sm text-slate-600">
              <span class="h-2 w-2 rounded-full" :class="frozen ? 'bg-slate-400' : 'bg-emerald-500'" />
              <template v-if="packet.released_at">Frozen snapshot · <span class="font-medium text-emerald-700">grades released to students {{ when(packet.released_at) }}</span></template>
              <template v-else-if="frozen">Frozen snapshot · submitted {{ when(packet.submitted_at) }}</template>
              <template v-else>Live data — refreshes each time you open this page. Submitting freezes it.</template>
            </p>
            <div class="flex flex-wrap items-center gap-2">
              <button v-if="abilities.return" :class="ghost" @click="reasonFor = 'return'">Return to adviser</button>
              <button v-if="abilities.retract" :class="ghost" @click="reasonFor = 'retract'">Retract release</button>
              <button v-if="abilities.unlock" :class="ghost" @click="reasonFor = 'unlock'">Unlock</button>
              <div class="relative">
                <button :class="[ghost, 'inline-flex items-center gap-1.5']" @click="exportOpen = !exportOpen">
                  <ArrowDownTrayIcon class="h-4 w-4" /> Export <ChevronDownIcon class="h-3.5 w-3.5" />
                </button>
                <template v-if="exportOpen">
                  <div class="fixed inset-0 z-10" @click="exportOpen = false" />
                  <div class="absolute right-0 z-20 mt-1 w-56 overflow-hidden rounded-lg border border-slate-200 bg-white py-1 text-sm shadow-lg">
                    <a :href="route('scm.packets.pdf', packet.id)" target="_blank" class="block px-3 py-2 text-slate-700 hover:bg-slate-50" @click="exportOpen = false">Print packet (PDF)</a>
                    <a v-if="tab" :href="tab === FORM_TAB ? route('scm.packets.forms.pdf', packet.id) : route('scm.packets.pdf', [packet.id, tab])" target="_blank" class="block px-3 py-2 text-slate-700 hover:bg-slate-50" @click="exportOpen = false">Print this document</a>
                    <a :href="route('scm.packets.xlsx', packet.id)" class="block px-3 py-2 text-slate-700 hover:bg-slate-50" @click="exportOpen = false">Download Excel</a>
                  </div>
                </template>
              </div>
              <button v-if="abilities.submit" :class="primary" :disabled="busy" @click="acknowledge = false; startSign('submit')">Sign and submit</button>
              <button v-if="abilities.check" :class="primary" :disabled="busy" @click="checkClick">Sign and mark checked</button>
              <button v-if="abilities.signoff" :class="primary" :disabled="busy" @click="startSign('sign')">Sign as {{ signing.my_roles.map(roleLabel).join(' + ') }}</button>
              <button v-if="abilities.lock" :class="primary" :disabled="busy" @click="lockClick">Sign and lock</button>
              <button v-if="abilities.release" :class="primary" :disabled="busy" @click="releaseGrades">Release grades to students</button>
            </div>
          </div>
        </div>

        <div v-if="missing.length" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <div class="flex items-center gap-2 font-medium"><ExclamationTriangleIcon class="h-4 w-4" /> {{ missing.length }} item(s) are still missing</div>
          <ul class="mt-1 list-disc pl-5"><li v-for="m in missing.slice(0, 8)" :key="m">{{ m }}</li><li v-if="missing.length > 8">…and {{ missing.length - 8 }} more</li></ul>
          <div class="mt-3 flex gap-2">
            <button :class="ghost" @click="missing = []">Keep editing</button>
            <button :class="primary" @click="acknowledge = true; startSign('submit')">Submit anyway</button>
          </div>
        </div>
        <div v-if="reasonFor" class="rounded-xl ring-1 ring-slate-200/70 bg-white p-4 shadow-sm">
          <label class="text-sm font-medium text-slate-700">Reason ({{ reasonFor === 'return' ? 'sent to the adviser' : 'recorded in the audit log' }})</label>
          <textarea v-model="reason" rows="2" maxlength="500" class="app-input mt-1" />
          <p v-if="reasonError" class="mt-1 text-sm text-red-600">{{ reasonError }}</p>
          <div class="mt-2 flex gap-2"><button :class="ghost" @click="reasonFor = null">Cancel</button><button :class="primary" :disabled="!reason.trim()" @click="sendReason">Confirm</button></div>
        </div>

        <div v-if="setupMissing" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <span>Signing this packet needs your <strong>signature PIN</strong> and <strong>signature image</strong>. {{ !signing.has_pin ? 'You have not set a PIN yet.' : 'You have not added a signature image yet.' }}</span>
          <Link :href="route('profile.edit')" class="font-medium text-indigo-700 underline">Open Profile → Digital Signature</Link>
        </div>
        <div v-if="checkPanel" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <div class="flex items-center gap-2 font-medium"><ExclamationTriangleIcon class="h-4 w-4" /> {{ signing.pending_teachers.length }} subject teacher signature(s) are still missing on the Summary of Grading Sheet</div>
          <ul class="mt-1 list-disc pl-5"><li v-for="t in signing.pending_teachers" :key="t">{{ t }}</li></ul>
          <label class="mt-3 block text-sm font-medium">Check anyway — reason (recorded in the audit log)</label>
          <textarea v-model="checkReason" rows="2" maxlength="500" class="app-input mt-1" placeholder="e.g. Teacher is on leave; the grades were verified with the class record" />
          <div class="mt-2 flex gap-2"><button :class="ghost" @click="checkPanel = false">Wait for the teachers</button><button :class="primary" :disabled="!checkReason.trim()" @click="startSign('check')">Check anyway</button></div>
        </div>
        <div v-if="lockPanel" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <div class="flex items-center gap-2 font-medium"><ExclamationTriangleIcon class="h-4 w-4" /> {{ signing.pending.length }} sign-off(s) are still missing</div>
          <ul class="mt-1 list-disc pl-5"><li v-for="t in signing.pending" :key="t">{{ t }}</li></ul>
          <label class="mt-3 block text-sm font-medium">Lock anyway — reason (recorded in the audit log)</label>
          <textarea v-model="overrideReason" rows="2" maxlength="500" class="app-input mt-1" placeholder="e.g. Registrar is on leave; grades must be released today" />
          <div class="mt-2 flex gap-2"><button :class="ghost" @click="lockPanel = false">Wait for the signatures</button><button :class="primary" :disabled="!overrideReason.trim()" @click="startSign('lock')">Lock anyway</button></div>
        </div>

        <div v-if="signing.teachers?.length" class="rounded-xl border border-slate-200 bg-white">
          <div class="flex items-center justify-between px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-800">Subject teachers — Summary of Grading Sheet</h2>
            <span class="text-xs text-slate-500">{{ signing.teachers.filter((t) => t.signed).length }} of {{ signing.teachers.length }} signed</span>
          </div>
          <p class="px-5 pb-3 text-xs text-slate-500">A teacher's one signature also prints on the Reports on Low Grade for their subjects.</p>
          <ul class="divide-y divide-slate-100 border-t border-slate-100">
            <li v-for="(t, i) in signing.teachers" :key="t.user_id ?? `none-${i}`" class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5 text-sm">
              <div>
                <div class="font-medium text-slate-800">{{ t.name }}</div>
                <div class="text-xs text-slate-500">{{ t.subjects.join(', ') }}</div>
              </div>
              <span v-if="t.signed" class="inline-flex items-center gap-1 text-xs font-medium text-emerald-700"><CheckCircleIcon class="h-4 w-4" /> Signed {{ when(t.signed_at) }}</span>
              <span v-else-if="!t.user_id" class="inline-flex items-center gap-1 text-xs font-medium text-amber-700"><PencilSquareIcon class="h-4 w-4" /> No teacher on the class record — fix it, or check with a reason</span>
              <span v-else class="inline-flex items-center gap-1 text-xs text-slate-500"><ClockIcon class="h-4 w-4" /> Waiting</span>
            </li>
          </ul>
        </div>

        <div v-if="signing.roster.length" class="rounded-xl border border-slate-200 bg-white">
          <div class="flex items-center justify-between px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-800">Signatures</h2>
            <span class="text-xs text-slate-500">{{ signing.roster.filter((r) => r.signed).length }} of {{ signing.roster.length }} sign-offs{{ signing.cycle > 1 ? ` · round ${signing.cycle}` : '' }}</span>
          </div>
          <ul class="divide-y divide-slate-100 border-t border-slate-100">
            <li v-for="r in signing.roster" :key="r.role_key" class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5 text-sm">
              <div>
                <div class="font-medium text-slate-800">{{ r.title }}</div>
                <div class="text-xs text-slate-500">{{ r.signed ? r.signed_by : r.name }}</div>
              </div>
              <span v-if="r.signed" class="inline-flex items-center gap-1 text-xs font-medium text-emerald-700"><CheckCircleIcon class="h-4 w-4" /> Signed {{ when(r.signed_at) }}</span>
              <span v-else-if="!r.user_id" class="inline-flex items-center gap-1 text-xs font-medium text-amber-700"><PencilSquareIcon class="h-4 w-4" /> Cannot sign yet — no account linked</span>
              <span v-else class="inline-flex items-center gap-1 text-xs text-slate-500"><ClockIcon class="h-4 w-4" /> Waiting</span>
            </li>
          </ul>
        </div>

        <AdjustmentsPanel
          v-if="abilities.override || adjustmentCount"
          ref="panelRef"
          :packet-id="packet.id"
          :panel="adjustmentsPanel"
          :adjustments="viewModel.adjustments || {}"
          :editable="abilities.override"
        />

        <div class="space-y-3">
          <div class="inline-flex rounded-lg bg-slate-100 p-1 text-sm font-medium">
            <button v-for="g in groups" :key="g.key" class="rounded-md px-3.5 py-1.5 transition-colors"
              :class="activeGroup.key === g.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'"
              @click="tab = g.docs[0]">{{ g.label }}</button>
          </div>
          <nav class="flex gap-1 overflow-x-auto border-b border-slate-200">
            <button v-for="k in activeGroup.docs" :key="k" class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium transition-colors"
              :class="tab === k ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800'"
              @click="tab = k">{{ docTitles[k] }}</button>
          </nav>
        </div>

        <div v-if="adjustTarget" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-100 bg-indigo-50 px-4 py-2 text-sm text-indigo-900">
          <span class="inline-flex items-center gap-2"><AdjustmentsHorizontalIcon class="h-4 w-4" /> Data for this document can be adjusted: {{ adjustTarget[1] }}.</span>
          <button :class="ghost" @click="panelRef?.focus(adjustTarget[0])">Adjust data</button>
        </div>
        <div v-else-if="GRADE_DOCS.includes(tab)" class="inline-flex items-center gap-2 rounded-lg bg-slate-50 px-4 py-2 text-sm text-slate-600">
          <InformationCircleIcon class="h-4 w-4 text-slate-400" /> Grades come from the Class Record module and cannot be adjusted here.
        </div>

        <AttendanceChart v-if="tab === 'attendance_graph'" :months="doc.months" :series="doc.series" />
        <DocTable v-if="!['attendance_graph', 'character_rating', FORM_TAB].includes(tab)" :tables="tabTables" />
        <PerformanceFormSection v-if="tab === FORM_TAB" :key="packet.id" :doc="doc" :packet-id="packet.id" :editable="abilities.edit" />

        <NarrativeSection v-if="['low_grade_report', 'smct_gwa_summary', 'anecdotal_report'].includes(tab)"
          :tab="tab" :doc="doc" :packet-id="packet.id" :editable="abilities.edit"
          :narratives="viewModel.narratives" :context="viewModel.context" />
        <CharacterGrid v-if="tab === 'character_rating'" :key="packet.id" :packet-id="packet.id" :doc="doc" :editable="abilities.edit" :overridable="abilities.override" />
      </template>
    </div>

    <DigitalSignaturePin
      :show="pinModal.show"
      :has-pin="signing.has_pin"
      :loading="pinModal.loading"
      :server-error="pinModal.error"
      :signature-uri="signing.signature_uri"
      :confirm-label="PIN_LABELS[pinModal.action] || 'Sign'"
      @confirm="confirmPin"
      @cancel="pinModal.show = false"
    />
  </AdminLayout>
</template>
