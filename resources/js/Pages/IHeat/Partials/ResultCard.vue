<script setup>
import { computed } from 'vue'
import AppBadge from '@/Components/AppBadge.vue'
import { TITLES, index2, categoryColor } from './labels.js'
import { InformationCircleIcon } from '@heroicons/vue/24/outline'

// The employee's result: their declared score, the committee's provisional score once a score has been adjusted,
// and the final score after approval. Reviewer names are never shown, only what changed and why.
const props = defineProps({
  assessment: { type: Object, required: true },
})

const a = computed(() => props.assessment)
const approved = computed(() => a.value.status === 'approved')
const provisional = computed(() => a.value.provisional)
const hasFinal = computed(() => a.value.final_index !== null && a.value.final_index !== undefined)
const shownIndex = computed(() => (hasFinal.value ? a.value.final_index : a.value.declared_index))
const shownCategory = computed(() => (hasFinal.value ? a.value.category : a.value.declared_category))
const changed = computed(() => hasFinal.value && Number(a.value.final_index).toFixed(2) !== Number(a.value.declared_index).toFixed(2))

const heading = computed(() => (approved.value ? 'Your final result' : provisional.value ? 'Provisional result' : 'Your declared result'))
const note = computed(() => {
  if (approved.value) return changed.value ? `The committee adjusted ${Object.keys(a.value.adjusted ?? {}).length === 1 ? 'a score' : 'some scores'} while reviewing. This is your final result.` : 'The committee confirmed the score you declared.'
  if (provisional.value) return 'The committee adjusted a score. This is not final until every reviewer has signed off.'
  return 'This is your own answer. It is not final until the committee approves it, and the committee may adjust it.'
})

// Position on the 1–5 scale, as a percentage of the track.
const pos = (v) => `${Math.min(100, Math.max(0, ((Number(v) - 1) / 4) * 100))}%`

const rows = computed(() => ['a', 'b', 'c', 'd', 'e'].map((k) => {
  const declared = a.value.declared_scores?.[k]
  const final = a.value.final_scores?.[k] ?? declared
  const adj = a.value.adjusted?.[k]
  return { key: k, title: TITLES[k], declared, final, adjusted: declared !== final, reason: adj?.reason ?? null }
}))
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6" aria-label="Your iHEAT result">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ heading }}</p>
      <AppBadge v-if="provisional" color="amber">Provisional</AppBadge>
      <AppBadge v-else-if="approved" color="green">Final</AppBadge>
    </div>

    <div class="mt-3 grid gap-6 lg:grid-cols-[16rem_minmax(0,1fr)] lg:items-center">
      <div>
        <div class="flex items-baseline gap-3">
          <span class="font-heading text-5xl font-bold tabular-nums tracking-tight text-slate-900">{{ index2(shownIndex) }}</span>
          <AppBadge :color="categoryColor(shownCategory)">{{ shownCategory }}</AppBadge>
        </div>
        <p v-if="changed" class="mt-1 text-sm text-slate-500">You declared <b class="tabular-nums text-slate-700">{{ index2(a.declared_index) }}</b> · <span class="font-medium text-slate-700">{{ a.declared_category }}</span></p>
        <p class="mt-2 text-[13px] leading-relaxed text-slate-600">{{ note }}</p>
      </div>

      <!-- Scale 1–5 with the 3.00 line. Declared label above the track, current label below it, so they never collide. -->
      <div role="img" :aria-label="`Index ${index2(shownIndex)} on a scale from 1 to 5. Above 3.00 is High Risk.`">
        <div class="relative mx-3 h-5">
          <span v-if="changed" class="absolute top-0 -translate-x-1/2 whitespace-nowrap text-[11px] font-medium text-slate-500" :style="{ left: pos(a.declared_index) }">You {{ index2(a.declared_index) }}</span>
        </div>
        <div class="relative mx-3 h-5">
          <div class="absolute inset-x-0 top-1/2 flex h-2.5 -translate-y-1/2 overflow-hidden rounded-full"><div class="w-1/2 bg-emerald-100"></div><div class="w-1/2 bg-red-100"></div></div>
          <span class="absolute left-1/2 top-0 h-5 w-px -translate-x-1/2 bg-slate-400" aria-hidden="true"></span>
          <span v-if="changed" class="absolute top-1/2 h-3.5 w-3.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-slate-400 bg-white" :style="{ left: pos(a.declared_index) }" aria-hidden="true"></span>
          <span class="absolute top-1/2 h-[18px] w-[18px] -translate-x-1/2 -translate-y-1/2 rounded-full border-[3px] border-white bg-indigo-600 shadow ring-1 ring-indigo-600" :style="{ left: pos(shownIndex) }" aria-hidden="true"></span>
        </div>
        <div class="relative mx-3 h-5">
          <span class="absolute top-1 -translate-x-1/2 whitespace-nowrap text-[11px] font-semibold text-indigo-700" :style="{ left: pos(shownIndex) }">{{ changed ? (approved ? 'Final ' : 'Committee ') : '' }}{{ index2(shownIndex) }}</span>
        </div>
        <div class="relative mx-3 mt-1 h-4 text-[11px] text-slate-500">
          <span class="absolute left-0">1.00</span>
          <span class="absolute left-1/2 -translate-x-1/2 whitespace-nowrap font-medium text-slate-600">3.00 · High Risk above</span>
          <span class="absolute right-0">5.00</span>
        </div>
      </div>
    </div>

    <!-- Components -->
    <ul class="mt-6 divide-y divide-slate-100 border-t border-slate-100">
      <li v-for="r in rows" :key="r.key" class="py-3" :class="r.adjusted ? 'rounded-lg bg-amber-50/60 px-3 -mx-3' : ''">
        <div class="flex items-center gap-3">
          <div class="min-w-0 flex-1">
            <p class="text-sm text-slate-700">{{ r.title }}</p>
            <span v-if="r.adjusted" class="mt-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800">Committee adjusted</span>
          </div>
          <span class="w-24 text-right text-sm tabular-nums"><template v-if="r.adjusted"><span class="text-slate-400 line-through">{{ r.declared }}</span> <b class="text-amber-800">{{ r.final }}</b></template><b v-else class="text-slate-900">{{ r.final }}</b><span class="text-slate-400"> / 5</span></span>
        </div>
        <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
          <div class="h-full rounded-full" :class="r.adjusted ? 'bg-amber-500' : 'bg-indigo-600'" :style="{ width: `${(r.final / 5) * 100}%` }"></div>
        </div>
        <p v-if="r.adjusted && r.reason" class="mt-2 flex gap-1.5 text-[13px] text-amber-900"><InformationCircleIcon class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" /> <span>“{{ r.reason }}”</span></p>
      </li>
    </ul>

    <p class="mt-3 text-xs text-slate-500">Index above 3.00 is High Risk; 3.00 or below is Low Risk. Hazard pay itself still follows DOST’s final certification.</p>
    <slot />
  </section>
</template>
