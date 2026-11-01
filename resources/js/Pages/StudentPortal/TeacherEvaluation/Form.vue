<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { ArrowLeftIcon, ArrowRightIcon, CheckIcon, LockClosedIcon } from '@heroicons/vue/24/outline'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({ task: Object, period: Object, form: Object, scale: Array, draft: Object })

const answers = reactive({ ...(props.draft.answers ?? {}) })
const strengths = ref(props.draft.strengths ?? '')
const suggestions = ref(props.draft.suggestions ?? '')
const saving = ref('idle') // idle | saving | saved | error
const submitting = ref(false)
const error = ref('')

const steps = computed(() => [
  { key: 'intro', label: 'Start' },
  ...props.form.sections.map((s) => ({ key: `s${s.id}`, label: `Section ${s.number}`, section: s })),
  { key: 'comments', label: 'Comments' },
  { key: 'review', label: 'Review' },
])

function firstIncompleteStep() {
  if (!Object.keys(answers).length) return 0
  const i = props.form.sections.findIndex((s) => s.items.some((it) => !answers[it.id]))
  return i === -1 ? props.form.sections.length + 1 : i + 1
}

const stepIndex = ref(firstIncompleteStep())
const current = computed(() => steps.value[stepIndex.value])
const items = computed(() => current.value.section?.items ?? [])
const activeItem = ref(0)

const sectionDone = (s) => s.items.every((it) => answers[it.id])
const allItems = computed(() => props.form.sections.flatMap((s) => s.items))
const unanswered = computed(() => allItems.value.filter((it) => !answers[it.id]))
const allDone = computed(() => unanswered.value.length === 0)
const canNext = computed(() => !current.value.section || sectionDone(current.value.section))
const labelFor = (score) => props.scale.find((s) => s.score === score)?.label

function resetActive() {
  const i = items.value.findIndex((it) => !answers[it.id])
  activeItem.value = i === -1 ? 0 : i
}
resetActive()

function go(i) {
  stepIndex.value = Math.max(0, Math.min(steps.value.length - 1, i))
  resetActive()
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
const next = () => canNext.value && go(stepIndex.value + 1)
const back = () => go(stepIndex.value - 1)

function rate(item, score) {
  answers[item.id] = score
  if (activeItem.value < items.value.length - 1) activeItem.value += 1
}

function onKey(e) {
  if (!current.value.section || ['TEXTAREA', 'INPUT'].includes(e.target.tagName)) return
  if (/^[1-5]$/.test(e.key)) {
    e.preventDefault()
    rate(items.value[activeItem.value], Number(e.key))
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    activeItem.value = Math.min(activeItem.value + 1, items.value.length - 1)
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    activeItem.value = Math.max(activeItem.value - 1, 0)
  } else if (e.key === 'Enter' && canNext.value) {
    next()
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey); clearTimeout(timer) })

let timer = null
function bail(e) {
  if ([403, 409].includes(e.response?.status)) router.visit(route('student-portal.teacher-evaluations.index'))
}
// Autosave: debounced, and transient failures (429 / 5xx / network) retry with backoff
// instead of flagging an error — a whole class saves at once, so brief throttling is normal.
const RETRY_STATUSES = [429, 500, 502, 503, 504]
const MAX_RETRIES = 4
async function saveDraft(attempt = 0) {
  try {
    await axios.put(route('student-portal.teacher-evaluations.draft', props.task.id), {
      answers: { ...answers }, strengths: strengths.value, suggestions: suggestions.value,
    })
    saving.value = 'saved'
  } catch (e) {
    const status = e.response?.status
    const transient = !e.response || RETRY_STATUSES.includes(status)
    if (transient && attempt < MAX_RETRIES) {
      const retryAfter = Number(e.response?.headers?.['retry-after'])
      const delay = (retryAfter > 0 ? retryAfter * 1000 : 1500 * 2 ** attempt) + Math.random() * 500
      timer = setTimeout(() => saveDraft(attempt + 1), delay)
      return
    }
    saving.value = 'error'
    bail(e)
  }
}
watch([answers, strengths, suggestions], () => {
  clearTimeout(timer)
  saving.value = 'saving'
  timer = setTimeout(saveDraft, 2000)
}, { deep: true })

async function submit() {
  if (!allDone.value || submitting.value) return
  if (!(await confirmAction({ title: 'Submit this evaluation?', text: 'Your answers are final and cannot be changed after submitting.', confirmText: 'Submit', icon: 'warning' }))) return
  submitting.value = true
  error.value = ''
  try {
    await axios.post(route('student-portal.teacher-evaluations.submit', props.task.id), {
      answers: { ...answers }, strengths: strengths.value, suggestions: suggestions.value,
    })
    router.visit(route('student-portal.teacher-evaluations.index'))
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not submit. Please try again.'
    submitting.value = false
    bail(e)
  }
}
</script>

<template>
  <Head :title="`Evaluate ${task.teacher}`" />
  <StudentPortalLayout title="Teacher Evaluation">
    <div class="mx-auto max-w-2xl space-y-5 py-6 px-4">
      <div class="flex items-center justify-between text-sm">
        <Link :href="route('student-portal.teacher-evaluations.index')" class="inline-flex items-center gap-1 text-slate-500 hover:text-slate-700">
          <ArrowLeftIcon class="h-4 w-4" /> My teachers
        </Link>
        <span class="text-xs" :class="saving === 'error' ? 'text-rose-600' : 'text-slate-400'">
          {{ saving === 'saving' ? 'Saving…' : saving === 'saved' ? 'Saved' : saving === 'error' ? 'Could not save — check your connection' : '' }}
        </span>
      </div>

      <div>
        <p class="text-xs font-semibold uppercase tracking-wide text-indigo-600">{{ period.name }}</p>
        <h1 class="mt-1 font-heading text-2xl font-semibold text-indigo-900">{{ task.teacher }}</h1>
        <p class="text-sm text-slate-500">{{ task.subject }}</p>
      </div>

      <div class="flex gap-1.5" aria-label="Progress">
        <button v-for="(s, i) in steps" :key="s.key" type="button" :title="s.label" :disabled="i >= stepIndex"
          class="h-1.5 flex-1 rounded-full transition-colors" :class="i < stepIndex ? 'bg-indigo-500' : i === stepIndex ? 'bg-indigo-300' : 'bg-slate-200'"
          @click="i < stepIndex && go(i)" />
      </div>

      <!-- Intro -->
      <section v-if="current.key === 'intro'" class="space-y-5 rounded-xl border border-slate-200 bg-white p-6">
        <div class="flex items-start gap-3 rounded-xl bg-indigo-50 p-4 text-sm text-indigo-900">
          <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0" />
          <p>Your answers are <strong>anonymous</strong>. Your teacher and the CID will never see who gave which rating or comment. Please be fair and honest.</p>
        </div>
        <p class="text-sm text-slate-600">Rate the teacher on what best describes them <strong>most of the time</strong>.</p>
        <ul class="space-y-2">
          <li v-for="s in scale" :key="s.score" class="flex items-start gap-3 text-sm">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-slate-100 font-semibold text-slate-700">{{ s.score }}</span>
            <span><span class="font-medium text-slate-800">{{ s.label }}</span><span class="text-slate-500"> — {{ s.hint }}</span></span>
          </li>
        </ul>
        <p class="text-xs text-slate-400">Tip: press 1–5 on your keyboard to rate, and Enter to continue.</p>
      </section>

      <!-- Section -->
      <section v-else-if="current.section" class="space-y-3">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Section {{ current.section.number }} of {{ form.sections.length }}</p>
          <h2 class="mt-1 text-lg font-semibold text-slate-900">{{ current.section.title }}</h2>
        </div>
        <div v-for="(it, idx) in items" :key="it.id" class="rounded-xl border bg-white p-4 transition-colors"
          :class="idx === activeItem ? 'border-indigo-300 ring-2 ring-indigo-100' : 'border-slate-200'" @click="activeItem = idx">
          <p class="text-sm font-medium text-slate-800"><span class="text-slate-400">{{ it.number }}.</span> {{ it.text }}</p>
          <div class="mt-3 grid grid-cols-5 gap-2">
            <button v-for="s in scale.slice().sort((a, b) => b.score - a.score)" :key="s.score" type="button"
              class="rounded-xl border py-2.5 text-center transition-colors"
              :class="answers[it.id] === s.score ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-indigo-300'"
              @click.stop="rate(it, s.score)">
              <span class="block text-base font-semibold">{{ s.score }}</span>
              <span class="hidden text-[11px] leading-tight sm:block" :class="answers[it.id] === s.score ? 'text-indigo-100' : 'text-slate-400'">{{ s.label }}</span>
            </button>
          </div>
          <p v-if="answers[it.id]" class="mt-2 text-xs text-slate-500 sm:hidden">{{ labelFor(answers[it.id]) }}</p>
        </div>
      </section>

      <!-- Comments -->
      <section v-else-if="current.key === 'comments'" class="space-y-4 rounded-xl border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-semibold text-slate-900">Your comments</h2>
        <label class="block text-sm font-medium text-slate-700">Identify the strong points of the teacher
          <textarea v-model="strengths" rows="4" maxlength="2000" class="app-input mt-1" />
        </label>
        <label class="block text-sm font-medium text-slate-700">What suggestions can you make to improve the teaching of the course?
          <textarea v-model="suggestions" rows="4" maxlength="2000" class="app-input mt-1" />
        </label>
        <p class="text-xs text-slate-400">Optional, but helpful. Please keep comments respectful and about the teaching.</p>
      </section>

      <!-- Review -->
      <section v-else class="space-y-4 rounded-xl border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-semibold text-slate-900">Review and submit</h2>
        <ul class="divide-y divide-slate-100 text-sm">
          <li v-for="(s, i) in form.sections" :key="s.id" class="flex items-center justify-between py-2">
            <span class="text-slate-700">Section {{ s.number }} — {{ s.title }}</span>
            <button v-if="!sectionDone(s)" type="button" class="text-xs font-medium text-amber-700 underline" @click="go(i + 1)">Incomplete — fix</button>
            <CheckIcon v-else class="h-5 w-5 text-emerald-600" />
          </li>
        </ul>
        <p class="flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-xs text-slate-500">
          <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0" /> Once submitted you cannot change this evaluation. It stays anonymous.
        </p>
        <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
      </section>

      <div class="flex items-center justify-between pt-2">
        <button v-if="stepIndex > 0" type="button" class="inline-flex items-center gap-1 rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="back">
          <ArrowLeftIcon class="h-4 w-4" /> Back
        </button>
        <span v-else />
        <button v-if="current.key !== 'review'" type="button" :disabled="!canNext" class="inline-flex items-center gap-1 rounded-lg bg-indigo-600 px-5 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="next">
          {{ current.key === 'intro' ? 'Begin' : 'Continue' }} <ArrowRightIcon class="h-4 w-4" />
        </button>
        <button v-else type="button" :disabled="!allDone || submitting" class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="submit">
          {{ submitting ? 'Submitting…' : 'Submit evaluation' }}
        </button>
      </div>
    </div>
  </StudentPortalLayout>
</template>
