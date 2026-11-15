<script setup>
import { computed, ref } from 'vue'
import { ArrowDownTrayIcon, CheckIcon, ClipboardDocumentIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ block: { type: Object, required: true } })
const copied = ref(false)

const num = (v) => Number(v).toLocaleString('en-PH')
const fmt = (col, v) => {
  if (v === null || v === undefined || v === '') return '—'
  if (col.format === 'number') return num(v)
  if (col.format === 'percent') return `${Number(v).toLocaleString('en-PH', { maximumFractionDigits: 1 })}%`
  if (col.format === 'money') return `₱${Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
  if (col.format === 'date') return new Date(v).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  return String(v)
}
const right = (col) => ['number', 'percent', 'money'].includes(col.format) || col.align === 'right'
const plain = computed(() => props.block.rows.map((r) => props.block.columns.map((c) => fmt(c, r[c.key]))))

const copy = async () => {
  const lines = [props.block.columns.map((c) => c.label), ...plain.value].map((r) => r.join('\t')).join('\n')
  try { await navigator.clipboard.writeText(lines); copied.value = true; setTimeout(() => { copied.value = false }, 1500) } catch { /* blocked */ }
}
const csv = () => {
  const esc = (v) => `"${String(v).replace(/"/g, '""')}"`
  const body = [props.block.columns.map((c) => c.label), ...plain.value].map((r) => r.map(esc).join(',')).join('\r\n')
  const url = URL.createObjectURL(new Blob(['﻿' + body], { type: 'text/csv;charset=utf-8' }))
  const a = Object.assign(document.createElement('a'), { href: url, download: `${(props.block.csv_name || props.block.title || 'dyna-table').toString().replace(/[^\w-]+/g, '-')}.csv` })
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
const btn = 'inline-flex h-7 items-center gap-1 rounded-md px-2 text-xs font-medium text-slate-500 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500'
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200 bg-white" :aria-label="block.title || 'Table'">
    <header class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-2.5">
      <div class="min-w-0">
        <h3 v-if="block.title" class="truncate font-heading text-sm font-semibold text-slate-900">{{ block.title }}</h3>
        <p v-if="block.note" class="truncate text-xs text-slate-500">{{ block.note }}</p>
      </div>
      <div class="flex shrink-0 gap-0.5">
        <button type="button" :class="btn" @click="copy"><CheckIcon v-if="copied" class="h-3.5 w-3.5 text-emerald-600" /><ClipboardDocumentIcon v-else class="h-3.5 w-3.5" /> {{ copied ? 'Copied' : 'Copy' }}</button>
        <button type="button" :class="btn" @click="csv"><ArrowDownTrayIcon class="h-3.5 w-3.5" /> CSV</button>
      </div>
    </header>
    <div class="max-h-96 overflow-auto">
      <table class="min-w-full text-sm">
        <thead class="sticky top-0 bg-slate-50">
          <tr><th v-for="c in block.columns" :key="c.key" scope="col" :class="['whitespace-nowrap px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500', right(c) ? 'text-right' : 'text-left']">{{ c.label }}</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="(r, i) in block.rows" :key="i" class="hover:bg-slate-50/60">
            <td v-for="c in block.columns" :key="c.key" :class="['px-4 py-2 text-slate-700', right(c) ? 'text-right tabular-nums' : '']">{{ fmt(c, r[c.key]) }}</td>
          </tr>
        </tbody>
        <tfoot v-if="block.totals" class="border-t-2 border-slate-200 bg-slate-50 font-semibold text-slate-900">
          <tr><td v-for="(c, i) in block.columns" :key="c.key" :class="['px-4 py-2', right(c) ? 'text-right tabular-nums' : '']">{{ i === 0 && block.totals[c.key] === undefined ? 'Total' : fmt(c, block.totals[c.key]) }}</td></tr>
        </tfoot>
      </table>
    </div>
  </section>
</template>
