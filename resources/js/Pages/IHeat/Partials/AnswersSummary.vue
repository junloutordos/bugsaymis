<script setup>
import { computed } from 'vue'

// The employee's chosen answers in words, per component. `scores` (declared) adds the 1–5 chip.
const props = defineProps({
  rubric:  { type: Object, required: true },
  answers: { type: Object, default: () => ({}) },
  scores:  { type: Object, default: null },
})

const NAMES = { 1: 'Minimal', 2: 'Low', 3: 'Moderate', 4: 'High', 5: 'Very High' }
const pick = (list, score) => list.find((o) => o.score === score)

const rows = computed(() => {
  const r = props.rubric
  const a = pick(r.a, props.answers.a)
  const c = pick(r.c, props.answers.c)
  const d = pick(r.d, props.answers.d)
  const ratings = r.b.map((t) => ({ label: t.label, level: props.answers.b?.[t.key] ?? null }))
  const conds = r.e.flatMap((g) => g.items).filter((i) => (props.answers.e ?? []).includes(i.key)).map((i) => i.label)
  return [
    { key: 'a', title: 'A · Nature of work', score: props.scores?.a, text: a ? `${a.label}. ${a.description}` : 'Not answered' },
    { key: 'b', title: 'B · Workplace hazard level', score: props.scores?.b, ratings, text: null },
    { key: 'c', title: 'C · Severity of potential harm', score: props.scores?.c, text: c ? `${c.label}. ${c.description}` : 'Not answered' },
    { key: 'd', title: 'D · Residual risk (safety controls)', score: props.scores?.d, text: d ? `${d.label}. ${d.description}` : 'Not answered' },
    { key: 'e', title: 'E · Other hazard conditions', score: props.scores?.e, text: conds.length ? conds.join(' · ') : 'None checked' },
  ]
})
</script>

<template>
  <dl class="divide-y divide-slate-100">
    <div v-for="row in rows" :key="row.key" class="py-3">
      <dt class="flex items-center justify-between gap-3 text-sm font-semibold text-slate-900">
        {{ row.title }}
        <span v-if="row.score" class="inline-flex h-6 min-w-[1.75rem] items-center justify-center rounded-md bg-indigo-50 px-2 text-xs font-bold text-indigo-700">{{ row.score }}</span>
      </dt>
      <dd class="mt-1 text-[13px] leading-relaxed text-slate-600">
        <template v-if="row.ratings">
          <span v-for="(t, i) in row.ratings" :key="t.label" class="mr-3 inline-block whitespace-nowrap">{{ t.label }}: <b class="text-slate-800">{{ t.level ? `${t.level} · ${NAMES[t.level]}` : 'Not rated' }}</b></span>
        </template>
        <template v-else>{{ row.text }}</template>
      </dd>
    </div>
  </dl>
</template>
