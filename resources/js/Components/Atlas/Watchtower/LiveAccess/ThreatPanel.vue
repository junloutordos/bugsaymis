<script setup>
import { computed, ref } from 'vue'
import { ShieldCheckIcon, ShieldExclamationIcon } from '@heroicons/vue/24/outline'
import { countryName, timeAgo } from './format'
import { LEVELS, SEVERITY_COLOURS, describe } from '@/Utils/threats'

const props = defineProps({
  board: { type: Object, default: null },
  error: { type: String, default: null },
})

const level = computed(() => LEVELS[props.board?.level] ?? LEVELS.unknown)
const stats = computed(() => [
  ['Blocked or refused', props.board?.totals.requests],
  ['Sign-in failures', props.board?.totals.signins],
  ['Source addresses', props.board?.totals.addresses],
  ['AWS alerts, 7 days', props.board?.sources.aws ? props.board.totals.findings : '—'],
])
const peak = computed(() => Math.max(1, ...(props.board?.timeline ?? [])))
const SOURCES = { logs: 'Web server', signins: 'Sign-ins', aws: 'AWS GuardDuty' }

const SHOWN = 4
const all = ref(false)
const events = computed(() => (all.value ? props.board?.events : props.board?.events.slice(0, SHOWN)) ?? [])
const where = (e) => (e.campus ? 'Campus network' : e.country ? countryName(e.country) : 'Location unknown')
</script>

<template>
  <section class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200" aria-label="Threat signals">
    <!-- theme-ok: fixed navy in both themes: hex, so night mode's colour remap leaves it alone. -->
    <header class="bg-[#0A2A5E] p-5 text-[#FFFFFF] sm:p-6">
      <p v-if="error" class="text-sm">{{ error }}</p>
      <p v-else-if="!board" class="text-sm text-[#BADFFE]">Reading threat signals…</p> <!-- theme-ok -->
      <div v-else class="flex flex-col gap-5 lg:flex-row lg:items-center">
        <div class="flex items-center gap-4">
          <span class="relative flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl" :style="{ background: `${level.colour}26`, color: level.colour }">
            <span v-if="board.level === 'alert'" class="absolute inset-0 rounded-2xl opacity-40 motion-safe:animate-ping" :style="{ background: level.colour }" />
            <component :is="board.level === 'quiet' ? ShieldCheckIcon : ShieldExclamationIcon" class="relative h-8 w-8" />
          </span>
          <div>
            <p class="text-2xl font-semibold leading-tight" :style="{ color: level.colour }">{{ level.word }}</p>
            <p class="text-sm text-[#BADFFE]">{{ level.line }}</p> <!-- theme-ok -->
          </div>
        </div>
        <dl class="grid flex-1 grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-4 lg:justify-items-end">
          <div v-for="[label, value] in stats" :key="label">
            <dt class="text-[11px] uppercase tracking-wide text-[#84C8FB]">{{ label }}</dt> <!-- theme-ok -->
            <dd class="text-2xl font-semibold tabular-nums">{{ value ?? '—' }}</dd>
          </div>
        </dl>
      </div>

      <template v-if="board">
        <div class="mt-5 flex h-10 items-end gap-1" role="img" :aria-label="`Signals over the last hour: ${board.timeline.join(', ')}`">
          <span v-for="(n, i) in board.timeline" :key="i" class="flex-1 rounded-sm" :class="n ? 'bg-[#3FA8F6]' : 'bg-[#FFFFFF1A]'" :style="{ height: n ? `${Math.max(12, (n / peak) * 100)}%` : '4px' }" :title="`${n} signals`" /> <!-- theme-ok -->
        </div>
        <div class="mt-1 flex justify-between text-[10px] text-[#84C8FB]"><span>60 min ago</span><span>now</span></div> <!-- theme-ok -->
        <div class="mt-3 flex flex-wrap gap-2">
          <span v-for="(ok, key) in board.sources" :key="key" class="inline-flex items-center gap-1.5 rounded-full bg-[#FFFFFF14] px-2.5 py-1 text-[11px]"> <!-- theme-ok -->
            <span class="h-1.5 w-1.5 rounded-full" :class="ok ? 'bg-[#34D399]' : 'bg-[#FBBF24]'" />{{ SOURCES[key] }}{{ ok ? '' : ': not readable' }}
          </span>
        </div>
      </template>
    </header>

    <template v-if="board">
      <ul v-if="board.findings.length" class="divide-y divide-slate-100 border-b border-slate-100">
        <li v-for="(f, i) in board.findings" :key="`f${i}`" class="flex gap-3 px-5 py-3">
          <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full" :style="{ background: SEVERITY_COLOURS[f.severity] }" />
          <div class="min-w-0">
            <p class="text-sm font-medium text-slate-900">{{ f.title }}</p>
            <p class="truncate text-xs text-slate-500">AWS GuardDuty · {{ f.type }} · seen {{ f.count }}×<span v-if="f.at"> · {{ timeAgo(f.at) }}</span></p>
          </div>
        </li>
      </ul>

      <p v-if="!board.events.length" class="px-5 py-6 text-center text-sm text-slate-500">No refused requests or sign-in failures in the last hour.</p>
      <ul v-else class="divide-y divide-slate-100">
        <li v-for="(e, i) in events" :key="i" class="flex items-start gap-3 px-5 py-3 hover:bg-slate-50 sm:items-center sm:gap-4">
          <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full sm:mt-0" :style="{ background: SEVERITY_COLOURS[e.severity] }" :title="e.severity" />
          <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-slate-900 sm:truncate">{{ describe(e.type).title }}<span v-if="e.count > 1" class="ml-1 tabular-nums text-slate-500">×{{ e.count }}</span></p>
            <p class="break-words text-xs text-slate-500 sm:truncate">{{ [e.who, e.ip, where(e), e.path].filter(Boolean).join(' · ') }}</p>
            <p class="text-[11px] text-slate-400 sm:hidden">{{ describe(e.type).action }} · {{ timeAgo(e.at) }}</p>
          </div>
          <span class="hidden shrink-0 rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-medium text-slate-600 sm:inline">{{ describe(e.type).action }}</span>
          <span class="hidden w-16 shrink-0 text-right text-[11px] tabular-nums text-slate-400 sm:inline">{{ timeAgo(e.at) }}</span>
        </li>
      </ul>
      <button v-if="board.events.length > SHOWN" type="button" class="w-full border-t border-slate-100 py-2.5 text-xs font-medium text-indigo-600 hover:bg-slate-50" @click="all = !all">
        {{ all ? 'Show fewer' : `Show all ${board.events.length}` }}
      </button>
    </template>
  </section>
</template>
