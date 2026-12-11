<template>
  <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
    <!-- How to pick: only where the leave type takes ranges -->
    <div v-if="allowRange" class="border-b border-slate-100 p-2">
      <div class="grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1" role="group" aria-label="How to pick dates">
        <button v-for="m in MODES" :key="m.value" type="button" :aria-pressed="mode === m.value" @click="setMode(m.value)"
          class="rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
          :class="mode === m.value ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'">
          {{ m.label }}
        </button>
      </div>
    </div>

    <div class="p-3 sm:p-4">
      <p class="mb-3 min-h-[1rem] text-xs text-slate-500" aria-live="polite">{{ hint }}</p>

      <div class="mb-2 flex items-center justify-between">
        <button type="button" @click="shiftMonth(-1)" aria-label="Previous month"
          class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <ChevronLeftIcon class="h-4 w-4" />
        </button>
        <p class="font-heading text-sm font-semibold text-slate-900">{{ monthLabel }}</p>
        <button type="button" @click="shiftMonth(1)" aria-label="Next month"
          class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
          <ChevronRightIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="grid grid-cols-7">
        <span v-for="d in DOW" :key="d" class="pb-1 text-center text-[10px] font-semibold uppercase tracking-wide text-slate-400">{{ d }}</span>
      </div>

      <div class="grid grid-cols-7 gap-y-1" @mouseleave="hover = ''">
        <div v-for="c in cells" :key="c.iso" class="flex justify-center" :class="c.inPreview ? 'bg-indigo-50' : ''">
          <button v-if="c.inMonth" type="button" :disabled="c.disabled" :aria-pressed="c.selected" :aria-label="c.label" :title="c.title"
            @click="pick(c.iso)" @mouseenter="hover = c.iso"
            class="relative flex h-9 w-9 items-center justify-center rounded-full text-xs tabular-nums transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1"
            :class="dayClass(c)">
            {{ c.day }}
            <span v-if="c.holiday" class="absolute bottom-1 h-1 w-1 rounded-full" :class="c.selected ? 'bg-white' : 'bg-rose-500'" />
          </button>
          <span v-else class="h-9 w-9" />
        </div>
      </div>

      <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-slate-100 pt-2.5 text-[11px] text-slate-400">
        <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full ring-1 ring-inset ring-indigo-400" />Today</span>
        <span class="inline-flex items-center gap-1.5"><span class="h-1.5 w-1.5 rounded-full bg-rose-500" />Holiday</span>
        <span v-if="minDate" class="inline-flex items-center gap-1.5">Faded dates are not accepted</span>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  /** Selected dates, Y-m-d. */
  modelValue:   { type: Array, default: () => [] },
  /** Today in Manila, Y-m-d (from the server, so a wrong device clock cannot move it). */
  today:        { type: String, required: true },
  /** Earliest date this leave type still accepts; empty = no limit. */
  minDate:      { type: String, default: '' },
  allowRange:   { type: Boolean, default: true },
  /** Maternity / Paternity: ranges include weekends. */
  calendarDays: { type: Boolean, default: false },
  holidays:     { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])

const MODES = [{ value: 'days', label: 'Pick days' }, { value: 'range', label: 'Date range' }]
const DOW = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su']
const MAX_RANGE_DAYS = 366

const pad = (n) => String(n).padStart(2, '0')
const toIso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const fromIso = (iso) => new Date(iso + 'T00:00:00')
const short = (iso) => fromIso(iso).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

const mode = ref('days')
const start = ref('')   // first end of a range being picked
const hover = ref('')
const note = ref('')
const view = ref(fromIso(props.modelValue[0] ?? props.today))

// Dates filled in from outside (Dyna prefill) bring their month into view.
watch(() => props.modelValue.length, (n, before) => { if (!before && n) view.value = fromIso([...props.modelValue].sort()[0]) })
watch(() => props.allowRange, (ok) => { if (!ok) setMode('days') })

function setMode(value) {
  mode.value = value
  start.value = ''
  note.value = ''
}

const monthLabel = computed(() => view.value.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' }))
const shiftMonth = (delta) => { view.value = new Date(view.value.getFullYear(), view.value.getMonth() + delta, 1) }

const holidayByDate = computed(() => Object.fromEntries(props.holidays.map((h) => [h.date, h])))
const selected = computed(() => new Set(props.modelValue))

const hint = computed(() => {
  if (mode.value === 'range') {
    if (start.value) return `Starts ${short(start.value)}. Now choose the last day.`
    return note.value || `Choose the first day, then the last day. ${props.calendarDays ? 'Weekends are included.' : 'Weekends are skipped.'}`
  }
  return 'Tap each day you will be on leave. Tap again to remove it.'
})

const cells = computed(() => {
  const first = new Date(view.value.getFullYear(), view.value.getMonth(), 1)
  const cursor = new Date(first)
  cursor.setDate(1 - ((first.getDay() + 6) % 7))   // back to Monday

  const previewEnd = start.value && hover.value ? hover.value : ''
  const [from, to] = previewEnd ? [start.value, previewEnd].sort() : ['', '']

  const out = []
  while (out.length < 42) {
    const iso = toIso(cursor)
    const holiday = holidayByDate.value[iso] ?? null
    const isSelected = selected.value.has(iso)
    const inMonth = cursor.getMonth() === view.value.getMonth()
    out.push({
      iso,
      inMonth,
      day: cursor.getDate(),
      weekend: cursor.getDay() === 0 || cursor.getDay() === 6,
      holiday,
      selected: isSelected,
      isToday: iso === props.today,
      isStart: iso === start.value,
      // A date already chosen stays clickable so it can always be removed.
      disabled: !!props.minDate && iso < props.minDate && !isSelected,
      inPreview: inMonth && !!from && iso >= from && iso <= to,
      label: cursor.toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) + (holiday ? `, ${holiday.name}` : ''),
      title: holiday ? `${holiday.name} (${holiday.coverage})` : '',
    })
    cursor.setDate(cursor.getDate() + 1)
  }
  return out.slice(35).every((c) => !c.inMonth) ? out.slice(0, 35) : out
})

function dayClass(c) {
  if (c.selected || c.isStart) return 'bg-indigo-600 font-semibold text-white hover:bg-indigo-700'
  if (c.disabled) return 'cursor-not-allowed text-slate-300'
  return [
    c.weekend && !props.calendarDays ? 'text-slate-400' : 'text-slate-700',
    'hover:bg-indigo-100',
    c.isToday ? 'font-semibold ring-1 ring-inset ring-indigo-400' : '',
  ]
}

function pick(iso) {
  note.value = ''
  if (mode.value === 'days') {
    emit('update:modelValue', selected.value.has(iso) ? props.modelValue.filter((d) => d !== iso) : [...props.modelValue, iso])
    return
  }
  if (!start.value) {
    start.value = iso
    return
  }
  const [from, to] = [start.value, iso].sort()
  start.value = ''
  hover.value = ''
  if ((fromIso(to) - fromIso(from)) / 86400000 + 1 > MAX_RANGE_DAYS) {
    note.value = `A range can cover at most ${MAX_RANGE_DAYS} days.`
    return
  }
  const added = []
  for (const d = fromIso(from); toIso(d) <= to; d.setDate(d.getDate() + 1)) {
    // A single chosen day is taken as meant, even on a weekend.
    if (from !== to && !props.calendarDays && (d.getDay() === 0 || d.getDay() === 6)) continue
    if (!selected.value.has(toIso(d))) added.push(toIso(d))
  }
  note.value = added.length ? `Added ${added.length} date(s). Remove any you do not need.` : 'No new dates. They are weekends or already chosen.'
  if (added.length) emit('update:modelValue', [...props.modelValue, ...added])
}
</script>
