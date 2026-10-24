// State for the in-page "i" guide: the open/closed panel, a per-session panel cache,
// and three small localStorage stores (step progress, "seen this version", feedback given).
import { reactive, ref } from 'vue'

const KEYS = {
  progress: 'atlas.help.progress.v1',
  seen: 'atlas.help.seen.v1',
  feedback: 'atlas.help.feedback.v1',
}

function load(key) {
  try { return JSON.parse(localStorage.getItem(key) || '{}') || {} } catch { return {} }
}
function save(key, value) {
  try { localStorage.setItem(key, JSON.stringify(value)) } catch { /* private mode / quota */ }
}

const progress = ref(load(KEYS.progress))
const seen = ref(load(KEYS.seen))
const given = ref(load(KEYS.feedback))

export const guide = reactive({
  open: false,
  loading: false,
  error: null,
  panel: null,
  ctx: null,
  tab: 'guide',
})

/** Number of in-layout "i" buttons currently mounted; the floating one shows only when this is 0. */
export const inlineTriggers = ref(0)

const cache = new Map()
let returnFocusTo = null

async function loadPanel(ctx) {
  const key = `${ctx.slug}|${ctx.route ?? ''}`
  if (cache.has(key)) {
    guide.panel = cache.get(key)
    guide.error = null
    return
  }
  guide.loading = true
  guide.error = null
  try {
    const { data } = await window.axios.get(ctx.panelUrl, { params: { page: ctx.route ?? undefined } })
    cache.set(key, data)
    if (guide.ctx?.slug === ctx.slug) guide.panel = data
  } catch {
    guide.panel = null
    guide.error = 'The guide could not be loaded. Check your connection and try again.'
  } finally {
    guide.loading = false
  }
}

export function openGuide(ctx, { focus = true } = {}) {
  if (!ctx) return
  if (focus) returnFocusTo = document.activeElement instanceof HTMLElement ? document.activeElement : null
  guide.ctx = ctx
  guide.open = true
  guide.tab = 'guide'
  markSeen(ctx)
  return loadPanel(ctx)
}

export function closeGuide({ restoreFocus = true } = {}) {
  guide.open = false
  const el = returnFocusTo
  returnFocusTo = null
  if (restoreFocus && el && document.contains(el)) el.focus({ preventScroll: true })
}

export function toggleGuide(ctx) {
  return guide.open ? closeGuide() : openGuide(ctx)
}

/** Re-point an already-open panel at a new page (after an Inertia navigation). */
export function retargetGuide(ctx) {
  if (!guide.open) return
  if (!ctx) return closeGuide()
  const same = guide.ctx?.slug === ctx.slug && guide.ctx?.route === ctx.route
  guide.ctx = ctx
  if (!same) {
    guide.panel = null
    markSeen(ctx)
    loadPanel(ctx)
  }
}

// ── "New / updated" dot ─────────────────────────────────────────────────────
export function hasUnseen(ctx) {
  return !!ctx && seen.value[ctx.slug] !== (ctx.updated ?? '1')
}
function markSeen(ctx) {
  seen.value = { ...seen.value, [ctx.slug]: ctx.updated ?? '1' }
  save(KEYS.seen, seen.value)
}

// ── Step progress (kept per article version, so a rewritten guide starts fresh) ──
export function doneSteps(slug, taskId, version) {
  const entry = progress.value[slug]
  if (!entry || entry.v !== version) return []
  return entry.tasks?.[taskId] ?? []
}
export function toggleStep(slug, taskId, index, version) {
  const entry = progress.value[slug]?.v === version ? progress.value[slug] : { v: version, tasks: {} }
  const set = new Set(entry.tasks[taskId] ?? [])
  set.has(index) ? set.delete(index) : set.add(index)
  progress.value = { ...progress.value, [slug]: { v: version, tasks: { ...entry.tasks, [taskId]: [...set].sort((a, b) => a - b) } } }
  save(KEYS.progress, progress.value)
}
export function setTaskDone(slug, taskId, count, version, done) {
  const entry = progress.value[slug]?.v === version ? progress.value[slug] : { v: version, tasks: {} }
  const steps = done ? Array.from({ length: count }, (_, i) => i) : []
  progress.value = { ...progress.value, [slug]: { v: version, tasks: { ...entry.tasks, [taskId]: steps } } }
  save(KEYS.progress, progress.value)
}

// ── Feedback ────────────────────────────────────────────────────────────────
export function feedbackGiven(ctx) {
  return !!ctx && given.value[ctx.slug] === (ctx.updated ?? '1')
}
export async function sendFeedback(ctx, rating, comment) {
  await window.axios.post(ctx.feedbackUrl, {
    slug: ctx.slug,
    rating,
    comment: comment?.trim() || null,
    route_name: ctx.route ?? null,
  })
  given.value = { ...given.value, [ctx.slug]: ctx.updated ?? '1' }
  save(KEYS.feedback, given.value)
}
