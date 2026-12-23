<script setup>
import AppSelect from '@/Components/AppSelect.vue'
import { INVENTORY_ACTIONS } from '@/Composables/pmsSheet.js'

defineProps({
  rooms: { type: Array, required: true },
  errors: { type: Object, default: () => ({}) },
})
const action = defineModel('action', { default: '' })
const roomId = defineModel('roomId', { default: '' })
</script>

<template>
  <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-3">
    <AppSelect v-model="action" label="Also update the equipment inventory (optional)" :error="errors.inventory_action"
      placeholder="No, leave the inventory as it is">
      <option v-for="(label, key) in INVENTORY_ACTIONS" :key="key" :value="key">{{ label }}</option>
    </AppSelect>
    <AppSelect v-if="action === 'transfer'" v-model="roomId" label="New room" required placeholder="Select a room" :error="errors.room_id">
      <option v-for="r in rooms" :key="r.id" :value="r.id">{{ r.code || r.name }}</option>
    </AppSelect>
  </div>
</template>
