<script setup>
// Three-stage signature stepper (Coordinator → ACIDAA → CID Chief) shared by the WAT page and the Approvals Inbox.
import { computed } from 'vue'
import { CheckIcon, MinusSmallIcon } from '@heroicons/vue/24/solid'
import { ShieldCheckIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  // [{ key, label, position, name, at, state: done|current|pending|skipped, note, verify_token }]
  steps: { type: Array, default: () => [] },
  verifyUrl: { type: Function, default: null },
})

const initials = n => (n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()
const when = iso => iso
  ? new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
  : ''

// width of the filled part of the rail, as a percentage between the first and last step centre
const progress = computed(() => {
  const n = props.steps.length
  if (n < 2) return 0
  const lastDone = props.steps.reduce((acc, s, i) => (s.state === 'done' ? i : acc), -1)
  const current = props.steps.findIndex(s => s.state === 'current')
  const reach = current > -1 ? current - 0.5 : lastDone
  return Math.max(0, Math.min(100, (reach / (n - 1)) * 100))
})
</script>

<template>
  <ol class="relative grid gap-4 sm:gap-2" :style="{ gridTemplateColumns: `repeat(${steps.length}, minmax(0, 1fr))` }">
    <!-- rail -->
    <span class="pointer-events-none absolute top-5 hidden h-0.5 rounded-full bg-slate-200 sm:block"
      :style="{ left: `calc(100% / ${steps.length * 2})`, right: `calc(100% / ${steps.length * 2})` }">
      <span class="block h-full rounded-full bg-gradient-to-r from-emerald-400 to-emerald-500 transition-all duration-700 ease-out" :style="{ width: progress + '%' }" />
    </span>

    <li v-for="s in steps" :key="s.key" class="relative flex flex-col items-center text-center">
      <!-- node -->
      <span class="relative z-10 flex h-10 w-10 items-center justify-center">
        <span v-if="s.state === 'current'" class="absolute inset-0 animate-ping rounded-full bg-indigo-400/30" />
        <span :class="['relative flex h-10 w-10 items-center justify-center rounded-full text-xs font-bold ring-4 ring-white transition-all',
          s.state === 'done' && 'bg-gradient-to-br from-emerald-400 to-emerald-600 text-white shadow-md shadow-emerald-500/30',
          s.state === 'current' && 'bg-gradient-to-br from-indigo-500 to-violet-600 text-white shadow-md shadow-indigo-500/40',
          s.state === 'pending' && 'bg-slate-100 text-slate-400',
          s.state === 'skipped' && 'border border-dashed border-slate-300 bg-white text-slate-300']">
          <CheckIcon v-if="s.state === 'done'" class="h-5 w-5" />
          <MinusSmallIcon v-else-if="s.state === 'skipped'" class="h-5 w-5" />
          <template v-else>{{ initials(s.name) }}</template>
        </span>
      </span>

      <div class="mt-2.5 min-w-0 px-1">
        <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">{{ s.label }}</p>
        <p :class="['mt-0.5 truncate text-sm font-semibold', s.state === 'skipped' ? 'text-slate-400' : 'text-slate-800']">
          {{ s.name || (s.state === 'skipped' ? 'Not required' : 'Unassigned') }}
        </p>
        <p class="text-[11px] leading-snug text-slate-500">{{ s.position }}</p>

        <p v-if="s.state === 'done' && s.at" class="mt-1 inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-700">
          <ShieldCheckIcon class="h-3 w-3" /> Signed {{ when(s.at) }}
        </p>
        <p v-else-if="s.state === 'current'" class="mt-1 inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700">Waiting on this step</p>
        <p v-if="s.note && s.state !== 'skipped' && s.state !== 'done'" class="mt-1 text-[10px] font-medium text-amber-600">{{ s.note }}</p>
        <a v-if="verifyUrl && s.verify_token && s.state === 'done'" :href="verifyUrl(s.verify_token)" target="_blank" rel="noopener"
          class="mt-1 block text-[11px] font-medium text-indigo-600 hover:underline">Verify signature</a>
      </div>
    </li>
  </ol>
</template>
