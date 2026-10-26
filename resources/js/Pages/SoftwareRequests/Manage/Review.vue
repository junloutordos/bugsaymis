<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import StatusPill from '@/Components/SoftwareRequests/StatusPill.vue'
import TriageAnalysis from '@/Components/SoftwareRequests/TriageAnalysis.vue'
import DecisionBar from '@/Components/SoftwareRequests/DecisionBar.vue'
import StatusBar from '@/Components/SoftwareRequests/StatusBar.vue'
import Timeline from '@/Components/SoftwareRequests/Timeline.vue'
import { TYPE_META, URGENCY_META, formatDate, formatSize } from '@/Components/SoftwareRequests/meta'
import { ArrowDownTrayIcon, ArrowPathIcon, DocumentIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ request: Object, decidable: Boolean, transitions: { type: Array, default: () => [] }, moduleName: String })

// ── live refresh while the AI is still working ──
let timer = null
const working = computed(() => ['pending', 'running'].includes(props.request.triage_status))
onMounted(() => {
  timer = setInterval(() => { if (working.value) router.reload({ only: ['request', 'decidable'], preserveScroll: true }) }, 5000)
})
onBeforeUnmount(() => clearInterval(timer))

// ── plan editor ──
const plan = ref(props.request.plan_md ?? '')
const savedPlan = ref(props.request.plan_md ?? '')
const planDirty = computed(() => plan.value !== savedPlan.value)
// The AI draft arrives while this page is open: adopt it unless the administrator has typed something.
watch(() => props.request.plan_md, (incoming) => {
  if (!planDirty.value) { plan.value = incoming ?? ''; savedPlan.value = incoming ?? '' }
})
const savingPlan = ref(false)
async function savePlan() {
  savingPlan.value = true
  try {
    await axios.put(route('software-requests.manage.plan', props.request.id), { plan_md: plan.value })
    savedPlan.value = plan.value
  } finally { savingPlan.value = false }
}

// ── decisions ──
const modal = ref(null) // 'approve' | 'clarify' | 'defer' | 'decline'
const note = ref('')
const busy = ref(false)
const error = ref('')
const lightbox = ref(null)

const MODAL = {
  approve: { title: 'Approve this request?', cta: 'Approve and queue', action: 'approve', noteRequired: false, label: 'Note to the requester (optional)' },
  clarify: { title: 'Ask the requester for more information', cta: 'Send question', action: 'needs_info', noteRequired: true, label: 'What do you need to know?' },
  defer:   { title: 'Defer this request', cta: 'Defer', action: 'defer', noteRequired: false, label: 'Reason (optional)' },
  decline: { title: 'Decline this request', cta: 'Decline', action: 'decline', noteRequired: true, label: 'Reason for the requester' },
}
const current = computed(() => (modal.value ? MODAL[modal.value] : null))

function open(kind, prefill = '') { modal.value = kind; note.value = prefill; error.value = '' }
function ask(question) { open('clarify', (modal.value === 'clarify' && note.value ? note.value + '\n' : '') + `- ${question}`) }

async function confirm() {
  if (current.value.noteRequired && !note.value.trim()) { error.value = 'Write a note for the requester first.'; return }
  busy.value = true
  error.value = ''
  try {
    await axios.post(route('software-requests.manage.decision', props.request.id), {
      action: current.value.action, note: note.value || null, plan_md: plan.value,
    })
    modal.value = null
    router.reload()
  } catch (e) {
    error.value = e.response?.data?.message ?? e.response?.data?.errors?.note?.[0] ?? 'The decision could not be saved. Try again.'
  } finally { busy.value = false }
}

// ── status changes on an already-decided request ──
const statusTarget = ref(null) // { status, note_required }
const statusNote = ref('')
const statusError = ref('')
const STATUS_COPY = {
  in_development: { title: 'Mark as in development', cta: 'Mark in development', label: 'Note to the requester (optional)' },
  released:       { title: 'Mark as released', cta: 'Mark released', label: 'Release note for the requester (optional)' },
  approved:       { title: 'Send back to Approved', cta: 'Send back', label: 'Why is it going back to the queue?' },
  deferred:       { title: 'Defer this request', cta: 'Defer', label: 'Reason for the requester' },
  declined:       { title: 'Decline this request', cta: 'Decline', label: 'Reason for the requester' },
  submitted:      { title: 'Reopen for review', cta: 'Reopen', label: 'Why is it being reopened?' },
}
const statusCopy = computed(() => (statusTarget.value ? STATUS_COPY[statusTarget.value.status] : null))

function openStatus(t) { statusTarget.value = t; statusNote.value = ''; statusError.value = '' }

async function confirmStatus() {
  if (statusTarget.value.note_required && !statusNote.value.trim()) { statusError.value = 'Write a note first.'; return }
  busy.value = true
  statusError.value = ''
  try {
    await axios.post(route('software-requests.manage.status', props.request.id), {
      status: statusTarget.value.status, note: statusNote.value || null,
    })
    statusTarget.value = null
    router.reload()
  } catch (e) {
    statusError.value = e.response?.data?.message ?? e.response?.data?.errors?.note?.[0] ?? 'The status could not be changed. Try again.'
  } finally { busy.value = false }
}

async function retriage() {
  if (!props.decidable) return
  await axios.post(route('software-requests.manage.retriage', props.request.id))
  router.reload({ only: ['request'] })
}

const flowcharts = computed(() => props.request.attachments.filter(a => a.kind === 'flowchart'))
const documents = computed(() => props.request.attachments.filter(a => a.kind !== 'flowchart'))
const isImage = (a) => a.mime.startsWith('image/')
</script>

<template>
  <Head :title="`Review ${request.request_no}`" />
  <AdminLayout :title="`Review ${request.request_no}`">
    <div class="mx-auto max-w-7xl space-y-6">
      <AppPageHeader
        :title="request.title"
        :subtitle="`${request.request_no} · ${TYPE_META[request.type]?.label} · ${request.reporter.name} · ${formatDate(request.created_at)}`"
        :breadcrumb="[{ label: 'Software Request Queue', href: route('software-requests.manage.queue') }, { label: request.request_no }]"
      >
        <template #actions>
          <StatusPill :status="request.status" />
          <AppButton variant="secondary" size="sm" as="a" :href="route('software-requests.manage.spec', request.id)"><ArrowDownTrayIcon class="h-4 w-4" />Spec (.md)</AppButton>
          <AppButton v-if="decidable" variant="secondary" size="sm" @click="retriage"><ArrowPathIcon class="h-4 w-4" />Re-run analysis</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="!decidable" class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600">
        This request is already <strong class="text-indigo-900">{{ request.status.replace('_', ' ') }}</strong>. Its analysis and plan are locked; use Update status below to move it along.
        <span v-if="request.agent_note"> Latest development note: {{ request.agent_note }}</span>
      </div>

      <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
        <!-- Left: what was asked -->
        <div class="space-y-4">
          <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <h2 class="font-heading text-sm font-semibold text-slate-800">What was asked</h2>
            <p class="mt-3 whitespace-pre-wrap text-sm leading-relaxed text-slate-700">{{ request.description }}</p>
            <template v-if="request.justification">
              <h3 class="mt-4 text-xs font-semibold text-slate-500">Why it is needed</h3>
              <p class="mt-1 whitespace-pre-wrap text-sm leading-relaxed text-slate-700">{{ request.justification }}</p>
            </template>
            <dl class="mt-4 grid grid-cols-2 gap-3 border-t border-slate-100 pt-4 text-sm">
              <div><dt class="text-xs text-slate-500">Urgency</dt><dd class="text-slate-800">{{ URGENCY_META[request.urgency]?.label }}</dd></div>
              <div><dt class="text-xs text-slate-500">Module</dt><dd class="text-slate-800">{{ moduleName ?? '—' }}</dd></div>
              <div class="col-span-2" v-if="request.affected_roles"><dt class="text-xs text-slate-500">Who will use it</dt><dd class="text-slate-800">{{ request.affected_roles }}</dd></div>
            </dl>
          </section>

          <section v-if="request.attachments.length" class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <h2 class="font-heading text-sm font-semibold text-slate-800">Attachments</h2>
            <div v-if="flowcharts.length" class="mt-3 space-y-3">
              <button v-for="a in flowcharts" :key="a.id" type="button" class="block w-full overflow-hidden rounded-xl border border-slate-200 bg-slate-50 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="isImage(a) ? (lightbox = a) : null">
                <img v-if="isImage(a)" :src="a.url" :alt="a.name" class="max-h-72 w-full object-contain" loading="lazy" />
                <a v-else :href="a.url" target="_blank" rel="noopener" class="flex h-24 items-center justify-center"><DocumentIcon class="h-8 w-8 text-slate-300" /></a>
                <p class="truncate border-t border-slate-200 bg-white px-3 py-2 text-xs text-slate-600">Flowchart · {{ a.name }} · {{ formatSize(a.size) }}</p>
              </button>
            </div>
            <ul v-if="documents.length" class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200">
              <li v-for="a in documents" :key="a.id">
                <a :href="a.url" target="_blank" rel="noopener" class="flex items-center gap-3 px-3 py-2.5 text-sm text-slate-700 hover:bg-slate-50">
                  <DocumentIcon class="h-5 w-5 text-slate-400" /><span class="min-w-0 flex-1 truncate">{{ a.name }}</span><span class="text-xs text-slate-400">{{ formatSize(a.size) }}</span>
                </a>
              </li>
            </ul>
          </section>

          <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <h2 class="mb-4 font-heading text-sm font-semibold text-slate-800">History</h2>
            <Timeline :events="request.events" />
          </section>
        </div>

        <!-- Right: analysis, plan, decision -->
        <div class="space-y-4">
          <TriageAnalysis :triage="request.triage" :triage-status="request.triage_status" :triage-error="request.triage_error" @retry="retriage" @ask="ask" />

          <section class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <div class="flex items-center justify-between gap-3">
              <div>
                <h2 class="font-heading text-sm font-semibold text-slate-800">Implementation plan</h2>
                <p class="text-xs text-slate-500">This is what Claude Code receives. Edit it before approving.</p>
              </div>
              <AppButton size="sm" variant="secondary" :disabled="!planDirty" :loading="savingPlan" @click="savePlan">{{ planDirty ? 'Save plan' : 'Saved' }}</AppButton>
            </div>
            <textarea v-model="plan" rows="10" :readonly="!decidable" spellcheck="false" aria-label="Implementation plan"
              class="mt-3 w-full rounded-lg border border-slate-200 bg-slate-50/50 px-3 py-2.5 font-mono text-[13px] leading-relaxed text-slate-800 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25"
              placeholder="Write the steps to build, one per line."></textarea>
          </section>

          <StatusBar v-if="!decidable" :transitions="transitions" :busy="busy" @change="openStatus" />
          <DecisionBar v-if="decidable" :busy="busy" @approve="open('approve')" @clarify="open('clarify')" @defer="open('defer')" @decline="open('decline')" />
        </div>
      </div>
    </div>

    <AppModal :show="!!modal" :title="current?.title ?? ''" size="lg" @close="modal = null">
      <div v-if="current" class="space-y-4">
        <p v-if="modal === 'approve'" class="text-sm text-slate-600">The plan above is queued for Claude Code to pick up. Nothing is built or deployed until you start it from the terminal.</p>
        <AppTextarea v-model="note" :label="current.label" :rows="4" maxlength="4000" :error="error" />
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="modal = null">Cancel</AppButton>
          <AppButton :variant="modal === 'decline' ? 'danger' : 'primary'" :loading="busy" @click="confirm">{{ current.cta }}</AppButton>
        </div>
      </div>
    </AppModal>

    <AppModal :show="!!statusTarget" :title="statusCopy?.title ?? ''" size="lg" @close="statusTarget = null">
      <div v-if="statusCopy" class="space-y-4">
        <p v-if="statusTarget.status === 'approved'" class="text-sm text-slate-600">The request returns to the Approved queue for Claude Code to pick up again. The requester is not notified.</p>
        <p v-else-if="['deferred', 'declined'].includes(statusTarget.status)" class="text-sm text-slate-600">It will no longer be offered to Claude Code. The requester is notified.</p>
        <AppTextarea v-model="statusNote" :label="statusCopy.label" :rows="4" maxlength="4000" :error="statusError" />
        <div class="flex justify-end gap-2">
          <AppButton variant="secondary" @click="statusTarget = null">Cancel</AppButton>
          <AppButton :variant="statusTarget.status === 'declined' ? 'danger' : 'primary'" :loading="busy" @click="confirmStatus">{{ statusCopy.cta }}</AppButton>
        </div>
      </div>
    </AppModal>

    <AppModal :show="!!lightbox" :title="lightbox?.name ?? ''" size="4xl" @close="lightbox = null">
      <img v-if="lightbox" :src="lightbox.url" :alt="lightbox.name" class="mx-auto max-h-[75vh] object-contain" />
    </AppModal>
  </AdminLayout>
</template>
