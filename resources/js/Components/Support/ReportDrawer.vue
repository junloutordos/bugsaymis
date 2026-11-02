<script setup>
// "Help & Report": a guided slide-over (bottom sheet on phones) that checks whether something really broke
// before it can become a bug report. Visual language follows ConnectionBanner: flat solid status strip,
// one icon + one plain sentence + one pill action, 200/150ms ease, motion-reduce honoured.
import { computed, nextTick, ref, watch } from 'vue'
import axios from 'axios'
import { usePage } from '@inertiajs/vue3'
import {
  ArrowPathIcon, BookOpenIcon, BugAntIcon, CheckCircleIcon, ChevronRightIcon, ExclamationTriangleIcon, LockClosedIcon,
  PencilSquareIcon, PhotoIcon, SignalSlashIcon, UserGroupIcon, XMarkIcon, QuestionMarkCircleIcon,
} from '@heroicons/vue/24/outline'
import AutoCheckList from '@/Components/Support/AutoCheckList.vue'
import ReportTimeline from '@/Components/Support/ReportTimeline.vue'
import { closeReport, reportDrawer } from '@/Composables/useReportDrawer'
import { useActivityRecorder } from '@/Composables/useActivityRecorder'
import { useConnectionStatus } from '@/Composables/useConnectionStatus'

const page = usePage()
const { getActivity } = useActivityRecorder()
const { status: connection, checking, retryNow } = useConnectionStatus()

const signedIn = computed(() => !!page.props.auth?.user)
const offline = computed(() => connection.value === 'offline')

// ── state ────────────────────────────────────────────────────────────────
const step = ref('choose') // choose | checking | result | howto | access | data | form | sent
const choice = ref(null)
const evidence = ref(null)
const mode = ref('bug') // what the form will submit: bug | help_request
const rows = ref([])
const revealed = ref(0)
const loading = ref(false)
const joined = ref(false)
const distinct = ref(false)
const sentNo = ref('')
const sentMessage = ref('')
const submitError = ref('')
const errors = ref({})
const panelEl = ref(null)
const headingEl = ref(null)
const form = ref({ doing: '', expected: '', happened: '', description: '', screenshot_b64: null })
const query = ref('')
const hits = ref([])
const searching = ref(false)

const CHOICES = [
  { id: 'error', title: 'I got an error or the page broke', hint: 'A message appeared, or something stopped working', icon: BugAntIcon },
  { id: 'howto', title: "I don't know how to do something", hint: 'Find the steps in the Help Center', icon: BookOpenIcon },
  { id: 'access', title: "I can't see a page or button", hint: 'It might be an access question', icon: LockClosedIcon },
  { id: 'data', title: 'My information is wrong', hint: 'A record, name, grade or balance looks incorrect', icon: PencilSquareIcon },
]

const STARTERS = ['I was saving something', 'I was opening a page', 'I was uploading a file', 'I was printing or downloading']

// ── derived ──────────────────────────────────────────────────────────────
const isBug = computed(() => ['server_confirmed', 'client_captured'].includes(evidence.value?.level))
const answer = computed(() => evidence.value?.plain_answer ?? null)
const openMatch = computed(() => (isBug.value ? evidence.value?.open_match ?? null : null))
const pageTitle = computed(() => (document.title || 'this page').replace(/\s*-\s*Atlas\s*$/i, '').slice(0, 80))
const reduceMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

const words = (t) => t.trim().split(/\s+/).filter(Boolean).length
const composed = computed(() => {
  if (mode.value === 'bug') return form.value.description.trim()
  const f = form.value
  return [f.doing.trim() && `I was trying to: ${f.doing.trim()}`, f.expected.trim() && `I expected: ${f.expected.trim()}`, f.happened.trim() && `What happened: ${f.happened.trim()}`]
    .filter(Boolean).join('\n')
})
const descriptionValid = computed(() => composed.value.length >= 15 && words(composed.value) >= 3
  && (mode.value === 'bug' || (form.value.doing.trim() && form.value.happened.trim())))
const hint = computed(() => {
  if (descriptionValid.value || !composed.value) return ''
  return mode.value === 'bug'
    ? 'Write one short sentence about what you were doing (at least 3 words).'
    : 'Tell us what you were trying to do and what happened.'
})

const sentEvents = computed(() => {
  const at = new Date().toISOString()
  return [{ type: 'received', created_at: at }, ...(evidence.value?.level === 'server_confirmed' && mode.value === 'bug' ? [{ type: 'verified', created_at: at }] : [])]
})

const strip = computed(() => {
  if (offline.value) return { tone: 'bg-red-600', icon: SignalSlashIcon, text: "No connection. Sending is paused until it returns.", retry: true }
  if (step.value === 'sent') return { tone: 'bg-emerald-600', icon: CheckCircleIcon, text: joined.value ? "You're on the list. We'll keep you posted." : "Sent. We're on it." }
  if (step.value === 'result' || step.value === 'form') {
    if (isBug.value) return { tone: 'bg-red-600', icon: ExclamationTriangleIcon, text: 'We found a problem on our side.' }
    if (answer.value) return { tone: 'bg-amber-600', icon: ExclamationTriangleIcon, text: 'This one needs a small fix from you.' }
  }
  return null
})

// ── lifecycle ────────────────────────────────────────────────────────────
function reset() {
  step.value = 'choose'; choice.value = null; evidence.value = null; mode.value = 'bug'; rows.value = []; revealed.value = 0
  loading.value = false; joined.value = false; distinct.value = false; sentNo.value = ''; sentMessage.value = ''; submitError.value = ''; errors.value = {}
  form.value = { doing: '', expected: '', happened: '', description: '', screenshot_b64: null }
  query.value = ''; hits.value = []
}

watch(() => reportDrawer.open, async (open) => {
  document.body.classList.toggle('overflow-hidden', open)
  if (!open) return
  reset()
  if (reportDrawer.context || reportDrawer.prefill) { choice.value = 'error'; runCheck() }
  await nextTick()
  headingEl.value?.focus({ preventScroll: true })
})

function pick(id) {
  choice.value = id
  if (id === 'error') runCheck()
  else step.value = id
}

async function runCheck() {
  step.value = 'checking'
  evidence.value = null
  revealed.value = 0
  const lookPending = 'Looking for a problem on our side…'
  rows.value = [
    { id: 'conn', pending: 'Checking your connection…', label: offline.value ? 'Your connection is down' : 'Your connection is working', state: offline.value ? 'bad' : 'ok' },
    { id: 'session', pending: 'Checking you are signed in…', label: "You're signed in", state: 'ok' },
    { id: 'server', pending: lookPending, label: 'No problem found on our side', state: 'ok' },
  ]
  try {
    const { data } = await axios.post(route('error-reports.evaluate'), { activity: getActivity(), reference: reportDrawer.context?.reference ?? null })
    evidence.value = data
    const found = (data.findings ?? []).map((f, i) => ({ id: `f${i}`, pending: lookPending, label: f.text, state: f.ok ? 'ok' : 'bad' }))
    const expired = data.kind === 'session'
    rows.value = [rows.value[0], { ...rows.value[1], label: expired ? 'Your session has expired' : "You're signed in", state: expired ? 'bad' : 'ok' }, ...found]
  } catch {
    // Never block the person: fall back to a plain help request.
    evidence.value = null
    mode.value = 'help_request'
    rows.value = rows.value.slice(0, 2)
  }
  await reveal()
  if (evidence.value) step.value = 'result'
  else step.value = 'form'
}

async function reveal() {
  for (let i = 1; i <= rows.value.length; i++) {
    revealed.value = i
    if (!reduceMotion()) await new Promise((r) => setTimeout(r, 280))
  }
  if (!reduceMotion()) await new Promise((r) => setTimeout(r, 250))
}

function continueFromResult() {
  // Coming from "Other people hit this too" means the person says theirs is a different problem.
  distinct.value = !!openMatch.value
  mode.value = isBug.value ? 'bug' : 'help_request'
  step.value = 'form'
}
function needHelp() {
  mode.value = 'help_request'
  step.value = 'form'
}

async function meToo() {
  loading.value = true
  try {
    const rowsIdx = openMatch.value
    const { data } = await axios.post(route('error-reports.me-too', { errorReport: rowsIdx.id }))
    joined.value = true
    sentNo.value = rowsIdx.report_no
    sentMessage.value = `${data.affected_count} people have reported ${rowsIdx.report_no}. We'll tell you when it is fixed.`
    step.value = 'sent'
  } catch (e) {
    submitError.value = e.response?.data?.message ?? 'Something went wrong. Please try again.'
  } finally {
    loading.value = false
  }
}

let searchSeq = 0
let searchTimer = null
function onSearch() {
  clearTimeout(searchTimer)
  const q = query.value.trim()
  if (q.length < 2) { hits.value = []; return }
  searchTimer = setTimeout(async () => {
    const mine = ++searchSeq
    searching.value = true
    try {
      const { data } = await axios.get(route('docs.search'), { params: { q } })
      if (mine === searchSeq) hits.value = data.results ?? []
    } catch { if (mine === searchSeq) hits.value = [] } finally { if (mine === searchSeq) searching.value = false }
  }, 250)
}

// ── screenshot (base64 JSON only — Cloudflare blocks multipart) ──────────
function readFile(file) {
  if (!file || !file.type.startsWith('image/')) return
  if (file.size > 5 * 1024 * 1024) { errors.value.screenshot_b64 = 'Screenshot must be under 5 MB.'; return }
  errors.value.screenshot_b64 = null
  const reader = new FileReader()
  reader.onload = (e) => { form.value.screenshot_b64 = e.target.result }
  reader.readAsDataURL(file)
}

function detectBrowser() {
  const ua = navigator.userAgent
  const browser = ua.includes('Edg') ? 'Edge' : ua.includes('Firefox') ? 'Firefox' : ua.includes('Chrome') ? 'Chrome' : ua.includes('Safari') ? 'Safari' : 'Unknown'
  const os = ua.includes('Windows') ? 'Windows' : ua.includes('Android') ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : ua.includes('Mac') ? 'macOS' : ua.includes('Linux') ? 'Linux' : 'Unknown'
  return { browser, os, viewport: `${window.innerWidth}×${window.innerHeight}`, user_agent: ua.slice(0, 200) }
}

const titleFor = () => {
  if (reportDrawer.prefill?.title) return reportDrawer.prefill.title.slice(0, 255)
  const label = { error: 'Problem on', howto: 'Question about', access: 'Access question on', data: 'Incorrect information on' }[choice.value] ?? 'Help with'
  return `${label} ${pageTitle.value}`.slice(0, 255)
}

async function submit() {
  submitError.value = ''
  errors.value = {}
  if (!descriptionValid.value || offline.value) return
  loading.value = true
  const ctx = reportDrawer.context
  try {
    const { data } = await axios.post(route('error-reports.store'), {
      title: titleFor(),
      description: composed.value,
      kind: mode.value,
      page_url: window.location.href,
      browser_info: detectBrowser(),
      activity: getActivity(),
      reference: ctx?.reference ?? null,
      distinct: distinct.value,
      error_context: ctx ? { status: ctx.status ?? null, code: ctx.code ?? null, title: ctx.title ?? null, message: ctx.message ?? null, reference: ctx.reference ?? null } : null,
      screenshot_b64: form.value.screenshot_b64,
    })
    joined.value = !!data.duplicate
    sentNo.value = data.report_no ?? (data.message ?? '').match(/ERR-\d{4}-\d{4}/)?.[0] ?? ''
    sentMessage.value = data.duplicate ? (data.message ?? '') : ''
    step.value = 'sent'
  } catch (e) {
    const res = e.response
    if (res?.status === 422 && res.data?.kind) {
      // The server found no error on our side after all (for example the record aged out while the form was open).
      if (res.data.plain_answer) {
        evidence.value = { level: 'user_described', kind: res.data.kind, plain_answer: res.data.plain_answer, findings: [] }
        step.value = 'result'
      } else {
        // Never leave the person stuck: keep what they typed and send it as a help request instead.
        form.value.doing = form.value.doing || 'Report a problem'
        form.value.happened = form.value.happened || form.value.description
        mode.value = 'help_request'
        submitError.value = res.data.message ?? ''
      }
    } else if (res?.status === 422) {
      errors.value = res.data?.errors ?? {}
      submitError.value = res.data?.message && !res.data?.errors ? res.data.message : ''
    } else {
      submitError.value = 'Something went wrong. Please try again, or ask the MIS team directly.'
    }
  } finally {
    loading.value = false
  }
}

// ── a11y: Esc closes, Tab stays inside ───────────────────────────────────
function onKeydown(e) {
  if (e.key === 'Escape') { e.preventDefault(); closeReport(); return }
  if (e.key !== 'Tab' || !panelEl.value) return
  const nodes = [...panelEl.value.querySelectorAll('a[href],button:not([disabled]),textarea,input,[tabindex]:not([tabindex="-1"])')].filter((n) => n.offsetParent !== null)
  if (!nodes.length) return
  const first = nodes[0]; const last = nodes[nodes.length - 1]
  if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
}
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
      leave-to-class="opacity-0"
    >
      <div v-if="reportDrawer.open" class="fixed inset-0 z-[8998] bg-slate-900/40 print:hidden" aria-hidden="true" @click="closeReport"></div>
    </Transition>

    <Transition
      enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
      enter-from-class="translate-y-full opacity-0 sm:translate-y-0 sm:translate-x-full"
      leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
      leave-to-class="translate-y-full opacity-0 sm:translate-y-0 sm:translate-x-full"
    >
      <div
        v-if="reportDrawer.open"
        ref="panelEl"
        role="dialog"
        aria-modal="true"
        aria-labelledby="report-drawer-title"
        class="fixed inset-x-0 bottom-0 z-[8999] flex max-h-[92vh] flex-col overflow-hidden rounded-t-2xl bg-white shadow-xl print:hidden sm:inset-y-0 sm:left-auto sm:right-0 sm:max-h-none sm:w-[30rem] sm:rounded-none"
        @keydown="onKeydown"
      >
        <!-- header -->
        <header class="flex items-start justify-between gap-3 border-b border-slate-200 px-5 py-4">
          <div class="flex min-w-0 items-center gap-3">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><QuestionMarkCircleIcon class="h-5 w-5" /></span>
            <div class="min-w-0">
              <h2 id="report-drawer-title" ref="headingEl" tabindex="-1" class="text-base font-semibold text-slate-800 focus:outline-none">Help &amp; Report</h2>
              <p class="text-xs text-slate-500">We check first, then tell the right people.</p>
            </div>
          </div>
          <button type="button" class="-mr-1 flex h-10 w-10 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-50 hover:text-slate-600 sm:h-8 sm:w-8" aria-label="Close" @click="closeReport">
            <XMarkIcon class="h-5 w-5" />
          </button>
        </header>

        <!-- status strip (same anatomy as the connection banner) -->
        <Transition
          enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
          enter-from-class="-translate-y-2 opacity-0"
          leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
          leave-to-class="-translate-y-2 opacity-0"
        >
          <div v-if="strip" :key="strip.text" role="status" aria-live="polite" class="flex items-center gap-3 px-5 py-2 text-sm font-medium text-white" :class="strip.tone">
            <component :is="strip.icon" class="h-5 w-5 shrink-0" />
            <span class="min-w-0 flex-1">{{ strip.text }}</span>
            <button v-if="strip.retry" type="button" class="inline-flex shrink-0 items-center gap-1 rounded-md bg-white/15 px-2.5 py-1 text-xs font-semibold hover:bg-white/25 disabled:opacity-60" :disabled="checking" @click="retryNow">
              <ArrowPathIcon class="h-4 w-4" :class="checking && 'animate-spin motion-reduce:animate-none'" /> Retry now
            </button>
          </div>
        </Transition>

        <!-- body -->
        <div class="min-h-0 flex-1 overflow-y-auto px-5 py-5">
          <p v-if="!signedIn" class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">Please sign in first so we know who to reply to.</p>

          <!-- 1. choose -->
          <div v-else-if="step === 'choose'" class="space-y-3">
            <p class="text-sm font-medium text-slate-700">What is going on?</p>
            <button v-for="c in CHOICES" :key="c.id" type="button" class="group flex min-h-[64px] w-full items-center gap-3 rounded-xl border border-slate-200 bg-white p-3.5 text-left transition-colors hover:border-indigo-300 hover:bg-indigo-50/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="pick(c.id)">
              <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-slate-50 text-slate-500 group-hover:bg-indigo-50 group-hover:text-indigo-600"><component :is="c.icon" class="h-5 w-5" /></span>
              <span class="min-w-0 flex-1"><span class="block text-sm font-medium text-slate-800">{{ c.title }}</span><span class="block text-xs text-slate-500">{{ c.hint }}</span></span>
              <ChevronRightIcon class="h-4 w-4 shrink-0 text-slate-300 group-hover:text-indigo-500" />
            </button>
          </div>

          <!-- 2. auto-check -->
          <div v-else-if="step === 'checking'" class="space-y-3">
            <p class="text-sm font-medium text-slate-700">Checking what happened…</p>
            <AutoCheckList :rows="rows" :revealed="revealed" />
          </div>

          <!-- 3. result -->
          <div v-else-if="step === 'result'" class="space-y-4">
            <AutoCheckList :rows="rows" :revealed="rows.length" />

            <div v-if="openMatch" class="rounded-xl border border-slate-200 p-4">
              <p class="flex items-center gap-2 text-sm font-semibold text-slate-800"><UserGroupIcon class="h-5 w-5 text-indigo-600" /> Other people hit this too</p>
              <p class="mt-1 text-sm text-slate-600">{{ openMatch.affected_count }} {{ openMatch.affected_count === 1 ? 'person has' : 'people have' }} reported <span class="font-mono font-semibold text-indigo-600">{{ openMatch.report_no }}</span>, and MIS is on it. Join that report and we'll tell you when it is fixed.</p>
            </div>

            <div v-else-if="isBug" class="rounded-xl border border-slate-200 p-4">
              <p class="text-sm font-semibold text-slate-800">We recorded the problem.</p>
              <p class="mt-1 text-sm text-slate-600">Add one sentence about what you were doing so MIS can fix it faster.</p>
            </div>

            <div v-else-if="answer" class="rounded-xl border border-slate-200 p-4">
              <p class="text-sm font-semibold text-slate-800">{{ answer.title }}</p>
              <p class="mt-1 text-sm text-slate-600">{{ answer.body }}</p>
              <ul class="mt-3 space-y-1.5">
                <li v-for="(s, i) in answer.steps" :key="i" class="flex gap-2 text-sm text-slate-700"><span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>{{ s }}</li>
              </ul>
            </div>

            <div v-else class="rounded-xl border border-slate-200 p-4">
              <p class="text-sm font-semibold text-slate-800">We didn't find an error on our side.</p>
              <p class="mt-1 text-sm text-slate-600">Tell us what happened and the MIS team will help you.</p>
            </div>
            <p v-if="submitError" class="text-sm text-red-600" role="alert">{{ submitError }}</p>
          </div>

          <!-- how-to -->
          <div v-else-if="step === 'howto'" class="space-y-4">
            <p class="text-sm font-medium text-slate-700">Search the Help Center</p>
            <input v-model="query" type="search" class="app-input" placeholder="e.g. how to file a leave" @input="onSearch" />
            <p v-if="searching" class="text-sm text-slate-500">Searching…</p>
            <ul v-if="hits.length" class="divide-y divide-slate-100 rounded-xl border border-slate-200">
              <li v-for="h in hits" :key="h.slug"><a :href="route('docs.show', h.slug)" target="_blank" rel="noopener" class="flex items-center justify-between gap-2 px-3.5 py-3 text-sm text-slate-700 hover:bg-slate-50">{{ h.title }}<ChevronRightIcon class="h-4 w-4 text-slate-300" /></a></li>
            </ul>
            <p v-else-if="query.trim().length >= 2 && !searching" class="text-sm text-slate-500">No guide matches that yet.</p>
            <p class="text-xs text-slate-500">Need something the system can't do yet? <a :href="route('software-requests.create')" class="font-medium text-indigo-600 hover:underline">Request a feature</a>.</p>
          </div>

          <!-- access -->
          <div v-else-if="step === 'access'" class="space-y-3 rounded-xl border border-slate-200 p-4">
            <p class="text-sm font-semibold text-slate-800">Pages and buttons depend on your role</p>
            <p class="text-sm text-slate-600">Atlas only shows what your account is allowed to use. If you need more access:</p>
            <ul class="space-y-1.5 text-sm text-slate-700">
              <li class="flex gap-2"><span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>Ask your Division Chief to confirm you should have it.</li>
              <li class="flex gap-2"><span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>Then send it to HR or MIS to set up.</li>
            </ul>
          </div>

          <!-- data -->
          <div v-else-if="step === 'data'" class="space-y-3 rounded-xl border border-slate-200 p-4">
            <p class="text-sm font-semibold text-slate-800">The office that owns the record fixes it</p>
            <ul class="space-y-1.5 text-sm text-slate-700">
              <li class="flex gap-2"><span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>Employee details, leave credits, DTR: Human Resource.</li>
              <li class="flex gap-2"><span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>Student records and grades: Registrar or the class adviser.</li>
              <li class="flex gap-2"><span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>Anything else: tell us and we'll route it.</li>
            </ul>
          </div>

          <!-- 4. form -->
          <div v-else-if="step === 'form'" class="space-y-4">
            <template v-if="mode === 'bug'">
              <div>
                <label for="rd-desc" class="app-label">What were you doing? <span class="text-red-500">*</span></label>
                <div class="mb-2 flex flex-wrap gap-1.5">
                  <button v-for="s in STARTERS" :key="s" type="button" class="min-h-[32px] rounded-full border border-slate-200 px-3 text-xs text-slate-600 hover:border-indigo-300 hover:text-indigo-700" @click="form.description = form.description ? form.description : s + '. '">{{ s }}</button>
                </div>
                <textarea id="rd-desc" v-model="form.description" rows="4" maxlength="5000" class="app-input resize-none" placeholder="e.g. I pressed Submit on the leave form and nothing happened."></textarea>
              </div>
            </template>
            <template v-else>
              <div><label for="rd-doing" class="app-label">What were you trying to do? <span class="text-red-500">*</span></label><input id="rd-doing" v-model="form.doing" type="text" maxlength="500" class="app-input" placeholder="e.g. File a leave for next Monday" /></div>
              <div><label for="rd-expected" class="app-label">What did you expect to happen?</label><input id="rd-expected" v-model="form.expected" type="text" maxlength="500" class="app-input" placeholder="e.g. It would be sent to my Division Chief" /></div>
              <div><label for="rd-happened" class="app-label">What happened instead? <span class="text-red-500">*</span></label><textarea id="rd-happened" v-model="form.happened" rows="3" maxlength="2000" class="app-input resize-none" placeholder="e.g. The button did nothing"></textarea></div>
            </template>
            <p v-if="hint" class="text-xs text-slate-500">{{ hint }}</p>
            <p v-if="errors.description" class="text-xs text-red-600">{{ Array.isArray(errors.description) ? errors.description[0] : errors.description }}</p>

            <div>
              <label class="app-label">Screenshot <span class="text-slate-400">(optional)</span></label>
              <label v-if="!form.screenshot_b64" class="flex min-h-[64px] cursor-pointer flex-col items-center justify-center rounded-xl border border-dashed border-slate-300 p-3 text-center hover:border-indigo-300 hover:bg-indigo-50/30" @dragover.prevent @drop.prevent="readFile($event.dataTransfer.files[0])">
                <PhotoIcon class="h-6 w-6 text-slate-300" />
                <span class="text-xs text-slate-500">Tap or drag a picture here (max 5 MB)</span>
                <input type="file" accept="image/*" class="sr-only" @change="readFile($event.target.files[0])" />
              </label>
              <div v-else class="relative">
                <img :src="form.screenshot_b64" alt="Screenshot preview" class="max-h-44 w-full rounded-xl border border-slate-200 bg-slate-50 object-contain" />
                <button type="button" class="absolute right-2 top-2 flex h-8 w-8 items-center justify-center rounded-full bg-white/90 text-slate-500 shadow hover:text-red-600" aria-label="Remove screenshot" @click="form.screenshot_b64 = null"><XMarkIcon class="h-4 w-4" /></button>
              </div>
              <p v-if="errors.screenshot_b64" class="mt-1 text-xs text-red-600">{{ errors.screenshot_b64 }}</p>
            </div>

            <details class="rounded-xl border border-slate-200 px-3.5 py-2.5 text-xs text-slate-500">
              <summary class="cursor-pointer font-medium text-slate-600">What we send with this</summary>
              <p class="mt-2">The page you are on, your browser, and your last few clicks and page loads. Nothing you typed is included.</p>
            </details>
            <p v-if="submitError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-600" role="alert">{{ submitError }}</p>
          </div>

          <!-- 5. sent -->
          <div v-else-if="step === 'sent'" class="space-y-5 text-center">
            <CheckCircleIcon class="mx-auto h-14 w-14 text-emerald-500" />
            <div>
              <p class="text-base font-semibold text-slate-800">{{ joined ? 'You joined an existing report' : 'Report sent' }}</p>
              <p v-if="sentNo" class="mt-1 text-xs text-slate-500">Reference <span class="font-mono font-semibold text-indigo-600">{{ sentNo }}</span></p>
              <p class="mx-auto mt-2 max-w-xs text-sm text-slate-600">{{ sentMessage || "The MIS team will look into it. We will tell you here and by email when it moves." }}</p>
            </div>
            <div class="mx-auto max-w-[14rem] text-left"><ReportTimeline :events="sentEvents" status="open" :kind="mode" :evidence="evidence?.level" /></div>
          </div>
        </div>

        <!-- footer actions -->
        <footer v-if="signedIn" class="flex items-center justify-end gap-2 border-t border-slate-200 bg-white px-5 py-3">
          <template v-if="step === 'choose' || step === 'checking'">
            <button type="button" class="min-h-[40px] rounded-lg px-4 text-sm text-slate-600 hover:text-slate-800" @click="closeReport">Cancel</button>
          </template>
          <template v-else-if="step === 'result'">
            <template v-if="openMatch">
              <button type="button" class="min-h-[40px] rounded-lg px-4 text-sm text-slate-600 hover:text-slate-800" @click="continueFromResult">This is different</button>
              <button type="button" class="inline-flex min-h-[40px] items-center gap-2 rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" :disabled="loading || offline" @click="meToo"><ArrowPathIcon v-if="loading" class="h-4 w-4 animate-spin motion-reduce:animate-none" /> Me too, keep me posted</button>
            </template>
            <template v-else-if="isBug">
              <button type="button" class="inline-flex min-h-[40px] items-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700" @click="continueFromResult">Continue</button>
            </template>
            <template v-else-if="answer">
              <button type="button" class="min-h-[40px] rounded-lg px-4 text-sm text-slate-600 hover:text-slate-800" @click="needHelp">I still need help</button>
              <button type="button" class="inline-flex min-h-[40px] items-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700" @click="closeReport">That solved it</button>
            </template>
            <template v-else>
              <button type="button" class="inline-flex min-h-[40px] items-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700" @click="needHelp">Tell MIS what happened</button>
            </template>
          </template>
          <template v-else-if="step === 'howto' || step === 'access' || step === 'data'">
            <button type="button" class="min-h-[40px] rounded-lg px-4 text-sm text-slate-600 hover:text-slate-800" @click="step = 'choose'">Back</button>
            <button type="button" class="inline-flex min-h-[40px] items-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700" @click="needHelp">I still need help</button>
          </template>
          <template v-else-if="step === 'form'">
            <button type="button" class="min-h-[40px] rounded-lg px-4 text-sm text-slate-600 hover:text-slate-800" @click="closeReport">Cancel</button>
            <button type="button" class="inline-flex min-h-[40px] items-center gap-2 rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" :disabled="loading || !descriptionValid || offline" @click="submit">
              <ArrowPathIcon v-if="loading" class="h-4 w-4 animate-spin motion-reduce:animate-none" />{{ loading ? 'Sending…' : mode === 'bug' ? 'Send report' : 'Send to MIS' }}
            </button>
          </template>
          <template v-else-if="step === 'sent'">
            <a :href="route('error-reports.my')" class="inline-flex min-h-[40px] items-center rounded-lg px-4 text-sm text-slate-600 hover:text-slate-800">View my reports</a>
            <button type="button" class="inline-flex min-h-[40px] items-center rounded-lg bg-indigo-600 px-4 text-sm font-medium text-white hover:bg-indigo-700" @click="closeReport">Done</button>
          </template>
        </footer>
      </div>
    </Transition>
  </Teleport>
</template>
