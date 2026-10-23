<script setup>
// Single-line underline tabs for the Approvals Inbox. A red dot marks a tab that holds overdue items.
// When the types don't fit, a chevron at each end that still has tabs beyond it scrolls the row.
import { ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  tabs:   { type: Array, required: true },     // [{ type, label, count, items }]
  active: { type: String, default: null },
})
const emit = defineEmits(['select'])

const list = ref(null)
const canLeft = ref(false)
const canRight = ref(false)
const hasOverdue = tab => (tab.items ?? []).some(i => i.overdue)

// Solid Atlas blue marks the open tab; idle badges are white with a slate ring; overdue (real status) is rose.
function badgeClass(tab) {
  const open = props.active === tab.type
  if (hasOverdue(tab)) return open ? 'bg-white text-rose-600 ring-rose-500' : 'bg-white text-rose-600 ring-rose-300'
  return open ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-700 ring-slate-200 group-hover:ring-indigo-300'
}

function updateArrows() {
  const el = list.value
  if (!el) return
  canLeft.value = el.scrollLeft > 1
  canRight.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 1
}

function scrollPage(dir) {
  const el = list.value
  const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  el?.scrollBy({ left: dir * el.clientWidth * 0.7, behavior: reduce ? 'auto' : 'smooth' })
}

// A vertical wheel over an overflowing row scrolls it sideways; at either end the page scrolls as usual.
function onWheel(e) {
  const el = list.value
  if (!el || Math.abs(e.deltaY) <= Math.abs(e.deltaX)) return
  if ((e.deltaY < 0 && !canLeft.value) || (e.deltaY > 0 && !canRight.value)) return
  e.preventDefault()
  el.scrollLeft += e.deltaY
}

function revealActive() {
  list.value?.querySelector('[role="tab"][aria-selected="true"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
}

let observer = null
onMounted(() => {
  updateArrows()
  revealActive()
  observer = new ResizeObserver(updateArrows)
  observer.observe(list.value)
})
onBeforeUnmount(() => observer?.disconnect())
// Tabs come and go (a tab disappears when its last item is handled) and badge widths change.
watch(() => props.tabs.map(t => `${t.type}:${t.count}`).join('|'), () => nextTick(() => { updateArrows(); revealActive() }))
watch(() => props.active, () => nextTick(revealActive))

// Arrow keys move between tabs (roving tabindex).
function onKey(e, idx) {
  const last = props.tabs.length - 1
  const to = { ArrowRight: idx === last ? 0 : idx + 1, ArrowLeft: idx === 0 ? last : idx - 1, Home: 0, End: last }[e.key]
  if (to === undefined) return
  e.preventDefault()
  emit('select', props.tabs[to].type)
  list.value?.querySelectorAll('[role="tab"]')[to]?.focus()
}
</script>

<template>
  <div class="relative border-b border-slate-200">
    <button v-if="canLeft" type="button" tabindex="-1" aria-label="Scroll tabs left"
      class="absolute bottom-px left-0 top-0 z-10 flex w-9 items-center justify-start bg-[#F4F8FC] text-slate-500 hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500/40"
      @click="scrollPage(-1)">
      <ChevronLeftIcon class="h-5 w-5" />
    </button>
    <div ref="list" role="tablist" aria-label="Request types" class="-mb-px flex scroll-px-10 gap-6 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
      @scroll.passive="updateArrows" @wheel="onWheel">
      <button v-for="(tab, idx) in tabs" :key="tab.type" type="button" role="tab"
        :aria-selected="active === tab.type" :tabindex="active === tab.type ? 0 : -1"
        :class="['group relative inline-flex shrink-0 items-center gap-2 whitespace-nowrap border-b-2 py-3 text-sm font-medium transition-colors motion-reduce:transition-none focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500/40',
          active === tab.type ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-800']"
        @click="emit('select', tab.type)" @keydown="onKey($event, idx)">
        {{ tab.label }}
        <span :class="['inline-flex h-5 min-w-[1.375rem] items-center justify-center rounded-full px-1.5 text-[11px] font-semibold leading-none tabular-nums ring-1 ring-inset transition-colors motion-reduce:transition-none', badgeClass(tab)]"
          :title="hasOverdue(tab) ? 'Has overdue items' : null" :aria-label="`${tab.count} pending${hasOverdue(tab) ? ', has overdue items' : ''}`">{{ tab.count }}</span>
      </button>
    </div>
    <button v-if="canRight" type="button" tabindex="-1" aria-label="Scroll tabs right"
      class="absolute bottom-px right-0 top-0 z-10 flex w-9 items-center justify-end bg-[#F4F8FC] text-slate-500 hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500/40"
      @click="scrollPage(1)">
      <ChevronRightIcon class="h-5 w-5" />
    </button>
  </div>
</template>
