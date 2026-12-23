<script setup>
import { watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import InventoryFields from './InventoryFields.vue'
import { REASONS } from '@/Composables/pmsSheet.js'

const props = defineProps({
  show: Boolean,
  pmsId: { type: Number, required: true },
  items: { type: Array, default: () => [] },
  rooms: { type: Array, required: true },
})
const emit = defineEmits(['close', 'saved'])

const form = useForm({ reason: '', remarks: '', inventory_action: '', room_id: '' })

watch(() => props.show, (open) => {
  if (open) { form.reset(); form.clearErrors() }
})

function save() {
  form.transform((data) => ({
    ...data,
    equipment_ids: props.items.map((e) => e.id),
    inventory_action: data.inventory_action || null,
    room_id: data.room_id || null,
  })).post(route('ict-pms.equipment.remove', props.pmsId), {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => emit('saved'),
  })
}
</script>

<template>
  <AppModal :show="show" size="lg" title="Remove from this schedule"
    :subtitle="items.length === 1 ? items[0].description : `${items.length} items`" @close="emit('close')">
    <div class="space-y-4">
      <p class="text-sm text-slate-600">
        The item stops being due. Records already made are kept, the removal is noted on the printed form, and you can restore it.
      </p>
      <p v-if="form.errors.equipment_ids" class="text-xs text-danger-600">{{ form.errors.equipment_ids }}</p>
      <AppSelect v-model="form.reason" label="Reason" required placeholder="Select a reason" :error="form.errors.reason">
        <option v-for="(label, key) in REASONS" :key="key" :value="key">{{ label }}</option>
      </AppSelect>
      <AppTextarea v-model="form.remarks" :rows="2" :label="form.reason === 'other' ? 'Remarks (required)' : 'Remarks'" :error="form.errors.remarks" />
      <InventoryFields v-model:action="form.inventory_action" v-model:room-id="form.room_id" :errors="form.errors" :rooms="rooms" />
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton variant="danger" :loading="form.processing" :disabled="!form.reason" @click="save">Remove</AppButton>
    </template>
  </AppModal>
</template>
