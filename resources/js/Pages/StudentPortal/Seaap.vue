<script setup>
import { ref, reactive, computed, watch, onBeforeUnmount } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmAction } from '@/Composables/useConfirm.js'
import {
  ArrowLeftIcon, ArrowRightIcon, CheckCircleIcon, CheckIcon, ClipboardDocumentCheckIcon, LockClosedIcon, WifiIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  task: Object, period: Object, instrument: Object, draft: Object, campus_blocked: Boolean, read_only: Boolean,
})

const consent = useForm({ agree: false })
const accept = () => consent.post(route('student-portal.alp-evaluation.accept'))

const answers = reactive({ ...(props.draft.answers ?? {}) })
const strengths = ref(props.draft.strengths ?? '')
const suggestions = ref(props.draft.suggestions ?? '')
const saving = ref('idle') // idle | saving | saved | error
const submitting = ref(false)
const error = ref('')

const sections = computed(() => Object.entries(props.instrument.dimensions).map(([key, d]) => ({
  key, title: d.title, items: d.items.map((n) => ({ number: n, text: props.instrument.items[n] })),
})))
const total = computed(() => Object.keys(props.instrument.items).length)
const rated = computed(() => Object.values(answers).filter(Boolean).length)
const scale = computed(() => props.instrument.scale.slice().sort((a, b) => b.score - a.score))
const labelFor = (score) => props.instrument.scale.find((s) => s.score === score)?.label

const sectionDone = (s) => s.items.every((it) => answers[it.number])
const commentsDone = computed(() => !!strengths.value.trim() && !!suggestions.value.trim())
const allDone = computed(() => rated.value === total.value && commentsDone.value)

// Steps: the four parts, the two questions, then the review. Resume at the first unfinished one.
const COMMENTS = computed(() => sections.value.length)
const REVIEW = computed(() => sections.value.length + 1)
function resumeAt() {
  const i = sections.value.findIndex((s) => !sectionDone(s))
  if (i !== -1) return i
  return commentsDone.value ? REVIEW.value : COMMENTS.value
}
const step = ref(resumeAt())
const section = computed(() => sections.value[step.value])
const canNext = computed(() => (section.value ? sectionDone(section.value) : step.value === COMMENTS.value ? commentsDone.value : false))

function go(i) {
  step.value = Math.max(0, Math.min(REVIEW.value, i))
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

// Autosave. A whole club may be answering at once, so brief throttling is retried quietly.
const RETRY = [429, 500, 502, 503, 504]
let timer = null
async function saveDraft(attempt = 0) {
  try {
    await axios.put(route('student-portal.alp-evaluation.draft', props.task.id), {
      answers: { ...answers }, strengths: strengths.value, suggestions: suggestions.value,
    })
    saving.value = 'saved'
  } catch (e) {
    const status = e.response?.status
    if ((!e.response || RETRY.includes(status)) && attempt < 4) {
      timer = setTimeout(() => saveDraft(attempt + 1), 1500 * 2 ** attempt + Math.random() * 500)
      return
    }
    saving.value = 'error'
    if ([403, 404, 409].includes(status)) router.reload()
  }
}
watch([answers, strengths, suggestions], () => {
  clearTimeout(timer)
  saving.value = 'saving'
  timer = setTimeout(saveDraft, 2000)
}, { deep: true })
onBeforeUnmount(() => clearTimeout(timer))

async function submit() {
  if (!allDone.value || submitting.value) return
  if (!(await confirmAction({ title: 'Submit your evaluation?', text: 'Your answers are final and cannot be changed after submitting.', confirmText: 'Submit', icon: 'warning' }))) return
  clearTimeout(timer)
  submitting.value = true
  error.value = ''
  try {
    await axios.post(route('student-portal.alp-evaluation.submit', props.task.id), {
      answers: { ...answers }, strengths: strengths.value, suggestions: suggestions.value,
    })
    router.visit(route('student-portal.alp-evaluation.index'))
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not submit. Please try again.'
    submitting.value = false
  }
}

const done = computed(() => props.task?.status === 'submitted')
const initials = computed(() => String(props.task?.adviser ?? '').split(/[\s,]+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase())
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : null)
const answering = computed(() => props.task && !done.value && !props.campus_blocked && !props.read_only && props.task.acknowledged)
</script>

<template>
  <Head title="ALP Adviser Evaluation" />
  <StudentPortalLayout title="ALP Adviser Evaluation">
    <div class="mx-auto max-w-2xl space-y-5">
      <AppCard v-if="!task" :padded="false">
        <EmptyState :icon="ClipboardDocumentCheckIcon" title="No ALP adviser evaluation for you right now"
          subtitle="It appears here when the ALP Coordinator opens it and you are on a club's member list." />
      </AppCard>

      <template v-else>
        <!-- Who is being evaluated -->
        <header data-help="alp-student-who" class="relative overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" aria-hidden="true"></div>
          <div class="flex items-center gap-4 px-5 pb-5 pt-6">
            <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-indigo-50 font-heading text-sm font-semibold text-indigo-700">{{ initials }}</span>
            <div class="min-w-0">
              <h1 class="font-heading text-lg font-semibold leading-tight text-slate-900 sm:text-xl">{{ task.adviser }}</h1>
              <p class="mt-0.5 text-sm text-slate-500">Adviser, {{ task.club }}</p>
              <p class="mt-0.5 text-xs text-slate-400">{{ period.name }}<span v-if="period.closes_on"> · until {{ fmt(period.closes_on) }}</span></p>
            </div>
          </div>
        </header>

        <AppCard v-if="done">
          <div class="py-6 text-center">
            <CheckCircleIcon class="mx-auto h-12 w-12 text-success-600" />
            <h2 class="mt-3 font-heading text-lg font-semibold text-slate-900">Evaluation submitted</h2>
            <p class="mx-auto mt-1 max-w-sm text-sm text-slate-500">Thank you. Your answers were saved without your name<span v-if="task.submitted_on"> on {{ fmt(task.submitted_on) }}</span>.</p>
            <AppButton as="link" variant="secondary" class="mt-5" :href="route('student-portal.dashboard')">Back to home</AppButton>
          </div>
        </AppCard>

        <div v-else-if="campus_blocked" class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <WifiIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
          <p>This evaluation can only be answered while connected to the campus network. Connect to the campus Wi-Fi or use a computer lab PC.</p>
        </div>

        <div v-else-if="read_only" class="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">
          <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0" />
          <p>You are viewing the portal as this student. Only the student can answer the evaluation.</p>
        </div>

        <!-- Before the first answer: purpose, privacy, scale and consent -->
        <template v-else-if="!task.acknowledged">
          <AppCard>
            <p class="text-sm leading-relaxed text-slate-700">{{ instrument.intro }}</p>
            <p class="mt-3 text-sm leading-relaxed text-slate-700">{{ instrument.request }}</p>
          </AppCard>

          <section data-help="alp-student-privacy" class="flex items-start gap-3 rounded-xl border border-indigo-100 bg-indigo-50 p-4">
            <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
            <div class="text-sm text-slate-700">
              <h2 class="font-medium text-indigo-900">Data privacy notice</h2>
              <p class="mt-1 leading-relaxed">{{ instrument.privacy }}</p>
              <p class="mt-2 leading-relaxed">Your adviser never sees who gave which rating or comment. The system only records that you finished.</p>
            </div>
          </section>

          <AppCard data-help="alp-student-scale" title="Rating scale" :padded="false">
            <dl class="divide-y divide-slate-100 text-sm">
              <div v-for="s in scale" :key="s.score" class="flex items-start gap-3 px-5 py-3">
                <dt class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-xs font-semibold text-white">{{ s.score }}</dt>
                <dd><span class="font-medium text-slate-800">{{ s.label }}</span><span class="block text-slate-500">{{ s.hint }}</span></dd>
              </div>
            </dl>
          </AppCard>

          <form class="space-y-4" @submit.prevent="accept">
            <label data-help="alp-student-consent" class="flex items-start gap-3 rounded-xl bg-white p-4 text-sm text-slate-700 ring-1 ring-slate-200/70">
              <input v-model="consent.agree" type="checkbox" class="mt-0.5 h-5 w-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              <span>I have read the data privacy notice, and I am answering this evaluation myself.</span>
            </label>
            <p v-if="consent.errors.agree" class="text-sm text-danger-600">Please tick the box to continue.</p>
            <AppButton type="submit" size="lg" block class="min-h-[2.75rem]" :disabled="!consent.agree" :loading="consent.processing">Start evaluation</AppButton>
          </form>
        </template>

        <!-- Answering -->
        <template v-else>
          <div data-help="alp-student-progress">
            <div class="flex items-center justify-between text-xs">
              <span class="font-medium text-slate-600">{{ rated }} of {{ total }} rated</span>
              <span :class="saving === 'error' ? 'text-danger-600' : 'text-slate-400'">
                {{ saving === 'saving' ? 'Saving…' : saving === 'saved' ? 'Saved' : saving === 'error' ? 'Could not save. Check your connection.' : '' }}
              </span>
            </div>
            <div class="mt-2 flex gap-1.5" aria-label="Parts of the evaluation">
              <button v-for="i in REVIEW + 1" :key="i" type="button" :aria-label="`Go to part ${i}`" :disabled="i - 1 >= step"
                class="h-1.5 flex-1 rounded-full transition-colors" :class="i - 1 < step ? 'bg-indigo-500' : i - 1 === step ? 'bg-indigo-300' : 'bg-slate-200'"
                @click="go(i - 1)" />
            </div>
          </div>

          <section v-if="section" class="space-y-3">
            <div>
              <h2 class="font-heading text-base font-semibold text-slate-900">{{ section.title }}</h2>
              <p class="text-xs text-slate-500">Part {{ step + 1 }} of {{ sections.length }} · 5 is Always, 1 is Rarely</p>
            </div>
            <fieldset v-for="it in section.items" :key="it.number" data-help="alp-student-item" class="rounded-xl bg-white p-4 shadow-sm ring-1 transition-shadow"
              :class="answers[it.number] ? 'ring-indigo-200' : 'ring-slate-200/70'">
              <legend class="sr-only">Item {{ it.number }}</legend>
              <p class="text-sm font-medium leading-relaxed text-slate-800"><span class="text-slate-400">{{ it.number }}.</span> {{ it.text }}</p>
              <div class="mt-3 grid grid-cols-5 gap-1.5 sm:gap-2" role="radiogroup" :aria-label="it.text">
                <button v-for="s in scale" :key="s.score" type="button" role="radio" :aria-checked="answers[it.number] === s.score" :aria-label="`${s.score}, ${s.label}`"
                  class="min-h-[2.75rem] rounded-lg border py-2 text-center transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                  :class="answers[it.number] === s.score ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-indigo-300'"
                  @click="answers[it.number] = s.score">
                  <span class="block text-base font-semibold leading-tight">{{ s.score }}</span>
                  <span class="hidden text-[11px] leading-tight sm:block" :class="answers[it.number] === s.score ? 'text-indigo-100' : 'text-slate-400'">{{ s.label }}</span>
                </button>
              </div>
              <p v-if="answers[it.number]" class="mt-2 text-xs text-slate-500 sm:hidden">{{ labelFor(answers[it.number]) }}</p>
            </fieldset>
          </section>

          <AppCard v-else-if="step === COMMENTS">
            <h2 class="font-heading text-base font-semibold text-slate-900">In your own words</h2>
            <p class="mt-1 text-xs text-slate-500">Both answers are required. Do not write your name or anything that identifies you.</p>
            <label class="mt-4 block text-sm font-medium text-slate-700">21. {{ instrument.questions.strengths }}
              <textarea v-model="strengths" rows="5" maxlength="2000" class="app-input mt-1.5" />
            </label>
            <label class="mt-4 block text-sm font-medium text-slate-700">22. {{ instrument.questions.suggestions }}
              <textarea v-model="suggestions" rows="5" maxlength="2000" class="app-input mt-1.5" />
            </label>
          </AppCard>

          <AppCard v-else title="Review and submit">
            <ul class="divide-y divide-slate-100 text-sm">
              <li v-for="(s, i) in sections" :key="s.key" class="flex items-center justify-between gap-3 py-2.5">
                <span class="text-slate-700">{{ s.title }}</span>
                <CheckIcon v-if="sectionDone(s)" class="h-5 w-5 shrink-0 text-success-600" />
                <button v-else type="button" class="shrink-0 text-xs font-medium text-warning-700 underline" @click="go(i)">Finish</button>
              </li>
              <li class="flex items-center justify-between gap-3 py-2.5">
                <span class="text-slate-700">Your two written answers</span>
                <CheckIcon v-if="commentsDone" class="h-5 w-5 shrink-0 text-success-600" />
                <button v-else type="button" class="shrink-0 text-xs font-medium text-warning-700 underline" @click="go(COMMENTS)">Finish</button>
              </li>
            </ul>
            <p class="mt-3 flex items-start gap-2 rounded-lg bg-slate-50 p-3 text-xs text-slate-500">
              <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0" /> Once submitted you cannot change your evaluation. It stays anonymous.
            </p>
            <p v-if="error" class="mt-3 text-sm text-danger-600" role="alert">{{ error }}</p>
          </AppCard>
        </template>

        <div v-if="answering" data-help="alp-student-nav" class="flex items-center justify-between gap-3 pt-1">
          <AppButton v-if="step > 0" variant="ghost" class="min-h-[2.75rem]" @click="go(step - 1)"><ArrowLeftIcon class="h-4 w-4" /> Back</AppButton>
          <Link v-else :href="route('student-portal.dashboard')" class="text-sm text-slate-500 hover:text-slate-700">Finish later</Link>
          <AppButton v-if="step < REVIEW" size="lg" class="min-h-[2.75rem]" :disabled="!canNext" @click="go(step + 1)">Continue <ArrowRightIcon class="h-4 w-4" /></AppButton>
          <AppButton v-else size="lg" class="min-h-[2.75rem]" :disabled="!allDone" :loading="submitting" @click="submit">Submit evaluation</AppButton>
        </div>
      </template>
    </div>
  </StudentPortalLayout>
</template>
