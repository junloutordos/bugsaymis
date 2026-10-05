<script setup>
import { computed } from 'vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  reportKey: { type: String, required: true },
  filters: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})

const query = computed(() => {
  const params = {}
  Object.entries(props.filters).forEach(([k, v]) => { if (v !== null && v !== '') params[k] = v })
  return params
})
const href = (format) => route('reports.export', { key: props.reportKey, format, ...query.value })
const BTN = 'inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50'
const FORMATS = [{ k: 'pdf', l: 'PDF' }, { k: 'xlsx', l: 'Excel' }, { k: 'csv', l: 'CSV' }]
</script>

<template>
  <div class="flex flex-wrap items-center gap-2">
    <template v-for="f in FORMATS" :key="f.k">
      <span v-if="disabled" :class="[BTN, 'cursor-not-allowed opacity-50']"><ArrowDownTrayIcon class="h-4 w-4" />{{ f.l }}</span>
      <a v-else :href="href(f.k)" :class="BTN" :target="f.k === 'pdf' ? '_blank' : undefined"><ArrowDownTrayIcon class="h-4 w-4" />{{ f.l }}</a>
    </template>
  </div>
</template>
