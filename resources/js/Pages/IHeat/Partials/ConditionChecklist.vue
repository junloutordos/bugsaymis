<script setup>
// Component E: tick every condition that applied to you this cycle.
const props = defineProps({
  groups:     { type: Array, required: true },   // rubric.e
  modelValue: { type: Array, default: () => [] },
  disabled:   { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

function toggle(key) {
  const next = props.modelValue.includes(key) ? props.modelValue.filter((k) => k !== key) : [...props.modelValue, key]
  emit('update:modelValue', next)
}
</script>

<template>
  <div class="space-y-5">
    <div v-for="g in groups" :key="g.key">
      <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">
        {{ g.label }}<span v-if="g.points > 1" class="ml-1.5 normal-case tracking-normal text-slate-400">(counts double)</span>
      </h3>
      <ul class="mt-2 space-y-2">
        <li v-for="item in g.items" :key="item.key">
          <label class="flex cursor-pointer items-start gap-3 rounded-xl border-[1.5px] px-4 py-3 transition-colors focus-within:ring-2 focus-within:ring-indigo-500" :class="modelValue.includes(item.key) ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200 bg-white hover:border-slate-300'">
            <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="modelValue.includes(item.key)" :disabled="disabled" @change="toggle(item.key)">
            <span class="min-w-0">
              <span class="block text-sm font-semibold text-slate-900">{{ item.label }}</span>
              <span class="mt-0.5 block text-[13px] leading-relaxed text-slate-600">{{ item.definition }}</span>
              <span v-if="item.examples" class="mt-1 block text-xs text-slate-500"><span class="font-medium">Examples:</span> {{ item.examples }}</span>
            </span>
          </label>
        </li>
      </ul>
    </div>
  </div>
</template>
