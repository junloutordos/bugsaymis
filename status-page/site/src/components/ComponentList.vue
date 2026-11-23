<script setup>
import { computed, ref } from 'vue'
import { STATUS_LABEL, formatPct, formatShortDay } from '../format.js'
import UptimeBar from './UptimeBar.vue'
import LatencyChart from './LatencyChart.vue'

const props = defineProps({ components: { type: Array, required: true } })

const DOT = {
  operational: 'bg-ok',
  maintenance: 'bg-maint',
  degraded: 'bg-warn',
  partial_outage: 'bg-warn',
  major_outage: 'bg-bad',
  probe_blocked: 'bg-slate-400',
}
const TEXT = {
  operational: 'text-ok',
  maintenance: 'text-maint',
  degraded: 'text-[#9A6608] dark:text-warn',
  partial_outage: 'text-[#B35A12] dark:text-orange-400',
  major_outage: 'text-bad',
  probe_blocked: 'text-slate-500',
}

const groups = computed(() => {
  const order = []
  const map = new Map()
  for (const c of props.components) {
    if (!map.has(c.group)) { map.set(c.group, []); order.push(c.group) }
    map.get(c.group).push(c)
  }
  return order.map(name => ({ name, items: map.get(name) }))
})

// A young service has fewer than 90 (or 30) days of history. Say "since <first day>" instead of implying the
// percentage covers the whole window.
const history = (c) => {
  const withData = c.days.filter(d => d.uptime !== null)
  return { count: withData.length, since: withData.length ? formatShortDay(withData[0].date) : null }
}
const uptimeLabel = (c) => {
  if (c.uptime90 === null) return 'No uptime data yet'
  const h = history(c)
  return h.count < 90 ? `${formatPct(c.uptime90)} uptime since ${h.since}` : `${formatPct(c.uptime90)} uptime`
}

const open = ref(new Set())
const toggle = (id) => {
  const next = new Set(open.value)
  next.has(id) ? next.delete(id) : next.add(id)
  open.value = next
}
</script>

<template>
  <section aria-labelledby="components-heading">
    <h2 id="components-heading" class="sr-only">Services</h2>
    <div class="divide-y divide-slate-200 overflow-hidden rounded-xl border border-slate-200 bg-white dark:divide-white/10 dark:border-white/10 dark:bg-night-raised">
      <div v-for="g in groups" :key="g.name">
        <h3 class="bg-slate-50 px-5 py-2.5 text-sm font-semibold text-slate-600 dark:bg-white/5 dark:text-slate-300">{{ g.name }}</h3>
        <ul class="divide-y divide-slate-100 dark:divide-white/5">
          <li v-for="c in g.items" :key="c.id" class="px-5 py-5">
            <button
              type="button"
              class="flex w-full items-center justify-between gap-4 rounded text-left outline-none focus-visible:ring-2 focus-visible:ring-atlas"
              :aria-expanded="open.has(c.id)"
              :aria-controls="`detail-${c.id}`"
              @click="toggle(c.id)"
            >
              <span class="text-base font-semibold text-ink dark:text-white">{{ c.name }}</span>
              <span class="flex shrink-0 items-center gap-2 text-sm font-medium" :class="TEXT[c.status]">
                <span class="h-2.5 w-2.5 rounded-full" :class="DOT[c.status]" aria-hidden="true" />
                {{ STATUS_LABEL[c.status] ?? c.status }}
              </span>
            </button>

            <div class="mt-3.5"><UptimeBar :days="c.days" /></div>
            <div class="mt-2 flex items-center justify-between text-xs tabular-nums text-slate-500 dark:text-slate-400">
              <span>90 days ago</span>
              <span class="font-medium text-slate-700 dark:text-slate-200">{{ uptimeLabel(c) }}</span>
              <span>Today</span>
            </div>

            <div v-if="open.has(c.id)" :id="`detail-${c.id}`" class="mt-4 grid gap-5 border-t border-slate-100 pt-4 sm:grid-cols-[auto_1fr] dark:border-white/5">
              <dl class="grid grid-cols-2 gap-x-8 gap-y-1 text-sm tabular-nums sm:block">
                <div v-if="history(c).count >= 30"><dt class="text-slate-500 dark:text-slate-400">Last 30 days</dt><dd class="font-semibold text-ink dark:text-white">{{ formatPct(c.uptime30) }}</dd></div>
                <div :class="history(c).count >= 30 ? 'sm:mt-3' : ''">
                  <dt class="text-slate-500 dark:text-slate-400">{{ history(c).count >= 90 ? 'Last 90 days' : (history(c).since ? `Since ${history(c).since}` : 'Last 90 days') }}</dt>
                  <dd class="font-semibold text-ink dark:text-white">{{ formatPct(c.uptime90) }}</dd>
                </div>
              </dl>
              <LatencyChart :points="c.latency ?? []" />
            </div>
          </li>
        </ul>
      </div>
    </div>
  </section>
</template>
