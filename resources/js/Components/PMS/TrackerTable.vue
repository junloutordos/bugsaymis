<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon, CheckIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { MONTHS, REASONS, cellFor, formatDate } from '@/Composables/pmsSheet.js'

const props = defineProps({
  items: { type: Array, required: true },
  scheduled: { type: Object, required: true },
  period: { type: String, default: null },
  periodMonth: { type: Number, default: null },
  selected: { type: Set, required: true },
  canManage: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle', 'toggle-all', 'mark', 'open'])

const scroller = ref(null)
const atStart = ref(true)
const atEnd = ref(true)

function measure() {
  const el = scroller.value
  if (!el) return
  atStart.value = el.scrollLeft <= 1
  atEnd.value = el.scrollLeft + el.clientWidth >= el.scrollWidth - 1
}

const scrollByMonths = (n) => scroller.value.scrollBy({ left: n * 240, behavior: 'smooth' })

// Drag anywhere on the sheet to pan it. Touch already scrolls natively, so this is mouse only.
let drag = null
let dragged = false
function onDown(e) {
  if (e.pointerType !== 'mouse' || e.button !== 0) return
  drag = { x: e.clientX, left: scroller.value.scrollLeft }
  dragged = false
  window.addEventListener('pointermove', onMove)
  window.addEventListener('pointerup', onUp)
}
function onMove(e) {
  const dx = e.clientX - drag.x
  if (Math.abs(dx) > 5) dragged = true
  if (dragged) scroller.value.scrollLeft = drag.left - dx
}
function onUp() {
  drag = null
  window.removeEventListener('pointermove', onMove)
  window.removeEventListener('pointerup', onUp)
}
// A drag that ends over a cell must not also open it.
function swallowClickAfterDrag(e) {
  if (dragged) { e.stopPropagation(); e.preventDefault(); dragged = false }
}

let observer
onMounted(async () => {
  await nextTick()
  // Start with the selected scheduled month in view.
  const head = scroller.value.querySelector(`[data-month="${props.periodMonth}"]`)
  const frozen = scroller.value.querySelector('[data-frozen-end]')
  if (head && frozen) {
    const hidden = head.offsetLeft + head.offsetWidth - scroller.value.clientWidth
    if (hidden > 0) scroller.value.scrollLeft = hidden + head.offsetWidth
  }
  measure()
  observer = new ResizeObserver(measure)
  observer.observe(scroller.value)
})
onBeforeUnmount(() => { observer?.disconnect(); onUp() })

const cellLabel = (eq, idx) => {
  const c = cellFor(eq, idx, props.scheduled)
  if (c.state === 'done') return `${MONTHS[idx]}: done ${formatDate(c.mark.actual_date)}`
  if (c.state === 'not_attended') return `${MONTHS[idx]}: not attended. ${REASONS[c.mark.reason] ?? ''}`
  return `${MONTHS[idx]}: scheduled, not yet recorded`
}
</script>

<template>
  <div>
    <div class="flex items-center justify-between gap-3 px-4 py-2 border-b border-slate-100">
      <p class="text-xs text-slate-500">Drag the sheet or use the arrows to see all months.</p>
      <div class="flex gap-1">
        <button type="button" aria-label="Scroll to earlier months" :disabled="atStart" @click="scrollByMonths(-1)"
          class="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-50 disabled:opacity-30">
          <ChevronLeftIcon class="h-4 w-4" />
        </button>
        <button type="button" aria-label="Scroll to later months" :disabled="atEnd" @click="scrollByMonths(1)"
          class="rounded-lg border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-50 disabled:opacity-30">
          <ChevronRightIcon class="h-4 w-4" />
        </button>
      </div>
    </div>

    <div ref="scroller" class="overflow-auto max-h-[65vh] cursor-grab active:cursor-grabbing select-none overscroll-x-contain"
      @scroll.passive="measure" @pointerdown="onDown" @click.capture="swallowClickAfterDrag">
      <table class="w-full border-separate border-spacing-0 text-sm">
        <thead>
          <tr class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">
            <th v-if="canManage" class="sticky left-0 top-0 z-30 w-11 min-w-11 bg-slate-50 border-b border-slate-200 px-3 py-3">
              <input type="checkbox" aria-label="Select all equipment shown" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="items.some((e) => !e.removed) && items.filter((e) => !e.removed).every((e) => selected.has(e.id))"
                @change="emit('toggle-all', $event.target.checked)" />
            </th>
            <th data-frozen-end class="sticky top-0 z-30 w-72 min-w-72 bg-slate-50 border-b border-r border-slate-200 px-3 py-3 text-left"
              :class="[canManage ? 'left-11' : 'left-0', !atStart ? 'shadow-[6px_0_8px_-6px_rgba(10,42,94,0.25)]' : '']">
              Equipment
            </th>
            <th v-for="(m, idx) in MONTHS" :key="m" :data-month="idx"
              class="sticky top-0 z-20 w-20 min-w-20 border-b border-slate-200 px-2 py-3 text-center"
              :class="idx === periodMonth ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-50'">
              {{ m }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(eq, i) in items" :key="eq.id" class="group">
            <td v-if="canManage" class="sticky left-0 z-10 bg-white group-hover:bg-indigo-50 border-b border-slate-100 px-3 py-2.5">
              <input type="checkbox" :aria-label="`Select ${eq.description}`" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="selected.has(eq.id)" @change="emit('toggle', eq.id)" />
            </td>
            <th scope="row" class="sticky z-10 bg-white group-hover:bg-indigo-50 border-b border-r border-slate-100 px-3 py-2.5 text-left font-normal"
              :class="[canManage ? 'left-11' : 'left-0', !atStart ? 'shadow-[6px_0_8px_-6px_rgba(10,42,94,0.25)]' : '']">
              <button type="button" class="block w-full text-left" @click="emit('open', eq)">
                <span class="flex items-baseline gap-2">
                  <span class="text-xs tabular-nums text-slate-400">{{ i + 1 }}</span>
                  <span class="truncate max-w-[14rem] font-medium text-slate-800 group-hover:text-indigo-700" :title="eq.description">{{ eq.description }}</span>
                </span>
                <span class="mt-0.5 flex items-center gap-2 pl-5 text-xs text-slate-500">
                  <span class="truncate">{{ eq.room || 'No location' }}<template v-if="eq.category"> · {{ eq.category }}</template></span>
                  <span v-if="eq.moved" class="shrink-0 rounded-full bg-warning-50 px-1.5 text-[11px] font-medium text-warning-700">Moved</span>
                  <span v-if="eq.status && eq.status !== 'Good Working'" class="shrink-0 rounded-full bg-warning-50 px-1.5 text-[11px] font-medium text-warning-700">{{ eq.status }}</span>
                </span>
              </button>
            </th>
            <td v-for="(m, idx) in MONTHS" :key="m" class="border-b border-slate-100 px-1 py-1.5 text-center"
              :class="idx === periodMonth ? 'bg-indigo-50/50' : ''">
              <template v-for="c in [cellFor(eq, idx, scheduled)]" :key="c.state">
                <component :is="canManage && c.date && !eq.removed ? 'button' : 'span'" v-if="c.state !== 'empty'"
                  :type="canManage && c.date && !eq.removed ? 'button' : null"
                  class="inline-flex h-9 w-9 items-center justify-center rounded-lg transition"
                  :class="{
                    'bg-indigo-600 text-white': c.state === 'done',
                    'bg-danger-50 text-danger-600 ring-1 ring-inset ring-danger-500/30': c.state === 'not_attended',
                    'border border-dashed border-slate-300 text-slate-400': c.state === 'scheduled',
                    'hover:ring-2 hover:ring-indigo-400': canManage && c.date && !eq.removed,
                  }"
                  :title="cellLabel(eq, idx)" :aria-label="`${eq.description}, ${cellLabel(eq, idx)}`"
                  @click="canManage && c.date && !eq.removed && emit('mark', eq, c.date)">
                  <XMarkIcon v-if="c.state === 'not_attended'" class="h-5 w-5 stroke-2" />
                  <CheckIcon v-else class="h-5 w-5" :class="c.state === 'done' ? 'stroke-2' : ''" />
                </component>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
