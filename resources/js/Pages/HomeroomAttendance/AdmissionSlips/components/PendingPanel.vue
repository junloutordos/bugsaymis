<script setup>
import { ref, reactive, computed, watch } from 'vue'
import {
  ClipboardDocumentCheckIcon,
  ArchiveBoxArrowDownIcon,
  ChevronDownIcon,
  MagnifyingGlassIcon,
  CheckCircleIcon,
  XMarkIcon,
} from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import TypeBadge from './TypeBadge.vue'
import { formatDate, formatWeekday, initials, sourceHint, MAX_CLOSE_BATCH } from './slipUi'

const props = defineProps({
  items: { type: Array, required: true },
  selected: { type: Array, default: () => [] },
  showSection: { type: Boolean, default: false },
  quarterLabel: { type: String, default: '' },
})
const emit = defineEmits(['update:selected', 'issue', 'close', 'close-all'])

const PER_PAGE = ref(10)
const search = ref('')
const typeFilter = ref('')
const page = ref(1)
const openOverride = reactive({})

const sel = computed(() => new Set(props.selected))

const typeCounts = computed(() => {
  const counts = new Map()
  props.items.forEach((i) => counts.set(i.infraction_type_label, (counts.get(i.infraction_type_label) ?? 0) + 1))
  return [...counts].sort((a, b) => b[1] - a[1])
})

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.items.filter((i) => {
    if (typeFilter.value && i.infraction_type_label !== typeFilter.value) return false
    if (!q) return true
    return i.student_name.toLowerCase().includes(q)
      || i.infraction_type_label.toLowerCase().includes(q)
      || (i.subjects ?? []).some((s) => s.toLowerCase().includes(q))
  })
})

const groups = computed(() => {
  const map = new Map()
  for (const it of filtered.value) {
    if (!map.has(it.student_id)) map.set(it.student_id, { id: it.student_id, name: it.student_name, section: it.section_label, items: [] })
    map.get(it.student_id).items.push(it)
  }
  return [...map.values()]
    .sort((a, b) => a.name.localeCompare(b.name))
    .map((g) => ({ ...g, items: [...g.items].sort((a, b) => b.date.localeCompare(a.date)) }))
})

const totalPages = computed(() => Math.max(1, Math.ceil(groups.value.length / PER_PAGE.value)))
const pageGroups = computed(() => groups.value.slice((page.value - 1) * PER_PAGE.value, page.value * PER_PAGE.value))

watch([search, typeFilter], () => { page.value = 1 })
watch(groups, () => { if (page.value > totalPages.value) page.value = totalPages.value })

function isOpen(g) {
  return openOverride[g.id] ?? g.items.length <= 4
}
function toggleOpen(g) {
  openOverride[g.id] = !isOpen(g)
}

function groupState(g) {
  const n = g.items.filter((i) => sel.value.has(i.item_key)).length
  return n === 0 ? 'none' : n === g.items.length ? 'all' : 'some'
}

function setSelected(keys) {
  emit('update:selected', [...keys])
}
function toggleItem(item) {
  const next = new Set(sel.value)
  next.has(item.item_key) ? next.delete(item.item_key) : next.add(item.item_key)
  setSelected(next)
}
function toggleGroup(g) {
  const next = new Set(sel.value)
  const all = groupState(g) === 'all'
  g.items.forEach((i) => (all ? next.delete(i.item_key) : next.add(i.item_key)))
  setSelected(next)
}

const allFilteredSelected = computed(() => filtered.value.length > 0 && filtered.value.every((i) => sel.value.has(i.item_key)))
function selectAllFiltered() {
  setSelected(allFilteredSelected.value ? [] : filtered.value.map((i) => i.item_key))
}

const selectedItems = computed(() => props.items.filter((i) => sel.value.has(i.item_key)))
const tooMany = computed(() => selectedItems.value.length > MAX_CLOSE_BATCH)

// Keep the selection to items that still exist after a reload.
watch(() => props.items, (items) => {
  const keys = new Set(items.map((i) => i.item_key))
  const kept = props.selected.filter((k) => keys.has(k))
  if (kept.length !== props.selected.length) setSelected(kept)
})
</script>

<template>
  <div>
    <!-- Toolbar -->
    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div class="relative w-full sm:max-w-xs">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
        <input v-model="search" type="search" placeholder="Search student, type or subject…" class="app-input pl-9" />
      </div>
      <div class="flex items-center gap-2">
        <label class="flex cursor-pointer items-center gap-2 text-sm text-slate-600">
          <input
            type="checkbox"
            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            :checked="allFilteredSelected"
            :disabled="!filtered.length"
            @change="selectAllFiltered"
          />
          Select all {{ filtered.length }}
        </label>
        <AppButton v-if="items.length" variant="secondary" size="sm" @click="emit('close-all')">
          <ArchiveBoxArrowDownIcon class="h-4 w-4" /> Close all {{ items.length }} remaining…
        </AppButton>
      </div>
    </div>

    <!-- Type filter chips -->
    <div v-if="typeCounts.length > 1" class="mb-4 flex flex-wrap gap-2">
      <button
        type="button"
        class="rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset transition-colors"
        :class="typeFilter === '' ? 'bg-slate-800 text-white ring-slate-800' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50'"
        @click="typeFilter = ''"
      >All <span class="ml-1 tabular-nums opacity-70">{{ items.length }}</span></button>
      <button
        v-for="[label, count] in typeCounts"
        :key="label"
        type="button"
        class="rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset transition-colors"
        :class="typeFilter === label ? 'bg-slate-800 text-white ring-slate-800' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50'"
        @click="typeFilter = typeFilter === label ? '' : label"
      >{{ label }} <span class="ml-1 tabular-nums opacity-70">{{ count }}</span></button>
    </div>

    <!-- Empty -->
    <div v-if="!items.length" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <EmptyState :icon="CheckCircleIcon" title="All caught up" :subtitle="`Nothing is waiting for a Class Admission Slip${quarterLabel ? ' in ' + quarterLabel : ''}.`" />
    </div>
    <div v-else-if="!groups.length" class="rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <EmptyState title="No matches" subtitle="Try a different search or clear the type filter." />
    </div>

    <!-- Student groups -->
    <div v-else class="space-y-3 pb-20">
      <section
        v-for="g in pageGroups"
        :key="g.id"
        class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70 transition-shadow hover:shadow-md"
      >
        <header class="flex cursor-pointer items-center gap-3 bg-gradient-to-r from-slate-50 to-white px-4 py-3" @click="toggleOpen(g)">
          <input
            type="checkbox"
            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            :checked="groupState(g) === 'all'"
            :indeterminate.prop="groupState(g) === 'some'"
            :aria-label="`Select all items of ${g.name}`"
            @click.stop
            @change="toggleGroup(g)"
          />
          <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-xs font-bold text-indigo-700">{{ initials(g.name) }}</span>
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold text-slate-900">{{ g.name }}</p>
            <p v-if="showSection && g.section" class="truncate text-xs text-slate-500">Grade {{ g.section }}</p>
          </div>
          <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold tabular-nums text-amber-700">{{ g.items.length }} pending</span>
          <ChevronDownIcon class="h-4 w-4 shrink-0 text-slate-400 transition-transform" :class="isOpen(g) ? 'rotate-180' : ''" />
        </header>

        <ul v-show="isOpen(g)" class="divide-y divide-slate-100">
          <li
            v-for="item in g.items"
            :key="item.item_key"
            class="flex flex-col gap-3 px-4 py-3 transition-colors sm:flex-row sm:items-center"
            :class="sel.has(item.item_key) ? 'bg-indigo-50/50' : 'hover:bg-slate-50/70'"
          >
            <div class="flex min-w-0 flex-1 items-start gap-3">
              <input
                type="checkbox"
                class="mt-1 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="sel.has(item.item_key)"
                :aria-label="`Select ${item.infraction_type_label} on ${formatDate(item.date)}`"
                @change="toggleItem(item)"
              />
              <div class="w-24 shrink-0">
                <p class="text-sm font-medium text-slate-800">{{ formatDate(item.date) }}</p>
                <p class="text-xs text-slate-400">{{ formatWeekday(item.date) }}</p>
              </div>
              <div class="min-w-0 flex-1">
                <TypeBadge :type="item.infraction_type" :label="item.infraction_type_label" />
                <p v-if="sourceHint(item)" class="mt-1 text-xs text-slate-400">{{ sourceHint(item) }}</p>
                <div v-if="item.subjects?.length" class="mt-1.5 flex flex-wrap gap-1">
                  <span v-for="s in item.subjects" :key="s" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-600">{{ s }}</span>
                </div>
              </div>
            </div>
            <div class="flex shrink-0 items-center gap-2 sm:justify-end">
              <AppButton size="sm" @click="emit('issue', item)">
                <ClipboardDocumentCheckIcon class="h-4 w-4" /> Issue slip
              </AppButton>
              <AppButton size="sm" variant="secondary" @click="emit('close', [item])">
                <ArchiveBoxArrowDownIcon class="h-4 w-4" /> Close
              </AppButton>
            </div>
          </li>
        </ul>
      </section>

      <PaginationControl
        :current-page="page"
        :total-pages="totalPages"
        :total="groups.length"
        @prev="page--"
        @next="page++"
        @page="page = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; page = 1"
      />
    </div>

    <!-- Bulk action bar -->
    <Transition
      enter-active-class="transition duration-150 ease-out"
      enter-from-class="translate-y-4 opacity-0"
      leave-active-class="transition duration-100 ease-in"
      leave-to-class="translate-y-4 opacity-0"
    >
      <div v-if="selectedItems.length" class="fixed inset-x-0 bottom-4 z-30 flex justify-center px-4">
        <div class="flex flex-wrap items-center gap-3 rounded-2xl bg-slate-900 px-4 py-3 text-white shadow-2xl ring-1 ring-white/10">
          <span class="text-sm font-medium tabular-nums">{{ selectedItems.length }} selected</span>
          <span v-if="tooMany" class="text-xs text-amber-300">Max {{ MAX_CLOSE_BATCH }} at a time. Use “Close all remaining” for more.</span>
          <button
            type="button"
            class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-slate-900 transition hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="tooMany"
            @click="emit('close', selectedItems)"
          >
            <ArchiveBoxArrowDownIcon class="h-4 w-4" /> Close without slip
          </button>
          <button type="button" class="rounded-lg p-1.5 text-slate-300 hover:bg-white/10 hover:text-white" aria-label="Clear selection" @click="setSelected([])">
            <XMarkIcon class="h-4 w-4" />
          </button>
        </div>
      </div>
    </Transition>
  </div>
</template>
