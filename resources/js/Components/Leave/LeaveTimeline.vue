<script setup>
import { computed } from 'vue'
import { buildBars, typeFamily } from '@/Composables/leaveTimeline.js'

// rows: monitor rows · days: ISO dates of the window · today: ISO date
const props = defineProps({ rows: Array, days: Array, today: String })
const emit = defineEmits(['recall'])

const FAMILY = { vacation: 'bg-indigo-200 text-indigo-900', sick: 'bg-slate-300 text-slate-800', other: 'bg-teal-200 text-teal-900' }
const HATCH = 'repeating-linear-gradient(135deg, #fecaca 0 4px, #fff 4px 8px)'

const cols = computed(() => `repeat(${props.days.length}, minmax(26px, 1fr))`)
const dayInfo = computed(() => props.days.map((d, i) => {
  const dt = new Date(`${d}T00:00:00`)
  return { d, i, n: dt.getDate(), wk: [0, 6].includes(dt.getDay()), today: d === props.today, first: i === 0 || dt.getDate() === 1, month: dt.toLocaleDateString('en-PH', { month: 'short' }) }
}))
const barsFor = (row) => buildBars(row, props.days)
const todayCol = computed(() => props.days.indexOf(props.today))
</script>

<template>
  <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
    <div class="min-w-[860px]">
      <!-- Header: month + day numbers -->
      <div class="grid border-b border-slate-200 bg-slate-50/70" style="grid-template-columns: 200px 1fr">
        <div class="sticky left-0 z-10 bg-slate-50 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Employee</div>
        <div class="grid" :style="{ gridTemplateColumns: cols }">
          <div v-for="c in dayInfo" :key="c.d" class="px-0.5 py-1.5 text-center" :class="c.wk ? 'bg-slate-100/70' : ''">
            <span class="block h-3 text-[9px] font-semibold uppercase leading-3 text-slate-400">{{ c.first ? c.month : '' }}</span>
            <span class="mx-auto mt-0.5 flex h-5 w-5 items-center justify-center rounded-full text-[11px] tabular-nums"
              :class="c.today ? 'bg-indigo-600 font-semibold text-white' : 'text-slate-500'">{{ c.n }}</span>
          </div>
        </div>
      </div>

      <!-- Rows -->
      <div v-for="row in rows" :key="row.id" class="grid border-b border-slate-100 last:border-0 hover:bg-slate-50/50" style="grid-template-columns: 200px 1fr">
        <div class="sticky left-0 z-10 flex min-w-0 items-center justify-between gap-2 bg-white px-4 py-2.5">
          <div class="min-w-0">
            <a :href="row.show_url" class="block truncate text-sm font-medium text-slate-900 hover:text-indigo-700">{{ row.name }}</a>
            <p class="truncate text-[11px] text-slate-500">{{ row.division }} · {{ row.type_name }}</p>
          </div>
          <button v-if="row.can_recall && !row.open_recall" type="button" class="shrink-0 rounded-md border border-slate-200 px-2 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="emit('recall', row)">Recall</button>
          <span v-else-if="row.open_recall" class="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700">Pending</span>
        </div>
        <div class="relative grid items-center py-2" :style="{ gridTemplateColumns: cols }">
          <!-- weekend shading + today line sit behind the bars -->
          <div v-for="c in dayInfo" :key="c.d" class="pointer-events-none absolute inset-y-0" :class="c.wk ? 'bg-slate-100/60' : ''"
            :style="{ left: `${(c.i / days.length) * 100}%`, width: `${100 / days.length}%` }" />
          <div v-if="todayCol >= 0" class="pointer-events-none absolute inset-y-0 w-px bg-indigo-400/70" :style="{ left: `${((todayCol + 0.5) / days.length) * 100}%` }" />
          <div v-for="(b, i) in barsFor(row)" :key="i" class="relative z-[1] mx-px h-6 rounded-md"
            :class="b.recalled ? 'border border-red-300' : FAMILY[typeFamily(row.type_code)]"
            :style="{ gridColumn: `${b.start + 1} / span ${b.span}`, gridRow: 1, background: b.recalled ? HATCH : undefined }"
            :title="b.recalled ? 'Recalled' : `${row.type_name}`">
            <span v-if="!b.recalled && b.span > 2" class="px-1.5 text-[11px] font-medium leading-6">{{ row.type_code }}</span>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
