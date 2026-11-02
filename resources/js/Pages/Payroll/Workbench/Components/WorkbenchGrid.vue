<script setup>
import { computed, nextTick, ref } from 'vue'
import { ChevronDownIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import FlagChip from './FlagChip.vue'

const props = defineProps({
  lines: { type: Array, required: true },
  components: { type: Array, required: true },
  canEdit: Boolean,
})
const emit = defineEmits(['open', 'commit'])

// ── column model ────────────────────────────────────────────────────────────
const collapsed = ref(new Set())

const groups = computed(() => {
  const order = []
  const map = {}
  for (const c of props.components) {
    if (!map[c.group]) { map[c.group] = []; order.push(c.group) }
    map[c.group].push(c)
  }
  return order.map((name) => ({ name, comps: map[name], collapsed: collapsed.value.has(name) }))
})

function toggle(name) {
  const s = new Set(collapsed.value)
  s.has(name) ? s.delete(name) : s.add(name)
  collapsed.value = s
}

const fmt = (v) => Number(v ?? 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const amountOf = (line, code) => line.amounts[code]?.amount ?? 0
const originOf = (line, code) => line.amounts[code]?.origin
const groupSum = (line, g) => g.comps.reduce((s, c) => s + amountOf(line, c.code), 0)

const DOT = { override: 'bg-warning-500', manual: 'bg-indigo-400', feed: 'bg-sky-400' }

// ── sections & totals ───────────────────────────────────────────────────────
const sections = computed(() => ['STAFF', 'FACULTY'].map((name) => {
  const rows = props.lines.filter((l) => l.section === name)
  return { name, rows, totals: totalsOf(rows) }
}).filter((s) => s.rows.length))

function totalsOf(rows) {
  const sum = (f) => rows.reduce((s, l) => s + f(l), 0)
  const byCode = {}
  for (const c of props.components) byCode[c.code] = sum((l) => amountOf(l, c.code))
  return { byCode, gross: sum((l) => l.gross), ded: sum((l) => l.total_deductions), net: sum((l) => l.net), first: sum((l) => l.first_half), second: sum((l) => l.second_half) }
}
const grand = computed(() => totalsOf(props.lines))
const groupTotal = (t, g) => g.comps.reduce((s, c) => s + t.byCode[c.code], 0)

// ── inline editing ──────────────────────────────────────────────────────────
const editing = ref(null) // { lineId, code }
const draft = ref('')
const inputs = {}

const flatCells = computed(() => groups.value.filter((g) => !g.collapsed).flatMap((g) => g.comps))

function begin(line, comp) {
  if (!props.canEdit) return
  editing.value = { lineId: line.id, code: comp.code }
  draft.value = String(amountOf(line, comp.code))
  nextTick(() => inputs[`${line.id}:${comp.code}`]?.select?.())
}

function commit(line, comp) {
  const cur = amountOf(line, comp.code)
  const next = Number(draft.value)
  editing.value = null
  if (draft.value === '' || Number.isNaN(next) || Math.round(next * 100) === Math.round(cur * 100)) return
  emit('commit', { line, comp, value: Math.round(next * 100) / 100 })
}

function move(line, comp, dRow, dCol) {
  commit(line, comp)
  const rows = sections.value.flatMap((x) => x.rows)
  const ri = rows.findIndex((l) => l.id === line.id) + dRow
  const ci = flatCells.value.findIndex((c) => c.code === comp.code) + dCol
  const nl = rows[ri]
  const nc = flatCells.value[ci]
  if (nl && nc) nextTick(() => begin(nl, nc))
}
</script>

<template>
  <div class="overflow-auto rounded-xl bg-white ring-1 ring-slate-200/70" style="max-height: 70vh">
    <table class="min-w-full border-separate border-spacing-0 text-sm">
      <thead class="sticky top-0 z-20">
        <tr class="bg-slate-50">
          <th rowspan="2" class="sticky left-0 z-30 w-12 border-b border-slate-200 bg-slate-50 px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">#</th>
          <th rowspan="2" class="sticky left-12 z-30 min-w-[230px] border-b border-r border-slate-200 bg-slate-50 px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-500">Employee</th>
          <th v-for="g in groups" :key="g.name" :colspan="g.collapsed ? 1 : g.comps.length"
            class="whitespace-nowrap border-b border-l border-slate-200 bg-slate-50 px-2 py-1.5 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
            <button type="button" class="inline-flex items-center gap-1 hover:text-indigo-700" :aria-expanded="!g.collapsed" @click="toggle(g.name)">
              <component :is="g.collapsed ? ChevronRightIcon : ChevronDownIcon" class="h-3.5 w-3.5" />
              {{ g.name }}
            </button>
          </th>
          <th colspan="2" class="whitespace-nowrap border-b border-l border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-semibold uppercase tracking-wide text-slate-600">Totals</th>
          <th colspan="2" class="whitespace-nowrap border-b border-l border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-semibold uppercase tracking-wide text-slate-600">Net pay</th>
        </tr>
        <tr class="bg-slate-50">
          <template v-for="g in groups" :key="g.name">
            <th v-if="g.collapsed" class="border-b border-l border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-medium text-slate-400">Sum</th>
            <th v-for="(c, i) in (g.collapsed ? [] : g.comps)" :key="c.code" :title="c.label"
              :class="['max-w-[120px] truncate whitespace-nowrap border-b border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-medium text-slate-500', i === 0 ? 'border-l' : '']">{{ c.label }}</th>
          </template>
          <th class="whitespace-nowrap border-b border-l border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-medium text-slate-500">Gross</th>
          <th class="whitespace-nowrap border-b border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-medium text-slate-500">Deductions</th>
          <th class="whitespace-nowrap border-b border-l border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-semibold text-slate-700">Net</th>
          <th class="whitespace-nowrap border-b border-slate-200 bg-slate-50 px-2 py-1.5 text-right text-[11px] font-medium text-slate-500">1st / 2nd half</th>
        </tr>
      </thead>

      <tbody>
        <template v-for="s in sections" :key="s.name">
          <tr>
            <td :colspan="groups.reduce((n, g) => n + (g.collapsed ? 1 : g.comps.length), 0) + 6" class="sticky left-0 border-b border-slate-200 bg-slate-100/70 px-3 py-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-600">{{ s.name === 'STAFF' ? 'Staff' : 'Faculty' }} · {{ s.rows.length }}</td>
          </tr>

          <tr v-for="l in s.rows" :key="l.id" class="group hover:bg-indigo-50/40">
            <td class="sticky left-0 z-10 border-b border-slate-100 bg-white px-3 py-2 text-xs tabular-nums text-slate-400 group-hover:bg-indigo-50/40">{{ l.serial }}</td>
            <td class="sticky left-12 z-10 border-b border-r border-slate-100 bg-white px-3 py-2 group-hover:bg-indigo-50/40">
              <button type="button" class="block w-full text-left" @click="emit('open', l)">
                <span class="block truncate font-medium text-slate-900 hover:text-indigo-700">{{ l.name }}</span>
                <span class="flex flex-wrap items-center gap-1">
                  <span class="text-xs text-slate-500">{{ l.position || '—' }}</span>
                  <FlagChip v-for="f in l.flags.slice(0, 2)" :key="f.code" :flag="f" />
                  <span v-if="l.flags.length > 2" class="text-[10px] text-slate-400">+{{ l.flags.length - 2 }}</span>
                </span>
              </button>
            </td>

            <template v-for="g in groups" :key="g.name">
              <td v-if="g.collapsed" class="border-b border-l border-slate-100 px-2 py-2 text-right tabular-nums text-slate-500">{{ fmt(groupSum(l, g)) }}</td>
              <template v-else>
                <td v-for="(c, i) in g.comps" :key="c.code"
                  :class="['relative border-b border-slate-100 py-1 pl-4 pr-2 text-right tabular-nums', i === 0 ? 'border-l' : '', canEdit ? 'cursor-text' : '']"
                  @click="begin(l, c)">
                  <input v-if="editing && editing.lineId === l.id && editing.code === c.code"
                    :ref="(el) => { if (el) inputs[`${l.id}:${c.code}`] = el }"
                    v-model="draft" type="number" step="0.01" inputmode="decimal"
                    class="w-24 rounded border border-indigo-400 bg-white px-1.5 py-1 text-right text-sm tabular-nums focus:outline-none focus:ring-2 focus:ring-indigo-500/30"
                    @keydown.enter.prevent="move(l, c, 1, 0)"
                    @keydown.down.prevent="move(l, c, 1, 0)"
                    @keydown.up.prevent="move(l, c, -1, 0)"
                    @keydown.tab.exact.prevent="move(l, c, 0, 1)"
                    @keydown.shift.tab.prevent="move(l, c, 0, -1)"
                    @keydown.esc.prevent="editing = null"
                    @blur="editing && commit(l, c)" />
                  <template v-else>
                    <span v-if="DOT[originOf(l, c.code)] && (amountOf(l, c.code) !== 0 || originOf(l, c.code) === 'override')" :class="['absolute left-1.5 top-1/2 h-1.5 w-1.5 -translate-y-1/2 rounded-full', DOT[originOf(l, c.code)]]" />
                    <span :class="amountOf(l, c.code) === 0 ? 'text-slate-300' : 'text-slate-800'">{{ fmt(amountOf(l, c.code)) }}</span>
                  </template>
                </td>
              </template>
            </template>

            <td class="border-b border-l border-slate-100 px-2 py-2 text-right tabular-nums text-slate-700">{{ fmt(l.gross) }}</td>
            <td class="border-b border-slate-100 px-2 py-2 text-right tabular-nums text-slate-700">{{ fmt(l.total_deductions) }}</td>
            <td :class="['border-b border-l border-slate-100 px-2 py-2 text-right font-semibold tabular-nums', l.net < 0 ? 'text-danger-600' : 'text-slate-900']">{{ fmt(l.net) }}</td>
            <td class="whitespace-nowrap border-b border-slate-100 px-2 py-2 text-right text-xs tabular-nums text-slate-500">{{ fmt(l.first_half) }} / {{ fmt(l.second_half) }}</td>
          </tr>

          <tr class="bg-slate-50/70">
            <td class="sticky left-0 z-10 border-b border-slate-200 bg-slate-50 px-3 py-2" />
            <td class="sticky left-12 z-10 border-b border-r border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Subtotal · {{ s.name === 'STAFF' ? 'Staff' : 'Faculty' }}</td>
            <template v-for="g in groups" :key="g.name">
              <td v-if="g.collapsed" class="border-b border-l border-slate-200 px-2 py-2 text-right text-xs tabular-nums text-slate-600">{{ fmt(groupTotal(s.totals, g)) }}</td>
              <template v-else>
                <td v-for="(c, i) in g.comps" :key="c.code" :class="['border-b border-slate-200 px-2 py-2 text-right text-xs tabular-nums text-slate-600', i === 0 ? 'border-l' : '']">{{ fmt(s.totals.byCode[c.code]) }}</td>
              </template>
            </template>
            <td class="border-b border-l border-slate-200 px-2 py-2 text-right text-xs font-medium tabular-nums text-slate-700">{{ fmt(s.totals.gross) }}</td>
            <td class="border-b border-slate-200 px-2 py-2 text-right text-xs font-medium tabular-nums text-slate-700">{{ fmt(s.totals.ded) }}</td>
            <td class="border-b border-l border-slate-200 px-2 py-2 text-right text-xs font-semibold tabular-nums text-slate-800">{{ fmt(s.totals.net) }}</td>
            <td class="border-b border-slate-200 px-2 py-2" />
          </tr>
        </template>
      </tbody>

      <tfoot class="sticky bottom-0 z-20">
        <tr class="bg-slate-900 text-white">
          <td class="sticky left-0 z-30 bg-slate-900 px-3 py-2.5" />
          <td class="sticky left-12 z-30 border-r border-slate-700 bg-slate-900 px-3 py-2.5 text-xs font-semibold uppercase tracking-wide">Total · {{ lines.length }}</td>
          <template v-for="g in groups" :key="g.name">
            <td v-if="g.collapsed" class="border-l border-slate-700 px-2 py-2.5 text-right text-xs tabular-nums">{{ fmt(groupTotal(grand, g)) }}</td>
            <template v-else>
              <td v-for="(c, i) in g.comps" :key="c.code" :class="['px-2 py-2.5 text-right text-xs tabular-nums', i === 0 ? 'border-l border-slate-700' : '']">{{ fmt(grand.byCode[c.code]) }}</td>
            </template>
          </template>
          <td class="border-l border-slate-700 px-2 py-2.5 text-right text-xs font-medium tabular-nums">{{ fmt(grand.gross) }}</td>
          <td class="px-2 py-2.5 text-right text-xs font-medium tabular-nums">{{ fmt(grand.ded) }}</td>
          <td class="border-l border-slate-700 px-2 py-2.5 text-right text-sm font-semibold tabular-nums">{{ fmt(grand.net) }}</td>
          <td class="whitespace-nowrap px-2 py-2.5 text-right text-xs tabular-nums text-slate-300">{{ fmt(grand.first) }} / {{ fmt(grand.second) }}</td>
        </tr>
      </tfoot>
    </table>
  </div>
</template>
