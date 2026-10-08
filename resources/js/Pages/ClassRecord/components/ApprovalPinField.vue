<script setup>
defineProps({
  modelValue: { type: String, default: '' },
  error: { type: String, default: '' },
})
defineEmits(['update:modelValue'])
</script>

<template>
  <div>
    <label class="mb-1 block text-xs font-semibold text-slate-500">Signature PIN</label>
    <input
      :value="modelValue"
      @input="$emit('update:modelValue', $event.target.value.replace(/\D/g, '').slice(0, 6))"
      type="password" inputmode="numeric" autocomplete="off" maxlength="6" placeholder="6-digit PIN"
      class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm tracking-widest focus:outline-none focus:ring-2 focus:ring-indigo-500" />
    <p v-if="error" class="mt-1 text-xs text-danger-600">{{ error }}</p>
  </div>
</template>
