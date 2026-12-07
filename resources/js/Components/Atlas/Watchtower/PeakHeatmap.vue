<script setup>
/** Weekday × hour request heatmap, one Atlas Blue hue scaled by volume. cells[weekday Mon=0..6][hour 0..23]. */
import { withAlpha, BRAND } from '@/Utils/chartTheme'
import { hourLabel, num } from '@/Utils/watchtowerFormat'

const props = defineProps({ heatmap: { type: Object, required: true } }) // { cells, max, weekdays }

function cellStyle(v) {
  if (!v) return { background: '#f8fafc' } // slate-50
  return { background: withAlpha(BRAND, 0.12 + 0.88 * (v / props.heatmap.max)) }
}
const HOURS = Array.from({ length: 24 }, (_, h) => h)
const GRID = { gridTemplateColumns: 'repeat(24, minmax(0, 1fr))' }
</script>

<template>
  <div class="overflow-x-auto pb-1">
    <div class="min-w-[640px]">
      <div class="ml-10 grid gap-[3px] text-[9px] text-slate-400" :style="GRID">
        <span v-for="h in HOURS" :key="h" class="text-center">{{ h % 3 === 0 ? h : '' }}</span>
      </div>
      <div v-for="(row, d) in heatmap.cells" :key="d" class="mt-[3px] flex items-center gap-1">
        <span class="w-9 shrink-0 text-[11px] font-medium text-slate-500">{{ heatmap.weekdays[d] }}</span>
        <div class="grid flex-1 gap-[3px]" :style="GRID">
          <span
            v-for="(v, h) in row" :key="h"
            class="h-6 rounded-[4px]"
            :style="cellStyle(v)"
            :title="`${heatmap.weekdays[d]} ${hourLabel(h)} — ${num(v)} requests`"
          />
        </div>
      </div>
      <div class="ml-10 mt-3 flex items-center gap-2 text-[10px] text-slate-400">
        Fewer
        <span v-for="a in [0.12, 0.35, 0.6, 0.8, 1]" :key="a" class="h-3 w-5 rounded-[3px]" :style="{ background: withAlpha(BRAND, a) }" />
        More requests
      </div>
    </div>
  </div>
</template>
