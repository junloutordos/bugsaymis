<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Research Impact Details</h3>
    <p class="text-xs text-slate-500">This award is classified automatically by h-index at screening: 1&ndash;3 Emerging Researcher, 4&ndash;9 Established Researcher, 10+ Distinguished Researcher.</p>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">h-index</label>
        <input type="number" min="0" :value="modelValue.h_index" @input="update('h_index', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Google Scholar Profile URL</label>
        <input :value="modelValue.google_scholar_url" @input="update('google_scholar_url', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
  </div>
</template>
