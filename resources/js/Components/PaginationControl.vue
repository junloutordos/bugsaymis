<script setup>
/**
 * PaginationControl — unified pagination for both local and server-side data.
 *
 * LOCAL pagination (client-side slice):
 *   <PaginationControl :current-page="page" :total-pages="pages" :total="items.length"
 *                      @prev="page--" @next="page++" @page="page = $event" />
 *
 * SERVER-SIDE pagination (Laravel paginator):
 *   <PaginationControl :links="paginator.links" :current-page="paginator.current_page"
 *                      :total-pages="paginator.last_page" :total="paginator.total"
 *                      @page="goToPage" />
 *   (links is the `data.links` array from a Laravel paginate() response)
 */
import { computed, getCurrentInstance, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  // ── Local pagination ──────────────────────────────────────────────────────
  currentPage: { type: Number, default: null },
  totalPages:  { type: Number, default: null },

  // ── Server-side pagination ────────────────────────────────────────────────
  /** Array of { url, label, active } from Laravel paginator */
  links: { type: Array, default: null },

  // ── Shared ────────────────────────────────────────────────────────────────
  /** Total record count */
  total: { type: Number, default: null },
  /** Rows per page: enables the "Showing 1–15 of 230" range text */
  perPage: { type: Number, default: null },
  /** Optional explicit range (Laravel paginator `from` / `to`) */
  from: { type: Number, default: null },
  to:   { type: Number, default: null },
  /** Opt-in rows-per-page menu, e.g. [10, 15, 25, 50] (needs per-page set) */
  pageSizes: { type: Array, default: null },
})

const emit = defineEmits(['prev', 'next', 'page', 'per-page'])
const instance = getCurrentInstance()
const page = usePage()
/** Page size: explicit prop, else the size the server just used (shared prop `perPage`) */
const effPer = computed(() => props.perPage ?? (props.pageSizes ? (Number(page.props?.perPage) || null) : null))

const jumpPage = ref('')

const normalizedCurrentPage = computed(() => {
  if (props.currentPage) return props.currentPage
  const active = props.links?.find((link) => link.active && /^\d+$/.test(stripHtml(link.label)))
  return active ? Number(stripHtml(active.label)) : null
})

const normalizedTotalPages = computed(() => {
  if (props.totalPages) return props.totalPages
  const pages = props.links
    ?.map((link) => stripHtml(link.label))
    .filter((label) => /^\d+$/.test(label))
    .map(Number) ?? []
  return pages.length ? Math.max(...pages) : null
})

const canJump = computed(() => Number(normalizedTotalPages.value) > 1)

/** Strip HTML from "Previous" / "Next" labels, keep &laquo;/&raquo; readable */
const isNavLink = (label) => label.includes('&laquo;') || label.includes('&raquo;')
const stripHtml = (label) => String(label ?? '').replace(/<[^>]*>/g, '').replace(/&laquo;|&raquo;/g, '').trim()
const hasPageListener = () => Boolean(instance?.vnode?.props?.onPage)

function pageUrlFromLinks(page) {
  const target = props.links?.find((link) => stripHtml(link.label) === String(page))
  if (target?.url) return target.url

  const sample = props.links?.find((link) => link.url)?.url
  if (!sample) return null

  const url = new URL(sample, window.location.origin)
  url.searchParams.set('page', String(page))
  return `${url.pathname}${url.search}${url.hash}`
}

const hasListener = (name) => Boolean(instance?.vnode?.props?.[name])
const isServer = computed(() => Boolean(props.links))
const cur = computed(() => Number(normalizedCurrentPage.value) || 1)
const last = computed(() => Number(normalizedTotalPages.value) || 1)

const range = computed(() => {
  if (props.total === null || props.total === 0) return null
  if (props.from !== null && props.to !== null) return { from: props.from, to: props.to }
  if (!effPer.value) return null
  const from = (cur.value - 1) * effPer.value + 1
  return { from, to: Math.min(props.total, cur.value * effPer.value) }
})

/** 1 … 4 5 [6] 7 8 … 20  (all pages when 7 or fewer) */
const pageItems = computed(() => {
  const n = last.value
  if (n <= 7) return Array.from({ length: n }, (_, i) => i + 1)
  const set = new Set([1, n, cur.value - 1, cur.value, cur.value + 1])
  if (cur.value <= 3) { set.add(2); set.add(3); set.add(4) }
  if (cur.value >= n - 2) { set.add(n - 1); set.add(n - 2); set.add(n - 3) }
  const nums = [...set].filter((p) => p >= 1 && p <= n).sort((x, y) => x - y)
  const out = []
  nums.forEach((p, i) => {
    if (i && p - nums[i - 1] > 1) out.push(p - nums[i - 1] === 2 ? p - 1 : '…')
    out.push(p)
  })
  return out
})

/** Menu options always include the page's current size (e.g. a 20-row default) */
const sizeOptions = computed(() => {
  if (!props.pageSizes) return []
  const set = new Set(props.pageSizes.map(Number))
  if (effPer.value) set.add(Number(effPer.value))
  return [...set].sort((a, b) => a - b)
})

const show = computed(() => last.value > 1 || (props.total !== null && props.total > 0))

function go(page) {
  const target = Math.min(last.value, Math.max(1, page))
  if (target === cur.value) return
  if (isServer.value && !hasListener('onPage')) {
    const url = pageUrlFromLinks(target)
    if (url) router.visit(url, { preserveState: true, replace: true })
    return
  }
  if (hasListener('onPage')) { emit('page', target); return }
  // Local pages that only listen to prev/next: step there
  const steps = Math.abs(target - cur.value)
  for (let i = 0; i < steps; i++) emit(target > cur.value ? 'next' : 'prev')
}
const step = (dir) => {
  if (isServer.value && !hasListener('onPage')) return go(cur.value + dir)
  if (!isServer.value && !hasListener('onPage')) return emit(dir > 0 ? 'next' : 'prev')
  go(cur.value + dir)
}

function changePerPage(e) {
  const n = Number(e.target.value)
  if (hasListener('onPerPage')) { emit('per-page', n); return }
  {
    const url = new URL(window.location.href)
    url.searchParams.set('per_page', String(n))
    url.searchParams.set('page', '1')
    router.visit(`${url.pathname}${url.search}${url.hash}`, { preserveState: true, replace: true })
  }
}

function submitJump() {
  const parsed = Number.parseInt(String(jumpPage.value), 10)
  if (Number.isNaN(parsed)) { jumpPage.value = String(cur.value); return }
  const page = Math.min(last.value, Math.max(1, parsed))
  jumpPage.value = String(page)
  go(page)
}

watch(normalizedCurrentPage, (page) => {
  jumpPage.value = page ? String(page) : ''
}, { immediate: true })
</script>

<template>
  <nav v-if="show" aria-label="Pagination"
    class="flex flex-col gap-3 border-t border-slate-100 bg-white px-4 py-3 text-xs text-slate-500 sm:flex-row sm:items-center sm:justify-between">

    <!-- Summary + rows per page -->
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 sm:justify-start">
      <p class="tabular-nums">
        <template v-if="range">
          Showing <span class="font-semibold text-slate-700">{{ range.from.toLocaleString('en-PH') }}–{{ range.to.toLocaleString('en-PH') }}</span>
          of <span class="font-semibold text-slate-700">{{ total.toLocaleString('en-PH') }}</span>
        </template>
        <template v-else-if="total !== null">
          <span class="font-semibold text-slate-700">{{ total.toLocaleString('en-PH') }}</span> records
          <span v-if="last > 1"> · Page {{ cur }} of {{ last }}</span>
        </template>
        <template v-else>Page {{ cur }} of {{ last }}</template>
      </p>
      <label v-if="pageSizes && effPer" class="flex items-center gap-1.5">
        <span class="text-slate-400">Rows</span>
        <select :value="effPer" @change="changePerPage"
          class="h-8 rounded-lg border border-slate-200 bg-white py-0 pl-2 pr-7 text-xs font-medium text-slate-700 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25">
          <option v-for="n in sizeOptions" :key="n" :value="n">{{ n }}</option>
        </select>
      </label>
    </div>

    <!-- Desktop pager -->
    <div v-if="last > 1" class="hidden items-center gap-3 sm:flex">
      <form v-if="last > 10" class="flex items-center gap-1.5" @submit.prevent="submitJump">
        <label class="text-slate-400" for="pg-jump">Go to</label>
        <input id="pg-jump" v-model="jumpPage" type="number" min="1" :max="last"
          class="h-8 w-14 rounded-lg border border-slate-200 bg-white px-2 text-center text-xs font-medium tabular-nums text-slate-700 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25" />
      </form>
      <div class="flex items-center gap-1">
        <button type="button" v-tip="'Previous page'" aria-label="Previous page" :disabled="cur <= 1" @click="step(-1)"
          class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:pointer-events-none disabled:opacity-35">
          <ChevronLeftIcon class="h-4 w-4" />
        </button>
        <template v-for="(p, i) in pageItems" :key="i">
          <span v-if="p === '…'" class="inline-flex h-8 w-6 items-center justify-center text-slate-400" aria-hidden="true">…</span>
          <button v-else type="button" :aria-current="p === cur ? 'page' : undefined" :aria-label="`Page ${p}`" @click="go(p)"
            :class="['inline-flex h-8 min-w-[2rem] items-center justify-center rounded-lg px-2 text-xs font-medium tabular-nums transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
              p === cur ? 'bg-indigo-50 font-semibold text-indigo-700 ring-1 ring-inset ring-indigo-200' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900']">
            {{ p }}
          </button>
        </template>
        <button type="button" v-tip="'Next page'" aria-label="Next page" :disabled="cur >= last" @click="step(1)"
          class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:pointer-events-none disabled:opacity-35">
          <ChevronRightIcon class="h-4 w-4" />
        </button>
      </div>
    </div>

    <!-- Phone pager -->
    <div v-if="last > 1" class="flex items-center justify-between gap-3 sm:hidden">
      <button type="button" :disabled="cur <= 1" @click="step(-1)"
        class="inline-flex h-11 flex-1 items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white text-sm font-medium text-slate-700 active:bg-slate-50 disabled:opacity-40">
        <ChevronLeftIcon class="h-4 w-4" /> Prev
      </button>
      <span class="shrink-0 text-xs font-medium tabular-nums text-slate-500">{{ cur }} / {{ last }}</span>
      <button type="button" :disabled="cur >= last" @click="step(1)"
        class="inline-flex h-11 flex-1 items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white text-sm font-medium text-slate-700 active:bg-slate-50 disabled:opacity-40">
        Next <ChevronRightIcon class="h-4 w-4" />
      </button>
    </div>
  </nav>
</template>
