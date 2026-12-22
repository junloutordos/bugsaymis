<script setup>
import { computed, onBeforeUnmount, reactive, ref, toRaw, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { usePinConfirm } from '@/Composables/usePinConfirm'
import IHeatShell from './Partials/IHeatShell.vue'
import HowItWorks from './Partials/HowItWorks.vue'
import StatusTracker from './Partials/StatusTracker.vue'
import ResultCard from './Partials/ResultCard.vue'
import OptionCard from './Partials/OptionCard.vue'
import HazardScale from './Partials/HazardScale.vue'
import ConditionChecklist from './Partials/ConditionChecklist.vue'
import AnswersSummary from './Partials/AnswersSummary.vue'
import {
  CheckCircleIcon, ClockIcon, ExclamationTriangleIcon, XCircleIcon, PaperClipIcon, ArrowLeftIcon, ArrowRightIcon, ShieldCheckIcon, PencilSquareIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  abilities:  { type: Object, required: true },
  cycle:      { type: Object, default: null },
  assessment: { type: Object, default: null },
  rubric:     { type: Object, default: null },
  prefill:    { type: Object, required: true },
  history:    { type: Array, default: () => [] },
})

// ── helpers ─────────────────────────────────────────────────────────────
const dateText = (iso) => new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const timeText = (iso) => new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
const index2 = (v) => (v === null || v === undefined ? '' : Number(v).toFixed(2))
const TITLES = { a: 'A · Nature of work', b: 'B · Workplace hazard level', c: 'C · Severity of potential harm', d: 'D · Residual risk', e: 'E · Other hazard conditions' }
const STATUS = {
  draft:        { label: 'Draft', color: 'slate' },
  submitted:    { label: 'Submitted', color: 'blue' },
  under_review: { label: 'Under review', color: 'amber' },
  returned:     { label: 'Returned to you', color: 'orange' },
  approved:     { label: 'Approved', color: 'green' },
  declined:     { label: 'Declined', color: 'red' },
}
const status = computed(() => STATUS[props.assessment?.status] ?? STATUS.draft)

// ── wizard state ────────────────────────────────────────────────────────
const STEPS = [
  { key: 'a', letter: 'A', short: 'Your work' }, { key: 'b', letter: 'B', short: 'Workplace hazards' }, { key: 'c', letter: 'C', short: 'Severity' },
  { key: 'd', letter: 'D', short: 'Safety controls' }, { key: 'e', letter: 'E', short: 'Special conditions' }, { key: 'review', letter: '', short: 'Review & submit' },
]
// A step shows as done once passed, or (when resuming) once its required answer exists. E is optional, so only passing it counts.
const stepDone = (i) => i < step.value || (i < 4 && done.value[STEPS[i].key])
const saved = props.assessment?.answers ?? {}
const answers = reactive({ a: saved.a ?? null, b: { ...(saved.b ?? {}) }, c: saved.c ?? null, d: saved.d ?? null, e: [...(saved.e ?? [])] })
const workstation = ref(props.assessment?.workstation ?? props.prefill.office ?? '')
const feedback = ref(props.assessment?.feedback ?? '')
const consent = ref(false)
const editing = ref(props.assessment?.status === 'draft' && props.assessment?.editable)
// Correcting an already-submitted assessment: nothing is saved until "Save changes", so the committee never sees half-edited answers.
const revising = ref(false)
const step = ref(0)
const bLeft = computed(() => (props.rubric ? props.rubric.b.filter((t) => !answers.b[t.key]).length : 7))
const done = computed(() => ({ a: !!answers.a, b: bLeft.value === 0, c: !!answers.c, d: !!answers.d, e: true }))
const allDone = computed(() => ['a', 'b', 'c', 'd'].every((k) => done.value[k]))
const stepOk = (i) => STEPS[i].key === 'review' ? allDone.value : done.value[STEPS[i].key]
const firstOpen = () => { const i = STEPS.slice(0, 5).findIndex((s) => !done.value[s.key]); return i === -1 ? 5 : i }
step.value = firstOpen()
const hint = computed(() => ({
  a: 'Choose one answer to continue.', b: `Rate all seven hazard types to continue (${bLeft.value} left).`,
  c: 'Choose one answer to continue.', d: 'Choose one answer to continue.', e: '', review: '',
}[STEPS[step.value].key]))

function go(i) { if (i < step.value || stepOk(step.value)) { step.value = i; scrollTop() } }
function next() { if (stepOk(step.value) && step.value < 5) { step.value++; scrollTop() } }
function back() { if (step.value > 0) { step.value--; scrollTop() } }
const scrollTop = () => window.scrollTo({ top: 0, behavior: 'smooth' })

// ── autosave ────────────────────────────────────────────────────────────
const saveState = ref('idle') // idle | saving | saved | error
const saveError = ref('')
let timer = null
async function sendDraft() {
  saveState.value = 'saving'
  try {
    await axios.put(route('iheat.my.draft'), { answers: toRaw(answers), workstation: workstation.value })
    saveState.value = 'saved'
  } catch (e) {
    saveState.value = 'error'
    saveError.value = e.response?.data?.message ?? 'Could not save. Check your connection.'
    throw e
  }
}
watch([answers, workstation], () => {
  if (!editing.value || revising.value) return
  clearTimeout(timer)
  timer = setTimeout(() => sendDraft().catch(() => {}), 700)
}, { deep: true })
onBeforeUnmount(() => clearTimeout(timer))
const saveText = computed(() => ({ idle: '', saving: 'Saving…', saved: 'Saved automatically', error: saveError.value }[saveState.value]))

// ── start / submit / evidence ───────────────────────────────────────────
const starting = ref(false)
function start() {
  starting.value = true
  router.post(route('iheat.my.start'), {}, { preserveScroll: true, onSuccess: () => { editing.value = true }, onFinish: () => (starting.value = false) })
}
const restarting = ref(false)
function restart() {
  restarting.value = true
  router.post(route('iheat.my.restart'), {}, {
    preserveScroll: true,
    onSuccess: () => { editing.value = true; step.value = 0 },
    onFinish: () => (restarting.value = false),
  })
}
const submitting = ref(false)
const canSubmit = computed(() => allDone.value && workstation.value.trim() !== '' && (consent.value || revising.value) && !submitting.value)
function startRevising() { revising.value = true; editing.value = true; step.value = 0 }
function cancelRevising() {
  revising.value = false; editing.value = false
  const saved = props.assessment?.answers ?? {}
  answers.a = saved.a ?? null; answers.b = { ...(saved.b ?? {}) }; answers.c = saved.c ?? null; answers.d = saved.d ?? null; answers.e = [...(saved.e ?? [])]
  workstation.value = props.assessment?.workstation ?? ''
  feedback.value = props.assessment?.feedback ?? ''
}
// Submitting or saving a correction is signed: the employee confirms with their PIN (or passkey) first.
const { showPinModal, requestPin, confirmPin, cancelPin } = usePinConfirm()
const pinError = ref('')
function saveRevision() {
  if (!canSubmit.value) return
  pinError.value = ''
  requestPin(doRevision)
}
async function doRevision(pin) {
  submitting.value = true
  try {
    await axios.put(route('iheat.my.revise'), { answers: toRaw(answers), workstation: workstation.value, feedback: feedback.value, pin })
  } catch (e) {
    submitting.value = false
    const pinMsg = e.response?.data?.errors?.pin?.[0]
    if (pinMsg) { pinError.value = pinMsg; requestPin(doRevision); return }
    saveState.value = 'error'
    saveError.value = e.response?.data?.message ?? 'Could not save your changes. Check your connection.'
    return
  }
  submitting.value = false
  revising.value = false
  editing.value = false
  router.reload({ preserveScroll: false })
}
async function submit() {
  if (revising.value) return saveRevision()
  if (!canSubmit.value) return
  pinError.value = ''
  requestPin(doSubmit)
}
async function doSubmit(pin) {
  submitting.value = true
  clearTimeout(timer)
  try {
    await sendDraft()
  } catch { submitting.value = false; return }
  router.post(route('iheat.my.submit'), { consent: true, feedback: feedback.value, pin }, {
    preserveScroll: false,
    onError: (errors) => { if (errors.pin) { pinError.value = errors.pin; requestPin(doSubmit) } },
    onFinish: () => (submitting.value = false),
  })
}
watch(() => props.assessment?.status, (s) => { if (s !== 'draft' && s !== 'returned' && !revising.value) { editing.value = false; consent.value = false } })

const uploading = ref(false)
const uploadError = ref('')
function pickFile(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (!file) return
  uploadError.value = ''
  if (file.size > 5 * 1024 * 1024) { uploadError.value = 'The file must be 5 MB or smaller.'; return }
  uploading.value = true
  const reader = new FileReader()
  reader.onerror = () => { uploading.value = false; uploadError.value = 'The file could not be read.' }
  reader.onload = async () => {
    try {
      await axios.post(route('iheat.my.evidence.store'), { evidence_base64: reader.result })
      router.reload({ only: ['assessment'] })
    } catch (err) {
      uploadError.value = err.response?.data?.message ?? 'The file could not be uploaded.'
    } finally { uploading.value = false }
  }
  reader.readAsDataURL(file)
}

// ── what the page shows ─────────────────────────────────────────────────
const view = computed(() => {
  if (!props.cycle) return 'nocycle'
  if (!props.assessment) return props.cycle.open ? 'welcome' : 'closed'
  return editing.value ? 'wizard' : 'tracker'
})
const events = computed(() => [...(props.assessment?.events ?? [])].reverse())
const lastDeclineNote = computed(() => (props.assessment?.events ?? []).filter((e) => e.type === 'declined').pop()?.body ?? null)
const answeredText = (k) => ({
  a: answers.a ? 'Answered' : 'Not yet', b: bLeft.value === 0 ? 'All 7 rated' : `${7 - bLeft.value} of 7 rated`,
  c: answers.c ? 'Answered' : 'Not yet', d: answers.d ? 'Answered' : 'Not yet', e: answers.e.length ? `${answers.e.length} checked` : 'Optional',
}[k])
const answeredColor = (k) => (k === 'e' ? (answers.e.length ? 'green' : 'slate') : done.value[k] ? 'green' : (k === 'b' && bLeft.value < 7 ? 'amber' : 'slate'))
</script>

<template>
  <IHeatShell active="my" :abilities="abilities">
    <HowItWorks variant="employee" />

    <!-- No cycle at all -->
    <div v-if="view === 'nocycle'" class="rounded-xl border border-slate-200 bg-white p-8 text-center">
      <ClockIcon class="mx-auto h-8 w-8 text-slate-400" aria-hidden="true" />
      <h2 class="mt-3 text-base font-semibold text-slate-900">No assessment is open right now</h2>
      <p class="mx-auto mt-1 max-w-md text-sm text-slate-500">HR opens iHEAT when it is time for the assessment. You will get a notification, and this page will let you start.</p>
    </div>

    <!-- Cycle closed, nothing started -->
    <div v-else-if="view === 'closed'" class="rounded-xl border border-slate-200 bg-white p-8 text-center">
      <ClockIcon class="mx-auto h-8 w-8 text-slate-400" aria-hidden="true" />
      <h2 class="mt-3 text-base font-semibold text-slate-900">The {{ cycle.name }} cycle is closed</h2>
      <p class="mx-auto mt-1 max-w-md text-sm text-slate-500">It closed on {{ dateText(cycle.closes_on) }}. If you still need to submit, please contact HR.</p>
    </div>

    <!-- Open cycle, not started -->
    <div v-else-if="view === 'welcome'" class="rounded-xl border border-slate-200 bg-white p-6 sm:p-8">
      <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ cycle.name }} · open until {{ dateText(cycle.closes_on) }}</p>
      <h2 class="mt-1 font-heading text-xl font-semibold text-slate-900">Ready to start your self-assessment, {{ prefill.name.split(' ')[0] }}?</h2>
      <p class="mt-2 max-w-2xl text-sm leading-relaxed text-slate-600">It takes about 10 minutes. Your answers save automatically, so you can stop and come back. Before you start, think about where you actually work, what you handle, and any special deployments this year.</p>
      <dl class="mt-5 grid gap-3 text-sm sm:grid-cols-3">
        <div class="rounded-lg bg-slate-50 px-4 py-3"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Name</dt><dd class="mt-0.5 font-medium text-slate-900">{{ prefill.name }}</dd></div>
        <div class="rounded-lg bg-slate-50 px-4 py-3"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Position</dt><dd class="mt-0.5 font-medium text-slate-900">{{ prefill.position || '—' }}</dd></div>
        <div class="rounded-lg bg-slate-50 px-4 py-3"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Employment</dt><dd class="mt-0.5 font-medium text-slate-900">{{ prefill.category || '—' }}</dd></div>
      </dl>
      <p class="mt-2 text-xs text-slate-500">Taken from your profile. Wrong? Ask HR to correct your record.</p>
      <AppButton class="mt-6" :loading="starting" @click="start">Start my assessment <ArrowRightIcon class="h-4 w-4" aria-hidden="true" /></AppButton>
    </div>

    <!-- Wizard -->
    <template v-else-if="view === 'wizard'">
      <div v-if="revising" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3">
        <div class="flex gap-3"><PencilSquareIcon class="mt-0.5 h-5 w-5 shrink-0 text-sky-600" aria-hidden="true" />
          <div><p class="text-sm font-semibold text-slate-900">You are correcting your submitted assessment</p><p class="text-[13px] text-sky-800">Nothing changes until you choose Save changes on the last step. You can do this until the committee starts reviewing.</p></div></div>
        <AppButton variant="secondary" @click="cancelRevising">Cancel</AppButton>
      </div>
      <nav aria-label="Assessment sections" class="overflow-x-auto">
        <ol class="flex min-w-[34rem]">
          <li v-for="(s, i) in STEPS" :key="s.key" class="relative flex-1 pt-9 text-center text-xs" :class="i === step ? 'font-semibold text-slate-900' : 'text-slate-500'">
            <button type="button" class="absolute left-1/2 top-0 z-10 flex h-7 w-7 -translate-x-1/2 items-center justify-center rounded-full border-2 text-xs font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2"
              :class="i === step ? 'border-indigo-600 bg-white text-indigo-700 ring-4 ring-indigo-50' : stepDone(i) ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-400'"
              :aria-current="i === step ? 'step' : null" :aria-label="`Step ${i + 1}: ${s.short}`" @click="go(i)">{{ stepDone(i) ? '✓' : i + 1 }}</button>
            <span v-if="i < STEPS.length - 1" class="absolute left-[calc(50%+18px)] right-[calc(-50%+18px)] top-3 h-0.5" :class="i < step ? 'bg-indigo-600' : 'bg-slate-200'" aria-hidden="true"></span>
            {{ s.letter ? `${s.letter} · ` : '' }}{{ s.short }}
          </li>
        </ol>
      </nav>

      <div class="grid gap-5 lg:grid-cols-[1fr_20rem] lg:items-start">
        <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Step {{ step + 1 }} of 6</p>

          <!-- A -->
          <template v-if="STEPS[step].key === 'a'">
            <h2 class="mt-1 font-heading text-lg font-semibold text-slate-900">What best describes your actual duties?</h2>
            <p class="mt-1 text-sm text-slate-500">How much does your real work bring you into direct contact with hazards? Pick the one closest to what you do most days.</p>
            <OptionCard v-for="o in rubric.a" :key="o.score" v-model="answers.a" name="a" :score="o.score" :label="o.label" :description="o.description" :examples="o.examples" />
          </template>

          <!-- B -->
          <template v-else-if="STEPS[step].key === 'b'">
            <h2 class="mt-1 font-heading text-lg font-semibold text-slate-900">How hazardous is your work place?</h2>
            <p class="mt-1 mb-3 text-sm text-slate-500">Rate each type of hazard in the place where you actually work. Think about normal days and ignore the safety equipment you use (you rate that in section D). If a hazard is not there at all, choose 1.</p>
            <HazardScale v-for="t in rubric.b" :key="t.key" v-model="answers.b[t.key]" :name="`b-${t.key}`" :label="t.label" :levels="t.levels" />
          </template>

          <!-- C -->
          <template v-else-if="STEPS[step].key === 'c'">
            <h2 class="mt-1 font-heading text-lg font-semibold text-slate-900">If you were exposed to a hazard at work, how serious could the harm be?</h2>
            <p class="mt-1 text-sm text-slate-500">Think about the worst realistic result of exposure to the hazards you rated, to you personally.</p>
            <OptionCard v-for="o in rubric.c" :key="o.score" v-model="answers.c" name="c" :score="o.score" :label="o.label" :description="o.description" :examples="o.interpretation" example-label="In practice" />
          </template>

          <!-- D -->
          <template v-else-if="STEPS[step].key === 'd'">
            <h2 class="mt-1 font-heading text-lg font-semibold text-slate-900">How well are you protected from those hazards?</h2>
            <p class="mt-1 text-sm text-slate-500">Judge the safety controls around you today: engineering controls, procedures, protective equipment, training, monitoring and emergency preparedness. Good controls lower the result, so answer honestly.</p>
            <details class="mt-3 rounded-lg bg-slate-50 px-4 py-3 text-sm">
              <summary class="cursor-pointer font-medium text-indigo-700">What do these controls mean?</summary>
              <ul class="mt-2 space-y-2 text-[13px] leading-relaxed text-slate-600">
                <li v-for="c in rubric.d_controls" :key="c.label"><b class="text-slate-800">{{ c.label }}.</b> {{ c.description }}</li>
              </ul>
            </details>
            <OptionCard v-for="o in rubric.d" :key="o.score" v-model="answers.d" name="d" :score="o.score" :label="o.label" :description="o.description" />
          </template>

          <!-- E -->
          <template v-else-if="STEPS[step].key === 'e'">
            <h2 class="mt-1 font-heading text-lg font-semibold text-slate-900">Did any of these special conditions apply to you?</h2>
            <p class="mt-1 mb-4 text-sm text-slate-500">Tick everything that applied to your assignments in this cycle. These are exceptional or temporary situations, so it is fine if none apply. Just continue.</p>
            <ConditionChecklist v-model="answers.e" :groups="rubric.e" />
          </template>

          <!-- Review -->
          <template v-else>
            <h2 class="mt-1 font-heading text-lg font-semibold text-slate-900">{{ revising ? 'Check your changes and save' : 'Check your answers and submit' }}</h2>
            <p class="mt-1 text-sm text-slate-500">Read through once. You can go back to any section from the steps above. {{ revising ? 'The committee will review the updated answers.' : 'After you submit, the committee reviews it.' }}</p>
            <div class="mt-3 rounded-xl border border-slate-200 px-4"><AnswersSummary :rubric="rubric" :answers="answers" /></div>

            <div class="mt-5 space-y-4">
              <div>
                <label for="workstation" class="block text-sm font-medium text-slate-700">Specific workstation <span class="text-red-600">*</span></label>
                <input id="workstation" v-model="workstation" type="text" maxlength="190" placeholder="e.g. Chemistry laboratory, Registrar's office, Maintenance" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              </div>

              <div>
                <p class="text-sm font-medium text-slate-700">Supporting file <span class="font-normal text-slate-400">(optional)</span></p>
                <p class="text-xs text-slate-500">A photo or document that supports your answers. JPG, PNG, WebP or PDF, up to 5 MB.</p>
                <div class="mt-2 flex flex-wrap items-center gap-3">
                  <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 shadow-sm hover:bg-slate-50 focus-within:ring-2 focus-within:ring-indigo-500">
                    <PaperClipIcon class="h-4 w-4" aria-hidden="true" /> {{ uploading ? 'Uploading…' : assessment.has_evidence ? 'Replace file' : 'Attach a file' }}
                    <input type="file" class="sr-only" accept="image/jpeg,image/png,image/webp,application/pdf" :disabled="uploading" @change="pickFile">
                  </label>
                  <a v-if="assessment.has_evidence" :href="route('iheat.evidence', assessment.id)" target="_blank" rel="noopener" class="text-sm font-medium text-indigo-700 hover:underline">View attached file</a>
                </div>
                <p v-if="uploadError" class="mt-1 text-xs text-red-600" role="alert">{{ uploadError }}</p>
              </div>

              <div>
                <label for="feedback" class="block text-sm font-medium text-slate-700">Comments to improve this assessment <span class="font-normal text-slate-400">(optional)</span></label>
                <textarea id="feedback" v-model="feedback" rows="2" maxlength="2000" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
              </div>

              <label v-if="!revising" class="flex cursor-pointer items-start gap-3 rounded-xl border-[1.5px] px-4 py-3" :class="consent ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200'">
                <input v-model="consent" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                <span class="text-[13px] leading-relaxed text-slate-600">
                  <b class="flex items-center gap-1.5 text-slate-900"><ShieldCheckIcon class="h-4 w-4 text-indigo-600" aria-hidden="true" /> Data Privacy Notice and consent</b>
                  I have read and understood the Data Privacy Notice under Republic Act No. 10173. My answers are used for hazard exposure assessment and hazard allowance determination, are seen only by the Hazard Allowance Committee and authorized offices, and are kept under government records policy.
                </span>
              </label>
            </div>
          </template>

          <!-- Navigation -->
          <div class="sticky bottom-0 -mx-5 mt-6 flex items-center justify-between gap-3 border-t border-slate-100 bg-white/95 px-5 py-3 backdrop-blur sm:-mx-6 sm:px-6">
            <AppButton variant="secondary" :disabled="step === 0" @click="back"><ArrowLeftIcon class="h-4 w-4" aria-hidden="true" /> Back</AppButton>
            <p class="hidden min-w-0 flex-1 truncate text-center text-xs sm:block" :class="saveState === 'error' ? 'text-red-600' : 'text-slate-500'" role="status">{{ !stepOk(step) && hint ? hint : saveText }}</p>
            <AppButton v-if="STEPS[step].key !== 'review'" :disabled="!stepOk(step)" @click="next">Next <ArrowRightIcon class="h-4 w-4" aria-hidden="true" /></AppButton>
            <AppButton v-else :disabled="!canSubmit" :loading="submitting" @click="submit">{{ revising ? 'Save changes' : 'Submit for review' }}</AppButton>
          </div>
          <p v-if="!stepOk(step) && hint" class="mt-2 text-center text-xs text-slate-500 sm:hidden">{{ hint }}</p>
        </section>

        <aside class="space-y-4">
          <div class="rounded-xl border border-slate-200 bg-white p-5">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Your answers so far</p>
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
              <li v-for="k in ['a', 'b', 'c', 'd', 'e']" :key="k" class="flex items-center justify-between py-2">
                <span class="text-slate-700">{{ TITLES[k] }}</span>
                <AppBadge :color="answeredColor(k)">{{ answeredText(k) }}</AppBadge>
              </li>
            </ul>
            <p class="mt-3 text-xs text-slate-500" role="status">{{ saveText }}</p>
          </div>
          <div class="rounded-xl border border-slate-200 bg-white p-5 text-[13px] leading-relaxed text-slate-600">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Good to know</p>
            <p class="mt-2">Be honest and specific. The committee reviews every answer and may ask for evidence. Section B counts your <b>highest</b> hazard rating, so one very hazardous area counts fully.</p>
          </div>
        </aside>
      </div>
    </template>

    <!-- Tracker -->
    <template v-else>
      <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Your iHEAT status · {{ cycle.name }}</p>
          <span class="text-xs text-slate-400">{{ assessment.reference }}</span>
        </div>
        <div class="mt-4"><StatusTracker :tracker="assessment.tracker" /></div>

        <div v-if="assessment.status === 'under_review'" class="mt-5 flex gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3">
          <ClockIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" aria-hidden="true" />
          <div><p class="text-sm font-semibold text-slate-900">With the Hazard Allowance Committee</p>
            <p class="text-[13px] text-amber-800"><template v-if="assessment.progress">{{ assessment.progress.approved }} of {{ assessment.progress.of }} reviewers have approved. </template>Nothing is needed from you. You will be notified when the committee decides.</p></div>
        </div>
        <div v-else-if="assessment.status === 'submitted'" class="mt-5 flex flex-wrap items-center gap-3 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3">
          <ClockIcon class="mt-0.5 h-5 w-5 shrink-0 text-sky-600" aria-hidden="true" />
          <div class="flex-1"><p class="text-sm font-semibold text-slate-900">Submitted</p><p class="text-[13px] text-sky-800">Waiting for the committee to start the review. Spotted a mistake? You can correct your answers until the review starts.</p></div>
          <AppButton v-if="assessment.revisable" variant="secondary" @click="startRevising"><PencilSquareIcon class="h-4 w-4" aria-hidden="true" /> Edit my answers</AppButton>
        </div>
        <div v-else-if="assessment.status === 'returned'" class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-orange-200 bg-orange-50 px-4 py-3">
          <div class="flex gap-3"><ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-orange-600" aria-hidden="true" />
            <div><p class="text-sm font-semibold text-slate-900">The committee sent your assessment back</p><p class="text-[13px] text-orange-800">Read the comments below, update your answers, then submit again.</p></div></div>
          <AppButton v-if="assessment.editable" @click="editing = true; step = 0">Edit and resubmit</AppButton>
          <p v-else class="text-xs text-orange-800">This cycle is closed. Please contact HR.</p>
        </div>
        <div v-else-if="assessment.status === 'approved'" class="mt-5 flex gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3">
          <CheckCircleIcon class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" aria-hidden="true" />
          <div><p class="text-sm font-semibold text-slate-900">Approved by the committee on {{ dateText(assessment.decided_at) }}</p><p class="text-[13px] text-emerald-800">Your final result is below. Hazard pay itself still follows DOST’s final certification.</p></div>
        </div>
        <div v-else-if="assessment.status === 'declined'" class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3">
          <div class="flex gap-3"><XCircleIcon class="mt-0.5 h-5 w-5 shrink-0 text-red-600" aria-hidden="true" />
            <div><p class="text-sm font-semibold text-slate-900">The committee declined this assessment</p><p v-if="lastDeclineNote" class="text-[13px] text-red-800">“{{ lastDeclineNote }}”</p></div></div>
          <AppButton v-if="cycle.open" variant="secondary" :loading="restarting" @click="restart">Start a new assessment</AppButton>
        </div>
        <div v-else-if="assessment.status === 'draft'" class="mt-5 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-[13px] text-slate-600">
          This cycle is closed, so this draft can no longer be submitted. Please contact HR.
        </div>
      </section>

      <!-- Result: declared after submitting, provisional once a score is adjusted, final after approval -->
      <ResultCard v-if="['submitted', 'under_review', 'approved'].includes(assessment.status)" :assessment="assessment">
        <a v-if="route().has('iheat.reports.assessment')" :href="route('iheat.reports.assessment', assessment.id)" target="_blank" rel="noopener" class="mt-3 inline-flex text-sm font-medium text-indigo-700 hover:underline">{{ assessment.status === 'approved' ? 'Download my result (PDF)' : 'Print my assessment (PDF)' }}</a>
      </ResultCard>

      <div class="grid gap-5 lg:grid-cols-[1fr_22rem] lg:items-start">
        <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">What has happened</p>
          <ol class="mt-4">
            <li v-for="(e, i) in events" :key="e.id" class="relative border-l-2 pb-5 pl-6 last:border-transparent last:pb-0" :class="i === 0 ? 'border-slate-200' : 'border-slate-200'">
              <span class="absolute -left-[7px] top-1 h-3 w-3 rounded-full border-2" :class="i === 0 ? 'border-indigo-600 bg-white ring-4 ring-indigo-50' : 'border-indigo-600 bg-indigo-600'" aria-hidden="true"></span>
              <p class="text-sm font-semibold text-slate-900">{{ e.label }}</p>
              <p class="text-xs text-slate-500">{{ timeText(e.at) }}</p>
              <p v-if="e.body" class="mt-1.5 rounded-lg bg-slate-50 px-3 py-2 text-[13px] text-slate-700">“{{ e.body }}”</p>
              <p v-if="e.change" class="mt-1 text-xs text-slate-500">{{ TITLES[e.change.component] }}: {{ Array.isArray(e.change.from) || typeof e.change.from === 'object' ? 'updated' : `${e.change.from} → ${e.change.to}` }}</p>
              <ul v-if="e.comments" class="mt-2 space-y-1.5">
                <li v-for="(text, k) in e.comments" :key="k" class="rounded-lg border border-orange-100 bg-orange-50/60 px-3 py-2 text-[13px] text-slate-700"><b class="text-slate-900">{{ TITLES[k] }}:</b> {{ text }}</li>
              </ul>
            </li>
          </ol>
        </section>

        <aside class="space-y-4">
          <section class="rounded-xl border border-slate-200 bg-white p-5">
            <div class="flex items-center justify-between"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Your answers</p><AppBadge :color="status.color">{{ status.label }}</AppBadge></div>
            <div class="mt-2"><AnswersSummary :rubric="rubric" :answers="assessment.answers" :scores="assessment.declared_scores" /></div>
            <p class="mt-2 text-xs text-slate-500">Workstation: <span class="font-medium text-slate-700">{{ assessment.workstation }}</span></p>
            <a v-if="assessment.has_evidence" :href="route('iheat.evidence', assessment.id)" target="_blank" rel="noopener" class="mt-1 inline-flex text-xs font-medium text-indigo-700 hover:underline">View attached file</a>
          </section>
          <section v-if="history.length" class="rounded-xl border border-slate-200 bg-white p-5">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Earlier assessments</p>
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
              <li v-for="h in history" :key="h.id" class="flex items-center justify-between py-2">
                <span class="text-slate-700">{{ h.cycle }}</span>
                <span class="text-xs text-slate-500">{{ h.final_index ? `${index2(h.final_index)} · ${h.category}` : STATUS[h.status]?.label }}</span>
              </li>
            </ul>
          </section>
        </aside>
      </div>
    </template>
    <DigitalSignaturePin v-if="showPinModal" :show="showPinModal" :signature-uri="$page.props.auth.user.electronic_signature" :loading="submitting" :server-error="pinError"
    :confirm-label="revising ? 'Sign and save changes' : 'Sign and submit'" @confirm="confirmPin" @cancel="cancelPin" />
  </IHeatShell>
</template>
