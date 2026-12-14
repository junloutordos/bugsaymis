<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
  AcademicCapIcon, ArrowsPointingInIcon, ArrowsPointingOutIcon, CircleStackIcon, CloudIcon, BoltIcon,
  FolderIcon, MapPinIcon, PauseIcon, PlayIcon, ServerStackIcon, ShieldCheckIcon, ShieldExclamationIcon,
} from '@heroicons/vue/24/outline'
import { useWatchData } from '@/Composables/useWatchData'
import { dotsFor, layout, sourcesFrom } from '@/Utils/cloudFlow'

const props = defineProps({
  data: { type: Object, required: true }, // the live snapshot
  threats: { type: Object, default: null }, // the threat board while the Threats switch is on
})

const { data: cloud, error } = useWatchData(() => route('atlas.watchtower.cloud-flow'), () => ({}), { every: 30000 })

const box = ref(null)
const svg = ref(null)
const width = ref(900)
const full = ref(false)
const playing = ref(!window.matchMedia('(prefers-reduced-motion: reduce)').matches)
const picked = ref('balancer')
let observer = null

onMounted(() => {
  observer = new ResizeObserver(([entry]) => { if (entry.contentRect.width) width.value = Math.max(280, Math.floor(entry.contentRect.width)) })
  observer.observe(box.value)
  if (!playing.value) svg.value.pauseAnimations()
})
const escape = (event) => { if (event.key === 'Escape') full.value = false }
watch(full, (on) => window[on ? 'addEventListener' : 'removeEventListener']('keydown', escape))
onBeforeUnmount(() => { observer?.disconnect(); window.removeEventListener('keydown', escape) })

function toggle() {
  playing.value = !playing.value
  svg.value[playing.value ? 'unpauseAnimations' : 'pauseAnimations']()
}

const sources = computed(() => sourcesFrom(props.data))
const refused = computed(() => props.threats?.totals.requests + props.threats?.totals.signins || 0)
const picture = computed(() => layout(width.value, [...sources.value.map((s) => s.key), ...(refused.value ? ['threat'] : [])]))
const figures = computed(() => (cloud.value?.available ? cloud.value : null))
const number = (value, unit = '') => (value === null || value === undefined ? '—' : `${Number(value).toLocaleString('en-PH', { maximumFractionDigits: 1 })}${unit}`)

const STAGES = {
  cloudflare: { label: 'Cloudflare', hint: 'Shield', icon: ShieldCheckIcon, about: 'Every request passes Cloudflare first, which filters attacks. Atlas has no live figures from it.' },
  balancer: { label: 'Load balancer', hint: 'AWS Singapore', icon: CloudIcon, about: 'Receives the traffic and shares it between the app servers.' },
  app: { label: 'App servers', hint: 'Atlas', icon: ServerStackIcon, about: 'Run Atlas and prepare every page.' },
  database: { label: 'Database', hint: 'MySQL', icon: CircleStackIcon, about: 'Holds the records. Encrypted.' },
  cache: { label: 'Cache', hint: 'Redis', icon: BoltIcon, about: 'Keeps sessions and frequent answers in memory. No live figures.' },
  storage: { label: 'File storage', hint: 'S3', icon: FolderIcon, about: 'Stores uploaded files and documents. No live figures.' },
}
const WORDS = { ok: 'Healthy', warn: 'Under strain', danger: 'Problem', unknown: 'No recent figures' }
const TONES = { ok: 'bg-success-500', warn: 'bg-warning-500', danger: 'bg-danger-500', unknown: 'bg-slate-300' }

const statusOf = (id) => (id in (cloud.value?.status ?? {}) ? (figures.value ? cloud.value.status[id] : 'unknown') : null)
const lineOf = (id) => {
  const f = figures.value
  if (id === 'balancer') return f ? `${number(f.requestsPerMin)} req/min` : '—'
  if (id === 'app') return f ? `CPU ${number(f.appCpu, '%')}` : '—'
  if (id === 'database') return f ? `CPU ${number(f.dbCpu, '%')}` : '—'
  return STAGES[id].hint
}

const nodes = computed(() => Object.entries(picture.value.nodes).map(([id, at]) => {
  if (id === 'source:threat') return { id, at, label: 'Turned away', line: `${refused.value} in the last hour`, icon: ShieldExclamationIcon, status: null, threat: true }
  const source = id.startsWith('source:') ? sources.value.find((s) => `source:${s.key}` === id) : null
  return source
    ? { id, at, label: source.label, line: `${source.people} ${source.people === 1 ? 'person' : 'people'}`, icon: source.campus ? AcademicCapIcon : MapPinIcon, status: null }
    : { id, at, label: STAGES[id].label, line: lineOf(id), icon: STAGES[id].icon, status: statusOf(id) }
}))

const detail = computed(() => {
  const node = nodes.value.find((n) => n.id === picked.value) ?? nodes.value.find((n) => n.id === 'balancer')
  const f = figures.value
  if (node.threat) return { ...node, about: 'Requests and sign-ins that were refused. They travel only as far as the stage that stopped them.', rows: [['Blocked or refused', props.threats.totals.requests], ['Sign-in failures', props.threats.totals.signins]] }
  const source = sources.value.find((s) => `source:${s.key}` === node.id)
  if (source) return { ...node, about: 'People on Atlas from here in the last 30 minutes.', rows: [['People', source.people], ['On a phone or tablet', `${Math.round(source.mobile * 100)}%`]] }
  const rows = !f ? [] : {
    balancer: [['Requests a minute', number(f.requestsPerMin)], ['Slowest 1% answer in', number(f.p99Ms, ' ms')], ['Server errors, last 5 minutes', number(f.errors5xx)]],
    app: [['Processor in use', number(f.appCpu, '%')]],
    database: [['Processor in use', number(f.dbCpu, '%')], ['Open connections', number(f.dbConnections)]],
  }[node.id] ?? []
  return { ...node, about: STAGES[node.id].about, rows }
})

// Dots are a picture of activity, not single requests: more people or requests, more dots.
const dots = computed(() => {
  const total = sources.value.reduce((a, s) => a + s.people, 0)
  const trunk = total ? Math.max(dotsFor(total), Math.min(5, Math.ceil((figures.value?.requestsPerMin ?? 0) / 60))) : 0
  const stopped = refused.value
    ? picture.value.links.filter((l) => ['source:threat>cloudflare', 'cloudflare>balancer', 'balancer>app'].includes(l.id)).flatMap((link) =>
      Array.from({ length: Math.min(3, dotsFor(refused.value)) }, (_, i) => ({ key: `${link.id}:x${i}`, d: link.d, seconds: 2.8, begin: -(i * 2.8) / 3 - 0.45, back: false, phone: false, threat: true })))
    : []
  return stopped.concat(picture.value.links.filter((l) => l.from !== 'source:threat').flatMap((link) => {
    const source = sources.value.find((s) => `source:${s.key}` === link.from)
    const n = source ? dotsFor(source.people) : link.from === 'app' ? Math.min(2, trunk) : trunk
    const seconds = picture.value.vertical ? 1.8 : 2.4
    return Array.from({ length: n }, (_, i) => [
      { key: `${link.id}:q${i}`, d: link.d, seconds, begin: -(i * seconds) / n, back: false, phone: source ? i < Math.round(source.mobile * n) : false },
      // Fewer dots come back than go out, so the two directions can be told apart.
      ...(i % 2 ? [] : [{ key: `${link.id}:a${i}`, d: link.d, seconds: seconds * 1.15, begin: -((i + 0.5) * seconds) / n, back: true, phone: false }]),
    ]).flat()
  }))
})

const headline = computed(() => [
  ['Online now', props.data.counts.online],
  ['Requests a minute', number(figures.value?.requestsPerMin)],
  ['Slowest 1%', number(figures.value?.p99Ms, ' ms')],
  ['Errors, 5 min', number(figures.value?.errors5xx)],
])
</script>

<template>
  <Teleport to="body" :disabled="!full">
    <div class="isolate" :class="full ? 'fixed inset-0 z-[9000] overflow-auto bg-white p-4 sm:p-8' : 'relative'">
      <div class="mb-3 flex flex-wrap items-center gap-x-6 gap-y-2">
        <div v-for="[label, value] in headline" :key="label">
          <p class="text-[11px] font-medium uppercase tracking-wide text-slate-400">{{ label }}</p>
          <p class="text-lg font-semibold tabular-nums text-slate-900">{{ value }}</p>
        </div>
        <div class="ml-auto flex gap-2">
          <button type="button" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-indigo-50" :aria-label="playing ? 'Pause animation' : 'Play animation'" @click="toggle">
            <component :is="playing ? PauseIcon : PlayIcon" class="h-4 w-4" />
          </button>
          <button type="button" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-indigo-50" :aria-label="full ? 'Leave full screen' : 'Full screen'" @click="full = !full">
            <component :is="full ? ArrowsPointingInIcon : ArrowsPointingOutIcon" class="h-4 w-4" />
          </button>
        </div>
      </div>

      <p v-if="error || (cloud && !cloud.available)" class="mb-3 rounded-lg bg-warning-50 px-3 py-2 text-xs text-warning-700">
        Server figures are unavailable right now. This does not mean the servers are down.
      </p>

      <div class="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200 sm:p-4">
        <div ref="box" class="relative w-full" :style="{ height: `${picture.height}px` }">
          <svg ref="svg" class="absolute inset-0 h-full w-full overflow-visible" aria-hidden="true">
            <path v-for="l in picture.links" :key="l.id" :d="l.d" class="fill-none" :class="l.from === 'source:threat' ? 'stroke-danger-500' : 'stroke-indigo-200'" :stroke-dasharray="l.from === 'source:threat' ? '4 6' : null" stroke-width="2" />
            <g v-for="d in dots" :key="d.key">
              <rect v-if="d.phone" x="-3" y="-4.5" width="6" height="9" rx="1.5" class="fill-indigo-600">
                <animateMotion :path="d.d" :dur="`${d.seconds}s`" :begin="`${d.begin}s`" repeatCount="indefinite" />
              </rect>
              <circle v-else :r="d.back ? 2.5 : 4" :class="d.threat ? 'fill-danger-500' : d.back ? 'fill-indigo-300' : 'fill-indigo-500'">
                <animateMotion :path="d.d" :dur="`${d.seconds}s`" :begin="`${d.begin}s`" repeatCount="indefinite" calcMode="linear" keyTimes="0;1" :keyPoints="d.back ? '1;0' : '0;1'" />
              </circle>
            </g>
          </svg>

          <button
            v-for="n in nodes" :key="n.id" type="button"
            class="absolute flex -translate-x-1/2 -translate-y-1/2 items-center gap-2 overflow-hidden rounded-xl bg-white px-2 text-left shadow-sm ring-1 transition hover:shadow-md focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="detail.id === n.id ? 'ring-indigo-500' : n.threat ? 'ring-danger-500' : 'ring-slate-200'"
            :style="{ left: `${n.at.x}px`, top: `${n.at.y}px`, width: `${n.at.w}px`, height: `${n.at.h}px` }"
            :aria-pressed="detail.id === n.id" :title="n.status ? `${n.label}: ${WORDS[n.status]}` : n.label" @click="picked = n.id"
          >
            <span v-if="n.at.w >= 140" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg" :class="n.threat ? 'bg-danger-50 text-danger-600' : 'bg-indigo-50 text-indigo-600'"><component :is="n.icon" class="h-4 w-4" /></span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-xs font-semibold text-slate-900">{{ n.label }}</span>
              <span class="block truncate text-[11px] tabular-nums text-slate-500">{{ n.line }}</span>
            </span>
            <span v-if="n.status" class="absolute right-1.5 top-1.5 h-2 w-2 rounded-full" :class="TONES[n.status]" />
          </button>
        </div>
        <p v-if="!sources.length" class="mt-3 text-center text-sm text-slate-500">No one is on Atlas right now.</p>
      </div>

      <div class="mt-3 rounded-xl bg-white p-4 ring-1 ring-slate-200" aria-live="polite">
        <p class="text-sm font-semibold text-slate-900">{{ detail.label }} <span v-if="detail.status" class="font-normal text-slate-500">· {{ WORDS[detail.status] }}</span></p>
        <p class="text-xs text-slate-500">{{ detail.about }}</p>
        <dl v-if="detail.rows.length" class="mt-2 flex flex-wrap gap-x-8 gap-y-1">
          <div v-for="[label, value] in detail.rows" :key="label"><dt class="text-[11px] text-slate-400">{{ label }}</dt><dd class="text-sm font-medium tabular-nums text-slate-800">{{ value }}</dd></div>
        </dl>
      </div>
      <p class="mt-2 text-[11px] text-slate-400">The moving dots illustrate activity; they are not single requests. Server figures run a minute or two behind.</p>
    </div>
  </Teleport>
</template>
