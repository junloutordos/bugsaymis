<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import { ChevronUpDownIcon, CheckIcon, MagnifyingGlassIcon, UserGroupIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sections: { type: Array, required: true }, // [{ id, levelid, sectionname, pending }]
  activeId: { type: Number, default: null },
})
const emit = defineEmits(['select'])

const open = ref(false)
const query = ref('')
const highlighted = ref(0)
const root = ref(null)
const searchInput = ref(null)
const listEl = ref(null)

const total = computed(() => props.sections.reduce((n, s) => n + s.pending, 0))
const active = computed(() => props.sections.find((s) => s.id === props.activeId) ?? null)

// A flat, ordered list drives both rendering and keyboard navigation: "All sections" first, then grade by grade.
const options = computed(() => {
  const q = query.value.trim().toLowerCase()
  const out = []
  if (!q || 'all sections'.includes(q)) out.push({ kind: 'all', id: null, pending: total.value })

  const groups = new Map()
  for (const s of props.sections) {
    const label = `grade ${s.levelid} ${s.sectionname}`.toLowerCase()
    if (q && !label.includes(q)) continue
    if (!groups.has(s.levelid)) groups.set(s.levelid, [])
    groups.get(s.levelid).push(s)
  }
  for (const level of [...groups.keys()].sort((a, b) => a - b)) {
    out.push({ kind: 'heading', level, pending: groups.get(level).reduce((n, s) => n + s.pending, 0) })
    groups.get(level).forEach((s) => out.push({ kind: 'section', id: s.id, name: s.sectionname, pending: s.pending }))
  }
  return out
})
const selectable = computed(() => options.value.filter((o) => o.kind !== 'heading'))

function isSelected(o) {
  return o.id === props.activeId
}

async function openMenu() {
  open.value = true
  query.value = ''
  const at = selectable.value.findIndex(isSelected)
  highlighted.value = at >= 0 ? at : 0
  await nextTick()
  searchInput.value?.focus()
  scrollToHighlighted()
}
function closeMenu() {
  open.value = false
}
function choose(o) {
  emit('select', o.id)
  closeMenu()
}
function scrollToHighlighted() {
  nextTick(() => listEl.value?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' }))
}
function move(delta) {
  const n = selectable.value.length
  if (!n) return
  highlighted.value = (highlighted.value + delta + n) % n
  scrollToHighlighted()
}
function onKey(e) {
  if (e.key === 'ArrowDown') { e.preventDefault(); move(1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1) }
  else if (e.key === 'Enter') { e.preventDefault(); selectable.value[highlighted.value] && choose(selectable.value[highlighted.value]) }
  else if (e.key === 'Escape') { e.preventDefault(); closeMenu() }
}

watch(query, () => { highlighted.value = 0 })

function onOutside(e) {
  if (open.value && root.value && !root.value.contains(e.target)) closeMenu()
}
document.addEventListener('mousedown', onOutside)
onBeforeUnmount(() => document.removeEventListener('mousedown', onOutside))
</script>

<template>
  <div ref="root" class="relative">
    <label class="mb-1 block text-[11px] font-semibold uppercase tracking-wider text-slate-400">Section</label>
    <button
      type="button"
      class="flex w-full items-center gap-2.5 rounded-xl bg-white px-3.5 py-2.5 text-left shadow-sm ring-1 ring-slate-200 transition hover:ring-slate-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      aria-haspopup="listbox"
      :aria-expanded="open"
      @click="open ? closeMenu() : openMenu()"
    >
      <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><UserGroupIcon class="h-4 w-4" /></span>
      <span class="min-w-0 flex-1">
        <span class="block truncate text-sm font-semibold text-slate-900">
          {{ active ? `Grade ${active.levelid} - ${active.sectionname}` : 'All sections' }}
        </span>
        <span class="block text-xs text-slate-400">{{ active ? active.pending : total }} pending</span>
      </span>
      <ChevronUpDownIcon class="h-4 w-4 shrink-0 text-slate-400" />
    </button>

    <Transition
      enter-active-class="transition duration-150 ease-out"
      enter-from-class="opacity-0 -translate-y-1"
      leave-active-class="transition duration-100 ease-in"
      leave-to-class="opacity-0 -translate-y-1"
    >
      <div v-if="open" class="absolute left-0 right-0 z-40 mt-2 overflow-hidden rounded-xl bg-white shadow-xl ring-1 ring-slate-200 sm:min-w-[18rem]">
        <div class="relative border-b border-slate-100 p-2">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input
            ref="searchInput"
            v-model="query"
            type="search"
            placeholder="Find a section…"
            class="app-input pl-9"
            aria-label="Find a section"
            @keydown="onKey"
          />
        </div>

        <ul ref="listEl" class="max-h-72 overflow-y-auto p-1.5" role="listbox">
          <template v-for="(o, i) in options" :key="o.kind + (o.id ?? o.level ?? 'all')">
            <li v-if="o.kind === 'heading'" class="flex items-center justify-between px-3 pb-1 pt-3 text-[11px] font-semibold uppercase tracking-wider text-slate-400" role="presentation">
              <span>Grade {{ o.level }}</span>
              <span v-if="o.pending" class="tabular-nums text-amber-600">{{ o.pending }}</span>
            </li>
            <li
              v-else
              role="option"
              :aria-selected="isSelected(o)"
              :data-active="selectable[highlighted] === o"
              class="flex cursor-pointer items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition-colors"
              :class="[
                selectable[highlighted] === o ? 'bg-indigo-50' : 'hover:bg-slate-50',
                isSelected(o) ? 'font-semibold text-indigo-700' : o.pending ? 'text-slate-700' : 'text-slate-400',
              ]"
              @mouseenter="highlighted = selectable.indexOf(o)"
              @click="choose(o)"
            >
              <CheckIcon class="h-4 w-4 shrink-0" :class="isSelected(o) ? 'text-indigo-600' : 'text-transparent'" />
              <span class="min-w-0 flex-1 truncate">{{ o.kind === 'all' ? 'All sections' : o.name }}</span>
              <span
                v-if="o.pending"
                class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold tabular-nums text-amber-700"
              >{{ o.pending }}</span>
            </li>
          </template>
          <li v-if="!selectable.length" class="px-3 py-6 text-center text-sm text-slate-400">No section matches “{{ query }}”.</li>
        </ul>
      </div>
    </Transition>
  </div>
</template>
