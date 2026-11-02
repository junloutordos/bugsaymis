<script setup>
import { computed } from 'vue'
import { LockClosedIcon } from '@heroicons/vue/24/outline'

// The running computation shown while adding/editing a function: every function in the pool, before -> after.
const props = defineProps({
  preview: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  poolName: { type: String, default: 'Core' },
})

const fmt = (n) => (n === null || n === undefined) ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

const summary = computed(() => {
  const p = props.preview
  if (!p) return ''
  if (p.over) return `Too high. Only ${fmt(p.room)}% is left after the other fixed weights.`
  const autos = p.rows.filter(r => r.mode !== 'locked')
  if (autos.length && Math.abs(p.total - 100) < 0.01) {
    const locked = p.rows.filter(r => r.mode === 'locked')
    return locked.length
      ? `${locked.length} fixed, the other ${autos.length} share what is left.`
      : `${p.rows.length} ${p.rows.length === 1 ? 'function' : 'functions'} share the ${props.poolName} pool.`
  }
  return Math.abs(p.total - 100) < 0.01 ? '' : `${fmt(100 - p.total)}% of the ${props.poolName} pool stays unassigned.`
})
</script>

<template>
  <div class="rounded-lg border border-slate-200 bg-slate-50/60">
    <div class="flex items-center justify-between px-3 py-2 border-b border-slate-200">
      <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ poolName }} weights after saving</p>
      <span v-if="loading" class="text-xs text-slate-400">Updating…</span>
    </div>

    <ul v-if="preview" class="divide-y divide-slate-100 max-h-44 overflow-y-auto">
      <li v-for="r in preview.rows" :key="r.id"
          :class="['flex items-center justify-between gap-3 px-3 py-1.5 text-sm', r.is_target ? 'bg-indigo-50/70' : '']">
        <span class="min-w-0 truncate" :class="r.is_target ? 'font-medium text-slate-900' : 'text-slate-600'">
          {{ r.label }}
          <LockClosedIcon v-if="r.mode === 'locked'" class="inline w-3.5 h-3.5 -mt-0.5 text-slate-500" />
        </span>
        <span class="shrink-0 tabular-nums text-xs">
          <span v-if="r.before !== null && r.before !== r.after && !r.is_target" class="text-slate-400 line-through mr-1.5">{{ fmt(r.before) }}</span>
          <span :class="r.is_target ? 'font-semibold text-indigo-700' : 'text-slate-700'">{{ fmt(r.after) }}%</span>
        </span>
      </li>
    </ul>
    <p v-else class="px-3 py-3 text-sm text-slate-400">Calculating…</p>

    <div v-if="preview" class="flex items-center justify-between gap-3 px-3 py-2 border-t border-slate-200">
      <p :class="['text-xs', preview.over ? 'text-danger-600 font-medium' : 'text-slate-500']">{{ summary }}</p>
      <p :class="['text-sm font-semibold tabular-nums', preview.over ? 'text-danger-600' : (Math.abs(preview.total - 100) < 0.01 ? 'text-success-700' : 'text-slate-700')]">
        {{ fmt(preview.total) }}%
      </p>
    </div>
  </div>
</template>
