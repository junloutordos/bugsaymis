<script setup>
import { computed } from 'vue'

// One square per school day, shaded by the share of that day's class meetings
// the subject teachers logged. Days nobody logged stand out at a glance.
const props = defineProps({
  dates: { type: Array, required: true },
  byDate: { type: Object, required: true },
  noneLoggedDays: { type: Array, default: () => [] },
})

const today = new Date().toISOString().slice(0, 10)

const weeks = computed(() => {
  const out = []
  let current = null
  for (const d of props.dates) {
    const dt = new Date(d + 'T00:00:00')
    const monday = new Date(dt)
    monday.setDate(dt.getDate() - ((dt.getDay() + 6) % 7))
    const key = monday.toISOString().slice(0, 10)
    if (!current || current.key !== key) {
      current = { key, label: monday.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' }), days: Array(5).fill(null) }
      out.push(current)
    }
    current.days[(dt.getDay() + 6) % 7] = d
  }
  return out
})

function tone(d) {
  const info = props.byDate[d]
  if (!info || !info.expected) return { cls: 'bg-slate-100', text: 'No class meetings' }
  if (d >= today && info.logged === 0) return { cls: 'bg-slate-200', text: 'Due today' }
  const judged = info.logged + info.missing.length
  if (!judged) return { cls: 'bg-slate-200', text: 'Due today' }
  const r = info.logged / judged
  if (r === 1) return { cls: 'bg-emerald-500', text: 'All logged' }
  if (r >= 0.5) return { cls: 'bg-amber-400', text: `${info.missing.length} not logged` }
  return { cls: 'bg-red-500', text: info.logged === 0 ? 'Nobody logged' : `${info.missing.length} not logged` }
}

const fmt = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'long', day: 'numeric' })
</script>

<template>
  <div>
    <div class="flex gap-1.5 overflow-x-auto pb-1">
      <div class="flex flex-col justify-between pr-1 pt-[18px] text-[11px] font-medium uppercase text-slate-400">
        <span v-for="l in ['M', 'T', 'W', 'T', 'F']" :key="l + Math.random()" class="h-4 leading-4">{{ l }}</span>
      </div>
      <div v-for="w in weeks" :key="w.key" class="flex shrink-0 flex-col gap-1">
        <span class="h-[14px] text-center text-[11px] text-slate-400">{{ w.label }}</span>
        <span v-for="(d, i) in w.days" :key="i" class="block h-4 w-6 rounded-[4px]"
          :class="d ? tone(d).cls : 'bg-transparent'"
          :title="d ? `${fmt(d)} — ${tone(d).text}${byDate[d] ? ` (${byDate[d].logged}/${byDate[d].expected} logged)` : ''}` : ''"
          :aria-label="d ? `${fmt(d)}: ${tone(d).text}` : null"></span>
      </div>
    </div>
    <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-500">
      <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-emerald-500"></span>All logged</span>
      <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-amber-400"></span>Partly logged</span>
      <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-red-500"></span>Mostly missing</span>
      <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-slate-200"></span>Due today</span>
    </div>
  </div>
</template>
