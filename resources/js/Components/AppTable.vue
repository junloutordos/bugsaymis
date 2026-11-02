<script setup>
/**
 * AppTable — the authoritative table component for Atlas.
 *
 * Provides the full shell: card wrapper, scroll container, thead/tbody
 * semantics, loading skeleton, and optional empty/footer slots.
 *
 * Slots:
 *   head       — <tr> with <th> cells (required)
 *   default    — one or more <tr> rows (required)
 *   empty      — shown when isEmpty=true; defaults to a centred "No records" message
 *   footer     — bottom area (pagination, totals, etc.)
 *   mobileCard — optional; when provided, the <table> is hidden below the `sm`
 *                breakpoint and this slot (a stack of cards) renders instead,
 *                so the table stays desktop-only while mobile gets a card list.
 *
 * Props:
 *   loading      — show shimmer skeleton rows instead of slot content
 *   isEmpty      — when true shows the empty slot instead of body rows
 *   skeletonCols — number of skeleton columns while loading (default 5)
 *   card         — wrap in the standard bg-white card shell (default true)
 *
 * Example:
 *   <AppTable :loading="loading" :is-empty="!items.length">
 *     <template #head>
 *       <th :class="TH">Name</th>
 *       <th :class="TH_C">Status</th>
 *     </template>
 *     <tr v-for="item in items" :key="item.id" :class="TR_CLICK" @click="open(item)">
 *       <td :class="TD">{{ item.name }}</td>
 *       <td :class="TD + ' text-center'">{{ item.status }}</td>
 *     </tr>
 *     <template #empty>
 *       <EmptyState title="No items found" />
 *     </template>
 *     <template #footer>
 *       <PaginationControl :current-page="page" :total-pages="total" @prev="page--" @next="page++" />
 *     </template>
 *   </AppTable>
 */
import { ref, onMounted, onBeforeUnmount, nextTick, useSlots } from 'vue'
import { InboxIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  loading:      { type: Boolean, default: false },
  isEmpty:      { type: Boolean, default: false },
  skeletonCols: { type: Number,  default: 5 },
  card:         { type: Boolean, default: true },
  stickyFirst:  { type: Boolean, default: false }, // pin the first column while scrolling sideways on phones
  stack:        { type: Boolean, default: true },  // phones: tables without a mobileCard slot render as stacked cards (set false for dense grids)
})

const slots = useSlots()
const useSlotsHasCard = !!slots.mobileCard
const skeletonWidths = ['w-3/4', 'w-1/2', 'w-2/3', 'w-4/5', 'w-1/3']
const widthFor = (i) => skeletonWidths[i % skeletonWidths.length]

// Edge fades tell the user a wide table scrolls sideways
const scroller = ref(null)
const tableEl = ref(null)
const stacked = ref(false)

// Phone card mode: copy each header label onto its cells so CSS can show "Label  value" rows.
// Only simple tables qualify (one header row, no spanning header cells, <= 12 columns).
let mo = null
const labelCells = () => {
  const t = tableEl.value
  if (!t || !props.stack || useSlotsHasCard) return
  const heads = t.querySelectorAll('thead tr')
  const ths = heads.length === 1 ? [...heads[0].children] : []
  const ok = ths.length > 0 && ths.length <= 12 && ths.every((th) => !th.colSpan || th.colSpan === 1)
  stacked.value = ok
  if (!ok) return
  const labels = ths.map((th) => (th.getAttribute('data-label') ?? th.textContent ?? '').replace(/\s+/g, ' ').trim())
  t.querySelectorAll('tbody tr').forEach((tr) => {
    ;[...tr.children].forEach((td, i) => {
      if (td.colSpan > 1) { td.removeAttribute('data-label'); td.dataset.span = '1'; return }
      const l = labels[i] ?? ''
      if (td.getAttribute('data-label') !== l) td.setAttribute('data-label', l)
    })
  })
}
const fade = ref('')
const measure = () => {
  const el = scroller.value
  if (!el) return
  const l = el.scrollLeft > 4
  const r = el.scrollLeft + el.clientWidth < el.scrollWidth - 4
  fade.value = l && r ? 'scroll-fade-lr' : l ? 'scroll-fade-l' : r ? 'scroll-fade-r' : ''
}
onMounted(() => {
  nextTick(() => { measure(); labelCells() })
  if (tableEl.value && props.stack && !useSlotsHasCard) {
    mo = new MutationObserver(() => labelCells())
    mo.observe(tableEl.value, { childList: true, subtree: true })
  }
  scroller.value?.addEventListener('scroll', measure, { passive: true })
  window.addEventListener('resize', measure)
})
onBeforeUnmount(() => {
  mo?.disconnect()
  scroller.value?.removeEventListener('scroll', measure)
  window.removeEventListener('resize', measure)
})
</script>

<template>
  <!-- Outer card shell (optional) -->
  <div :class="card ? 'bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden' : ''">

    <!-- Horizontal scroll container -->
    <div ref="scroller" :class="['overflow-x-auto', stacked ? '' : fade, $slots.mobileCard ? 'hidden sm:block' : '']">
      <table ref="tableEl" :class="['min-w-full divide-y divide-slate-100 text-sm', stickyFirst ? 'table-sticky-first' : '', stacked ? 'table-stack' : '']">

        <!-- Header -->
        <thead class="bg-slate-50/80 border-b border-slate-200/60">
          <slot name="head" />
        </thead>

        <!-- Body: loading skeleton -->
        <tbody v-if="loading" class="divide-y divide-slate-100 bg-white">
          <tr v-for="r in 5" :key="r" class="animate-pulse">
            <td v-for="c in skeletonCols" :key="c" class="px-4 py-3">
              <div class="h-3.5 rounded-full bg-slate-200" :class="widthFor(c)" />
            </td>
          </tr>
        </tbody>

        <!-- Body: empty state -->
        <tbody v-else-if="isEmpty" class="bg-white">
          <tr>
            <td :colspan="skeletonCols" class="py-16 text-center">
              <slot name="empty">
                <span class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-slate-50 ring-1 ring-slate-100">
                  <InboxIcon class="h-7 w-7 text-slate-300" />
                </span>
                <p class="text-sm font-medium text-slate-500">No records found</p>
              </slot>
            </td>
          </tr>
        </tbody>

        <!-- Body: normal rows -->
        <tbody v-else class="divide-y divide-slate-100 bg-white">
          <slot />
        </tbody>

      </table>
    </div>

    <!-- Mobile card list (opt-in via the mobileCard slot) -->
    <div v-if="$slots.mobileCard" class="sm:hidden divide-y divide-slate-100 bg-white">
      <div v-if="loading" class="p-4 space-y-4">
        <div v-for="r in 4" :key="r" class="animate-pulse space-y-2">
          <div class="h-3.5 w-2/3 rounded-full bg-slate-200" />
          <div class="h-3 w-1/2 rounded-full bg-slate-200" />
        </div>
      </div>
      <div v-else-if="isEmpty" class="py-16 text-center px-4">
        <slot name="empty">
          <span class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-slate-50 ring-1 ring-slate-100">
            <InboxIcon class="h-7 w-7 text-slate-300" />
          </span>
          <p class="text-sm font-medium text-slate-500">No records found</p>
        </slot>
      </div>
      <slot v-else name="mobileCard" />
    </div>

    <!-- Footer (pagination, totals, etc.) -->
    <div v-if="$slots.footer" class="border-t border-slate-100 bg-white">
      <slot name="footer" />
    </div>

  </div>
</template>
