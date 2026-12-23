<script setup>
import { CheckIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { MONTHS, cellFor } from '@/Composables/pmsSheet.js'

defineProps({
  items: { type: Array, required: true },
  scheduled: { type: Object, required: true },
  selected: { type: Set, required: true },
  canManage: { type: Boolean, default: false },
})
const emit = defineEmits(['toggle', 'mark', 'open'])

const chips = (eq, scheduled) => MONTHS
  .map((label, idx) => ({ label, idx, ...cellFor(eq, idx, scheduled) }))
  .filter((c) => c.state !== 'empty')
</script>

<template>
  <ul class="divide-y divide-slate-100">
    <li v-for="(eq, i) in items" :key="eq.id" class="p-4" :class="selected.has(eq.id) ? 'bg-indigo-50/60' : ''">
      <div class="flex items-start gap-3">
        <input v-if="canManage" type="checkbox" :aria-label="`Select ${eq.description}`" :checked="selected.has(eq.id)" @change="emit('toggle', eq.id)"
          class="mt-0.5 h-5 w-5 shrink-0 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        <button type="button" class="min-w-0 flex-1 text-left" @click="emit('open', eq)">
          <p class="text-sm font-medium text-slate-800 break-words">{{ i + 1 }}. {{ eq.description }}</p>
          <p class="mt-0.5 text-xs text-slate-500">{{ eq.room || 'No location' }}<template v-if="eq.category"> · {{ eq.category }}</template></p>
          <p v-if="eq.moved || (eq.status && eq.status !== 'Good Working')" class="mt-1 flex flex-wrap gap-1">
            <span v-if="eq.moved" class="rounded-full bg-warning-50 px-2 py-0.5 text-[11px] font-medium text-warning-700">Moved</span>
            <span v-if="eq.status && eq.status !== 'Good Working'" class="rounded-full bg-warning-50 px-2 py-0.5 text-[11px] font-medium text-warning-700">{{ eq.status }}</span>
          </p>
        </button>
      </div>
      <div class="mt-3 flex flex-wrap gap-2" :class="canManage ? 'pl-8' : ''">
        <button v-for="c in chips(eq, scheduled)" :key="c.idx" type="button"
          class="inline-flex min-h-11 items-center gap-1.5 rounded-lg px-3 text-xs font-medium"
          :class="{
            'bg-indigo-600 text-white': c.state === 'done',
            'bg-danger-50 text-danger-700 ring-1 ring-inset ring-danger-500/30': c.state === 'not_attended',
            'border border-dashed border-slate-300 text-slate-600': c.state === 'scheduled',
          }"
          :disabled="!canManage || !c.date || !!eq.removed" @click="emit('mark', eq, c.date)">
          {{ c.label }}
          <XMarkIcon v-if="c.state === 'not_attended'" class="h-4 w-4" />
          <CheckIcon v-else-if="c.state === 'done'" class="h-4 w-4" />
          <span v-else>· record</span>
        </button>
      </div>
    </li>
  </ul>
</template>
