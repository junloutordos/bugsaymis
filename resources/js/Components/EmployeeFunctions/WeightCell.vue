<script setup>
import { computed } from 'vue'
import { LockClosedIcon } from '@heroicons/vue/24/outline'

// A function's weight with a mini bar and its mode. A fixed (locked) weight can be handed back to the automatic split.
const props = defineProps({ fn: { type: Object, required: true }, busy: Boolean })
const emit = defineEmits(['reset'])

const weight = computed(() => props.fn.weight_percent === null || props.fn.weight_percent === undefined ? null : Number(props.fn.weight_percent))
const modeText = computed(() => ({ auto: 'Auto', by_units: 'By units', locked: 'Fixed' }[props.fn.weight_mode] ?? 'Auto'))
</script>

<template>
  <div v-if="fn.in_pool === false" class="text-xs text-slate-400" title="Belongs to another term, so it is not part of the current 100%">Other term</div>
  <div v-else class="min-w-[7.5rem]">
    <div class="flex items-center gap-2">
      <span class="tabular-nums text-sm font-medium text-slate-800">{{ weight === null ? '—' : weight.toFixed(2) + '%' }}</span>
      <button v-if="fn.weight_mode === 'locked'" type="button" :disabled="busy"
              class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600 hover:bg-indigo-50 hover:text-indigo-700"
              title="Fixed weight. Click to return to the automatic split." @click="emit('reset')">
        <LockClosedIcon class="w-3 h-3" /> {{ modeText }}
      </button>
      <span v-else class="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">{{ modeText }}</span>
    </div>
    <div class="mt-1 h-1 w-full rounded-full bg-slate-100 overflow-hidden">
      <div class="h-full rounded-full bg-indigo-500 transition-all duration-300" :style="{ width: Math.min(100, weight ?? 0) + '%' }" />
    </div>
  </div>
</template>
