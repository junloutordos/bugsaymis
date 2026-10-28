<script setup>
defineProps({ tables: { type: Array, required: true } })

const th = 'bg-slate-50 px-3 py-2.5 text-xs font-semibold text-slate-500 uppercase tracking-wide'
const num = (c) => (['g2', 'pts', 'pct', 'int'].includes(c.type) ? 'tabular-nums' : '')
const sticky = (c, i) => (i === 1 && c.key === 'name' ? 'sticky left-0 z-[1]' : '')
const align = (c) => (c.align === 'right' ? 'text-right' : c.align === 'center' ? 'text-center' : 'text-left')

function fmt(type, v) {
  if (v === null || v === undefined || v === '') return ''
  if (typeof v === 'boolean') return v ? '✓' : ''
  if (typeof v === 'string') return v
  switch (type) {
    case 'g2': return (Math.floor(Math.round(v * 100 * 1e6) / 1e6) / 100).toFixed(2)   // grades truncate, never round up
    case 'pts': return v.toFixed(2)
    case 'pct': return `${(v * 100).toFixed(1)}%`
    default: return String(v)
  }
}
</script>

<template>
  <div class="space-y-6">
    <div v-for="(t, ti) in tables" :key="ti" class="overflow-hidden rounded-xl ring-1 ring-slate-200/70 bg-white shadow-sm">
      <div v-if="t.title" class="border-b border-slate-200 bg-slate-50 px-4 py-2 text-sm font-semibold text-slate-700">{{ t.title }}</div>
      <div class="max-h-[70vh] overflow-auto">
        <table class="min-w-full text-sm" :class="t.dense ? 'text-xs' : ''">
          <thead class="sticky top-0 z-[2] border-b border-slate-200"><tr>
            <th v-for="(c, ci) in t.columns" :key="c.key" :class="[th, align(c), sticky(c, ci), t.dense ? '!px-1 !py-1' : '']">{{ c.label }}</th>
          </tr>
          <tr v-if="t.subheader" class="bg-white">
            <th v-for="(c, ci) in t.columns" :key="c.key" :class="['border-b border-slate-200 px-3 py-1 text-[11px] font-medium normal-case tracking-normal text-slate-400 tabular-nums', align(c), sticky(c, ci), t.dense ? '!px-1' : '']">{{ t.subheader[c.key] ?? '' }}</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="(r, ri) in t.rows" :key="ri" :class="r._heading ? 'bg-slate-50' : 'bg-white even:bg-slate-50 hover:bg-indigo-50/40'">
              <td v-if="r._heading" :colspan="t.columns.length" class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide text-slate-600">{{ r._heading }}</td>
              <template v-else>
                <td v-for="(c, ci) in t.columns" :key="c.key" :class="['text-slate-800', num(c), align(c), sticky(c, ci) && 'bg-inherit', sticky(c, ci), t.dense ? 'px-1 py-1' : 'px-3 py-2']"><span v-if="r._tags?.[c.key]" class="mr-1.5 inline-block rounded px-1.5 py-0.5 align-middle text-[10px] font-semibold leading-none tracking-wide" :style="{ backgroundColor: r._tags[c.key].bg, color: r._tags[c.key].fg }">{{ r._tags[c.key].code }}</span>{{ fmt(c.type, r[c.key]) }}</td>
              </template>
            </tr>
            <tr v-if="!t.rows.length"><td :colspan="t.columns.length" class="px-3 py-8 text-center text-slate-400">None</td></tr>
          </tbody>
        </table>
      </div>
      <div v-if="t.legend?.length" class="space-y-1.5 border-t border-slate-100 px-4 py-2 text-xs text-slate-500">
        <div v-for="g in t.legend" :key="g.group" class="flex flex-wrap items-center gap-x-4 gap-y-1">
          <span class="font-semibold text-slate-600">{{ g.group }}</span>
          <span v-for="i in g.items" :key="i.code" class="inline-flex items-center gap-1.5">
            <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold leading-none tracking-wide" :style="{ backgroundColor: i.bg, color: i.fg }">{{ i.code }}</span>{{ i.name }}
          </span>
        </div>
      </div>
      <ul v-if="t.notes?.length" class="space-y-0.5 border-t border-slate-100 px-4 py-2 text-xs text-slate-500">
        <li v-for="(n, ni) in t.notes" :key="ni">{{ n }}</li>
      </ul>
    </div>
  </div>
</template>
