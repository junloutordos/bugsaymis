<script setup>
// What approving does to the employee's weights: each row before → after, the new or removed row stands out,
// and the pool total. Text carries the meaning; colour only reinforces it.
import { computed } from "vue"

const props = defineProps({
  preview: { type: Object, required: true }, // { rows: [{id,label,before,after,is_target}], total, keeps_accomplishments }
  isAdd: { type: Boolean, default: true },
})

const rows = computed(() => props.preview.rows ?? [])
const pct = (v) => (v === null || v === undefined ? "—" : `${Number(v).toFixed(2).replace(/\.00$/, "")}%`)
const total = computed(() => Math.min(100, Math.max(0, Number(props.preview.total ?? 0))))
</script>

<template>
  <section aria-label="Effect on weights">
    <h3 class="mb-2 text-sm font-semibold text-slate-800">Effect on weights</h3>
    <ul v-if="rows.length" class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
      <li v-for="r in rows" :key="r.id" :class="r.is_target ? 'bg-indigo-50/70' : ''" class="flex items-start justify-between gap-3 px-3 py-2">
        <span class="min-w-0 break-words" :class="r.is_target ? 'font-semibold text-indigo-900' : 'text-slate-700'">
          {{ r.label }}
          <span v-if="r.is_target" class="ml-1 rounded-full bg-indigo-600 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">{{ isAdd ? "New" : "Removed" }}</span>
        </span>
        <span class="shrink-0 whitespace-nowrap tabular-nums text-slate-600">
          <template v-if="r.is_target && !isAdd"><span class="line-through">{{ pct(r.before) }}</span> → gone</template>
          <template v-else>{{ pct(r.before) }} → <span class="font-semibold text-slate-900">{{ pct(r.after) }}</span></template>
        </span>
      </li>
    </ul>
    <p v-else class="text-sm text-slate-400">There are no other functions in this pool yet.</p>
    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-200" role="presentation"><div class="h-full rounded-full bg-indigo-600" :style="{ width: total + '%' }" /></div>
    <p class="mt-1 text-xs text-slate-500">Pool total after approval: {{ pct(preview.total) }}</p>
    <p v-if="!isAdd && preview.keeps_accomplishments" class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
      This row already has an accomplishment, so it stays on the IPCR. Approving only stops it being carried as a function.
    </p>
  </section>
</template>
