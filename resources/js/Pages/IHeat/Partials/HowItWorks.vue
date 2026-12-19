<script setup>
import { ref } from 'vue'
import { InformationCircleIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'

// "How iHEAT works": opens the first time someone visits, then remembers their choice.
const props = defineProps({
  variant: { type: String, default: 'employee' }, // employee | committee | admin
})

const COPY = {
  employee: {
    title: 'How iHEAT works',
    cols: [
      { h: '1 · You answer five short sections', p: 'Describe your actual work, where you work, how serious harm could be, how well you are protected, and any special deployments this year. Every option has an example, so pick the one closest to your real situation.' },
      { h: '2 · The committee reviews it', p: 'The Hazard Allowance Committee checks your answers. They can approve, send it back to you with comments, or decline it with a reason. You can correct your answers until the committee starts reviewing. You can follow every step on this page, and you are notified in Atlas and by email at each step.' },
      { h: '3 · You get a final result', p: 'Your result is a score from 1 to 5 and a category: Low Risk or High Risk. If the committee changes a score, you see what changed and why. Approval here does not change your pay by itself; hazard pay still follows DOST’s final certification.' },
    ],
  },
  committee: {
    title: 'How reviewing works',
    cols: [
      { h: '1 · Open a submitted assessment', p: 'Opening one starts the review. You see the employee’s answers beside the rubric text for each choice, and any supporting file they attached.' },
      { h: '2 · Comment, adjust, or decide', p: 'Add a comment on any component. You may adjust a score with a reason; the employee’s own answer is kept, and everyone must sign off again after an adjustment.' },
      { h: '3 · Everyone signs off', p: 'Approval needs every reviewer. One return or decline stops it right away and tells the employee why. You never review your own assessment.' },
    ],
  },
  admin: {
    title: 'How cycles and the rubric work',
    cols: [
      { h: '1 · Open a cycle', p: 'A cycle is one assessment round (usually a year). Only one can be open at a time. Employees can start, edit and submit until you close it.' },
      { h: '2 · The rubric is versioned', p: 'Weights and option texts live in a rubric version. Saving changes creates a new version used by cycles opened afterwards; assessments already submitted keep the version they were scored with.' },
      { h: '3 · Results stay separate from pay', p: 'Approved results are stored and reported here. They are not written into Hazard Pay risk levels; HR records those after DOST’s final certification.' },
    ],
  },
}

const key = `iheat.how.${props.variant}`
const stored = typeof localStorage !== 'undefined' ? localStorage.getItem(key) : null
// First visit: open on larger screens, collapsed on phones so the form is not pushed down.
const open = ref(stored === null ? (typeof window === 'undefined' || window.innerWidth >= 640) : stored === 'open')
function toggle() {
  open.value = !open.value
  try { localStorage.setItem(key, open.value ? 'open' : 'closed') } catch { /* private mode */ }
}
</script>

<template>
  <section class="rounded-xl border border-indigo-200 bg-indigo-50/70" aria-label="How this page works">
    <button type="button" class="flex w-full items-center justify-between gap-3 px-5 py-3 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 rounded-xl" :aria-expanded="open" @click="toggle">
      <span class="flex items-center gap-2 text-sm font-semibold text-indigo-700">
        <InformationCircleIcon class="h-5 w-5" aria-hidden="true" /> {{ COPY[variant].title }}
      </span>
      <span class="flex items-center gap-1 text-xs font-medium text-indigo-700">
        {{ open ? 'Hide' : 'Show' }}
        <ChevronDownIcon class="h-4 w-4 transition-transform" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
      </span>
    </button>
    <div v-if="open" class="grid gap-4 px-5 pb-4 text-[13px] leading-relaxed text-slate-600 md:grid-cols-3">
      <div v-for="c in COPY[variant].cols" :key="c.h">
        <p class="mb-0.5 font-semibold text-slate-900">{{ c.h }}</p>
        {{ c.p }}
      </div>
    </div>
  </section>
</template>
