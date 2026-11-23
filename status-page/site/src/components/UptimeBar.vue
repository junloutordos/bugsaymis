<script setup>
import { DAY_LABEL, formatDay, formatPct } from '../format.js'

defineProps({ days: { type: Array, required: true } })

const COLOR = {
  up: 'bg-ok',
  degraded: 'bg-warn',
  down: 'bg-bad',
  maintenance: 'bg-maint',
  nodata: 'bg-nodata dark:bg-white/15',
}

const label = (d) => {
  const base = `${formatDay(d.date)}: ${DAY_LABEL[d.state] ?? d.state}`
  return d.uptime === null ? base : `${base}, ${formatPct(d.uptime)} uptime`
}

// Keep the detail card inside the ribbon at both ends.
const tipSide = (i, n) => (i < 12 ? 'left-0' : i > n - 13 ? 'right-0' : 'left-1/2 -translate-x-1/2')
</script>

<template>
  <ul class="flex h-9 items-stretch gap-px sm:gap-[3px]" role="list">
    <li
      v-for="(d, i) in days"
      :key="d.date"
      :aria-label="label(d)"
      tabindex="0"
      class="group relative flex-1 rounded-[3px] outline-none transition-transform hover:scale-y-110 focus-visible:ring-2 focus-visible:ring-atlas focus-visible:ring-offset-1 dark:focus-visible:ring-offset-night-raised"
      :class="COLOR[d.state] ?? COLOR.nodata"
    >
      <span
        aria-hidden="true"
        class="pointer-events-none invisible absolute bottom-full z-10 mb-2 w-max max-w-[15rem] rounded-md bg-ink px-3 py-2 text-xs leading-snug text-white shadow-lg group-hover:visible group-focus-visible:visible dark:bg-white dark:text-ink"
        :class="tipSide(i, days.length)"
      >
        <span class="block font-semibold">{{ formatDay(d.date) }}</span>
        <span class="block">{{ DAY_LABEL[d.state] ?? d.state }}<template v-if="d.uptime !== null">, {{ formatPct(d.uptime) }}</template></span>
      </span>
    </li>
  </ul>
</template>
