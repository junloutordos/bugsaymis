<script setup>
import { computed } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  date: { type: Date, required: true },          // month shown
  selected: { type: Date, default: null },       // highlighted day (optional)
  events: { type: Array, default: () => [] },    // FullCalendar-shaped events, used for the dots
})
const emit = defineEmits(['select', 'month'])

const WEEKDAYS = ['S', 'M', 'T', 'W', 'T', 'F', 'S']
const key = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

const monthLabel = computed(() => props.date.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }))

// Days that carry at least one event (multi-day events mark each day; capped so a huge range stays cheap).
const busy = computed(() => {
  const set = new Set()
  for (const e of props.events) {
    if (e.muted) continue
    const start = new Date(e.start)
    const end = e.end ? new Date(e.end) : start
    const last = e.allDay || !String(e.start).includes('T') ? new Date(end.getTime() - 1) : end
    for (let d = new Date(start.getFullYear(), start.getMonth(), start.getDate()), n = 0; d <= last && n < 62; d.setDate(d.getDate() + 1), n++) {
      set.add(key(d))
    }
  }
  return set
})

const cells = computed(() => {
  const first = new Date(props.date.getFullYear(), props.date.getMonth(), 1)
  const start = new Date(first)
  start.setDate(1 - first.getDay())
  const todayKey = key(new Date())
  const selectedKey = props.selected ? key(props.selected) : null
  return Array.from({ length: 42 }, (_, i) => {
    const d = new Date(start)
    d.setDate(start.getDate() + i)
    return {
      d,
      day: d.getDate(),
      outside: d.getMonth() !== props.date.getMonth(),
      today: key(d) === todayKey,
      selected: key(d) === selectedKey,
      busy: busy.value.has(key(d)),
    }
  })
})

function shiftMonth(delta) {
  emit('month', new Date(props.date.getFullYear(), props.date.getMonth() + delta, 1))
}
</script>

<template>
  <div>
    <div class="mb-2 flex items-center justify-between">
      <p class="text-sm font-semibold text-indigo-900">{{ monthLabel }}</p>
      <div class="flex items-center gap-0.5">
        <button type="button" class="rounded-md p-1 text-slate-500 hover:bg-slate-100" aria-label="Previous month" @click="shiftMonth(-1)">
          <ChevronLeftIcon class="h-4 w-4" />
        </button>
        <button type="button" class="rounded-md p-1 text-slate-500 hover:bg-slate-100" aria-label="Next month" @click="shiftMonth(1)">
          <ChevronRightIcon class="h-4 w-4" />
        </button>
      </div>
    </div>
    <div class="grid grid-cols-7 text-center">
      <span v-for="(w, i) in WEEKDAYS" :key="i" class="py-1 text-[10px] font-semibold uppercase tracking-wide text-slate-400">{{ w }}</span>
      <button
        v-for="c in cells"
        :key="c.d.getTime()"
        type="button"
        class="relative mx-auto my-0.5 flex h-7 w-7 items-center justify-center rounded-full text-xs transition"
        :class="[
          c.selected ? 'bg-indigo-600 font-semibold text-white' : c.today ? 'font-semibold text-indigo-600 ring-1 ring-indigo-300' : c.outside ? 'text-slate-300 hover:bg-slate-50' : 'text-slate-600 hover:bg-slate-100',
        ]"
        :aria-label="c.d.toLocaleDateString('en-PH', { dateStyle: 'full' })"
        @click="emit('select', c.d)"
      >
        {{ c.day }}
        <span v-if="c.busy && !c.selected" class="absolute bottom-0.5 h-1 w-1 rounded-full bg-indigo-400" />
      </button>
    </div>
  </div>
</template>
