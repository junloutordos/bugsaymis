<script setup>
import { computed } from 'vue'

// Month calendar of a Hazard Pay period: one cell per day, coloured by the exposure credit it earned.
const props = defineProps({
  daily:       { type: Array, default: () => [] },
  periodFrom:  { type: String, required: true },
  periodTo:    { type: String, required: true },
  selected:    { type: String, default: null },
})
const emit = defineEmits(['select'])

const byDate = computed(() => Object.fromEntries(props.daily.map((d) => [d.date, d])))

const cells = computed(() => {
  const start = new Date(`${props.periodFrom}T00:00:00`)
  const end   = new Date(`${props.periodTo}T00:00:00`)
  const lead  = (start.getDay() + 6) % 7 // Monday first
  const out = Array.from({ length: lead }, () => null)
  for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
    const iso = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
    out.push({ iso, day: d.getDate(), weekend: d.getDay() === 0 || d.getDay() === 6, rec: byDate.value[iso] ?? null })
  }
  return out
})

function tone(c) {
  const r = c.rec
  if (!r) return c.weekend ? 'bg-slate-50 text-slate-300' : 'bg-white text-slate-300 border border-dashed border-slate-200'
  if (r.kind === 'projected') return 'bg-indigo-50 text-indigo-700 border border-dashed border-indigo-400'
  if (r.credit >= 1) return 'bg-indigo-600 text-white'
  if (r.credit > 0) return 'bg-indigo-200 text-indigo-900'
  if (['wfh', 'leave', 'travel'].includes(r.kind)) return 'bg-slate-200 text-slate-700'
  if (r.kind === 'holiday') return 'bg-slate-100 text-slate-400'
  return 'bg-red-50 text-red-700 ring-1 ring-inset ring-red-200'
}

const label = (c) => {
  const r = c.rec
  const date = new Date(`${c.iso}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric' })
  return r ? `${date}: ${r.status}, ${r.credit} day credit` : `${date}: no record`
}

const legend = [
  { cls: 'bg-indigo-600', text: 'Full day' },
  { cls: 'bg-indigo-200', text: 'Half day' },
  { cls: 'bg-red-50 ring-1 ring-inset ring-red-200', text: 'Not counted' },
  { cls: 'bg-slate-200', text: 'WFH / leave / travel' },
  { cls: 'bg-indigo-50 border border-dashed border-indigo-400', text: 'Projected' },
]
</script>

<template>
  <div>
    <div class="grid grid-cols-7 gap-1 text-center text-[11px] font-semibold uppercase tracking-wide text-slate-400" aria-hidden="true">
      <span v-for="d in ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']" :key="d">{{ d }}</span>
    </div>
    <div class="mt-1 grid grid-cols-7 gap-1">
      <template v-for="(c, i) in cells" :key="i">
        <span v-if="!c" />
        <button
          v-else
          type="button"
          :aria-label="label(c)"
          :aria-pressed="selected === c.iso"
          :disabled="!c.rec"
          class="flex aspect-square items-center justify-center rounded-lg text-xs font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:cursor-default"
          :class="[tone(c), selected === c.iso ? 'ring-2 ring-offset-1 ring-indigo-500' : '']"
          @click="emit('select', c.iso)"
        >{{ c.day }}</button>
      </template>
    </div>
    <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1.5 text-xs text-slate-500">
      <li v-for="l in legend.filter((x) => x.text !== 'Projected' || daily.some((d) => d.kind === 'projected'))" :key="l.text" class="flex items-center gap-1.5">
        <span class="h-3 w-3 rounded" :class="l.cls" />{{ l.text }}
      </li>
    </ul>
  </div>
</template>
