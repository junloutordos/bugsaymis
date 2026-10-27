<script setup>
import { computed } from 'vue'

const props = defineProps({
  month: { type: Date, required: true },          // any day inside the month shown
  items: { type: Array, default: () => [] },       // calendar activities (with .dates)
  holidays: { type: Array, default: () => [] },
})
const emit = defineEmits(['select', 'day'])

const ymd = (d) => d.toLocaleDateString('en-CA')
const todayKey = ymd(new Date())
const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
const MAX_CHIPS = 3

const byDate = computed(() => {
  const map = new Map()
  for (const a of props.items) for (const d of a.dates) {
    if (!map.has(d)) map.set(d, [])
    map.get(d).push(a)
  }
  return map
})
const holidayByDate = computed(() => new Map(props.holidays.map((h) => [String(h.date).slice(0, 10), h])))

const cells = computed(() => {
  const first = new Date(props.month.getFullYear(), props.month.getMonth(), 1)
  const offset = (first.getDay() + 6) % 7 // Monday-first
  const start = new Date(first)
  start.setDate(1 - offset)
  const weeks = Math.ceil((offset + new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate()) / 7)
  return Array.from({ length: weeks * 7 }, (_, i) => {
    const d = new Date(start)
    d.setDate(start.getDate() + i)
    const key = ymd(d)
    return { key, day: d.getDate(), inMonth: d.getMonth() === first.getMonth(), weekend: d.getDay() === 0 || d.getDay() === 6, items: byDate.value.get(key) ?? [], holiday: holidayByDate.value.get(key) }
  })
})

const chip = (a) => {
  if (a.status === 'proposed') return 'bg-amber-50 text-amber-800 border border-dashed border-amber-400'
  if (a.status === 'cancelled') return 'bg-slate-100 text-slate-400 line-through'
  if (a.kind === 'competition') return 'bg-purple-50 text-purple-800 ring-1 ring-purple-200'
  if (a.status === 'rescheduled') return 'bg-blue-50 text-blue-800 ring-1 ring-blue-200'
  return 'bg-indigo-50 text-indigo-800 ring-1 ring-indigo-100'
}
</script>

<template>
  <div>
    <div class="grid grid-cols-7 border-b border-slate-200 bg-slate-50/80">
      <div v-for="(w, i) in WEEKDAYS" :key="w" :class="['px-2 py-2 text-center text-[11px] font-semibold uppercase tracking-wider', i > 4 ? 'text-slate-400' : 'text-slate-500']">{{ w }}</div>
    </div>
    <div class="grid grid-cols-7">
      <div v-for="c in cells" :key="c.key"
        :class="['min-h-[6.5rem] border-b border-r border-slate-100 p-1.5 transition-colors', !c.inMonth && 'bg-slate-50/50', c.weekend && c.inMonth && 'bg-slate-50/30', c.items.length && 'cursor-pointer hover:bg-indigo-50/20']"
        @click="c.items.length && emit('day', c.key)">
        <div class="mb-1 flex items-center justify-between">
          <span :class="['flex h-6 min-w-[1.5rem] items-center justify-center rounded-full px-1 text-xs tabular-nums',
            c.key === todayKey ? 'bg-indigo-600 font-semibold text-white' : c.inMonth ? 'text-slate-700' : 'text-slate-300']">{{ c.day }}</span>
          <span v-if="c.holiday" class="max-w-[70%] truncate rounded bg-rose-50 px-1 text-[10px] font-medium text-rose-600" :title="c.holiday.title">{{ c.holiday.title }}</span>
        </div>
        <div class="space-y-1">
          <button v-for="a in c.items.slice(0, MAX_CHIPS)" :key="a.id" type="button"
            :class="['block w-full truncate rounded px-1.5 py-0.5 text-left text-[11px] font-medium leading-tight', chip(a)]"
            :title="a.title" @click.stop="emit('select', a)">{{ a.title }}</button>
          <button v-if="c.items.length > MAX_CHIPS" type="button" class="px-1 text-[11px] font-medium text-slate-500 hover:text-indigo-600" @click.stop="emit('day', c.key)">+{{ c.items.length - MAX_CHIPS }} more</button>
        </div>
      </div>
    </div>
  </div>
</template>
