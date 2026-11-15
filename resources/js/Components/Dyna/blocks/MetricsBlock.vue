<script setup>
import { ArrowDownIcon, ArrowUpIcon } from '@heroicons/vue/24/solid'

defineProps({ block: { type: Object, required: true } })
const tone = (d) => (d?.direction === 'up' ? (d.good === false ? 'text-red-600' : 'text-emerald-600') : d?.direction === 'down' ? (d.good === true ? 'text-emerald-600' : d.good === false ? 'text-red-600' : 'text-amber-600') : 'text-slate-500')
</script>

<template>
  <dl class="grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-slate-200 bg-slate-200 sm:grid-cols-3">
    <div v-for="m in block.items" :key="m.label" class="bg-white px-4 py-3">
      <dt class="text-xs text-slate-500">{{ m.label }}</dt>
      <dd class="mt-0.5 font-heading text-xl font-semibold tabular-nums text-slate-900">{{ m.value }}</dd>
      <p v-if="m.delta" :class="['mt-0.5 flex items-center gap-1 text-xs font-medium', tone(m.delta)]">
        <ArrowUpIcon v-if="m.delta.direction === 'up'" class="h-3 w-3" aria-hidden="true" /><ArrowDownIcon v-else-if="m.delta.direction === 'down'" class="h-3 w-3" aria-hidden="true" />
        {{ m.delta.text }}
      </p>
      <p v-if="m.hint" class="mt-0.5 text-[11px] text-slate-400">{{ m.hint }}</p>
    </div>
  </dl>
</template>
