<script setup>
import { nextTick, onMounted, ref, watch } from 'vue'

const props = defineProps({
  tabs: { type: Array, required: true }, // [{ key, label, icon?, count?, countTone? }]  countTone: slate (default) | amber | indigo
  modelValue: { type: String, required: true },
  variant: { type: String, default: 'line' }, // line (underline) | pills (segmented control)
})
defineEmits(['update:modelValue'])

// On a phone the row scrolls sideways; bring the selected tab into view (centred) instead of leaving it off-screen.
// Scrolls the row only, never the page.
const scroller = ref(null)
const reveal = () => nextTick(() => {
  const row = scroller.value
  const active = row?.querySelector('[aria-selected="true"]')
  if (!row || !active || row.scrollWidth <= row.clientWidth) return
  const offset = active.getBoundingClientRect().left - row.getBoundingClientRect().left
  row.scrollTo({ left: Math.max(0, row.scrollLeft + offset - (row.clientWidth - active.offsetWidth) / 2) })
})
watch(() => props.modelValue, reveal)
onMounted(reveal)
</script>

<template>
  <div>
    <!-- Segmented pills -->
    <div v-if="variant === 'pills'" ref="scroller" class="overflow-x-auto pb-0.5">
      <nav class="inline-flex min-w-max gap-1 rounded-xl bg-slate-100/80 p-1 ring-1 ring-inset ring-slate-200/60" role="tablist">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          role="tab"
          :aria-selected="modelValue === tab.key"
          :class="[
            'flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
            modelValue === tab.key
              ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200/80'
              : 'text-slate-500 hover:bg-white/60 hover:text-slate-800',
          ]"
          @click="$emit('update:modelValue', tab.key)"
        >
          <component :is="tab.icon" v-if="tab.icon" class="h-4 w-4" :class="modelValue === tab.key ? 'text-indigo-600' : ''" />
          {{ tab.label }}
          <span
            v-if="tab.count !== undefined && tab.count !== null"
            :class="[
              'rounded-full px-1.5 py-0.5 text-[11px] font-semibold leading-none tabular-nums',
              tab.countTone === 'amber' ? 'bg-amber-100 text-amber-700'
                : tab.countTone === 'indigo' ? 'bg-indigo-100 text-indigo-700'
                : 'bg-white text-slate-500 ring-1 ring-inset ring-slate-200',
            ]"
          >{{ tab.count }}</span>
        </button>
      </nav>
    </div>

    <!-- Underline (default) -->
    <div v-else ref="scroller" class="border-b border-slate-200 overflow-x-auto">
      <nav class="flex gap-1 -mb-px min-w-max" role="tablist">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          type="button"
          role="tab"
          :aria-selected="modelValue === tab.key"
          :class="[
            'flex items-center gap-2 rounded-t-lg px-4 py-2.5 text-sm font-medium border-b-2 transition-colors',
            modelValue === tab.key
              ? 'border-indigo-600 text-indigo-600'
              : 'border-transparent text-slate-500 hover:text-slate-700 hover:border-slate-300 hover:bg-slate-50',
          ]"
          @click="$emit('update:modelValue', tab.key)"
        >
          <component :is="tab.icon" v-if="tab.icon" class="h-4 w-4" />
          {{ tab.label }}
          <span
            v-if="tab.count !== undefined && tab.count !== null"
            :class="[
              'rounded-full px-1.5 py-0.5 text-[11px] font-semibold leading-none tabular-nums',
              tab.countTone === 'amber' ? 'bg-amber-100 text-amber-700'
                : tab.countTone === 'indigo' ? 'bg-indigo-100 text-indigo-700'
                : 'bg-slate-100 text-slate-500',
            ]"
          >{{ tab.count }}</span>
        </button>
      </nav>
    </div>
    <div :class="variant === 'pills' ? 'pt-4' : 'pt-5'">
      <slot :name="`tab-${modelValue}`">
        <slot />
      </slot>
    </div>
  </div>
</template>
