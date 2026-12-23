<script setup>
import AppSelect from '@/Components/AppSelect.vue'
import { INVENTORY_ACTIONS } from '@/Composables/pmsSheet.js'

defineProps({
  form: { type: Object, required: true },
  rooms: { type: Array, required: true },
})
</script>

<template>
  <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-3">
    <AppSelect v-model="form.inventory_action" label="Also update the equipment inventory (optional)" :error="form.errors.inventory_action"
      placeholder="No, leave the inventory as it is">
      <option v-for="(label, key) in INVENTORY_ACTIONS" :key="key" :value="key">{{ label }}</option>
    </AppSelect>
    <AppSelect v-if="form.inventory_action === 'transfer'" v-model="form.room_id" label="New room" required placeholder="Select a room" :error="form.errors.room_id">
      <option v-for="r in rooms" :key="r.id" :value="r.id">{{ r.code || r.name }}</option>
    </AppSelect>
  </div>
</template>
