<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Innovation Details</h3>
    <div>
      <label class="text-sm font-medium text-slate-700">Title</label>
      <input :value="modelValue.title" @input="update('title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Description</label>
      <textarea :value="modelValue.description" @input="update('description', $event.target.value)" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Units Using It</label>
        <input type="number" min="1" :value="modelValue.units_using" @input="update('units_using', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Months In Use</label>
        <input type="number" min="1" :value="modelValue.months_in_use" @input="update('months_in_use', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
    <label class="flex items-center gap-2 text-sm">
      <input type="checkbox" :checked="modelValue.internal_development_certified" @change="update('internal_development_certified', $event.target.checked)" />
      This innovation was developed internally by PSHS-CRC personnel
    </label>
  </div>
</template>
