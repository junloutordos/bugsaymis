<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Patent / Utility Model / Industrial Design Details</h3>
    <div>
      <label class="text-sm font-medium text-slate-700">Type</label>
      <select :value="modelValue.invention_type" @change="update('invention_type', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
        <option value="" disabled>Select type</option>
        <option value="patent">Patent</option>
        <option value="utility_model">Utility Model</option>
        <option value="industrial_design">Industrial Design</option>
      </select>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Title</label>
      <input :value="modelValue.title" @input="update('title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Registration No.</label>
        <input :value="modelValue.registration_no" @input="update('registration_no', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Date Issued</label>
        <input type="date" :value="modelValue.date_issued" @input="update('date_issued', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Description</label>
      <textarea :value="modelValue.description" @input="update('description', $event.target.value)" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
  </div>
</template>
