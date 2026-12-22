<script setup>
import AppSelect from '@/Components/AppSelect.vue'
import { RATER_TYPES, needsReference } from '@/Utils/ratingChain.js'

/** "Who rates": a rater type and, when the type needs one, which designation, role or person. */
const props = defineProps({
  raterType: { type: String, default: '' },
  raterRef: { type: [String, Number], default: '' },
  options: { type: Object, required: true },
  errors: { type: Object, default: () => ({}) },
  label: { type: String, default: 'Rated by' },
  placeholder: { type: String, default: 'Choose who rates' },
})
const emit = defineEmits(['update:raterType', 'update:raterRef'])

const changeType = (value) => {
  emit('update:raterType', value)
  emit('update:raterRef', '')
}
</script>

<template>
  <div class="space-y-3">
    <AppSelect :model-value="props.raterType" :label="props.label" :placeholder="props.placeholder" :error="errors.rater_type" @update:model-value="changeType">
      <option v-for="type in RATER_TYPES" :key="type.value" :value="type.value">{{ type.label }}</option>
    </AppSelect>
    <AppSelect
      v-if="needsReference(props.raterType)"
      :model-value="String(props.raterRef ?? '')"
      :label="props.raterType === 'user' ? 'Person' : props.raterType === 'role' ? 'Role' : 'Designation'"
      :error="errors.rater_ref"
      @update:model-value="emit('update:raterRef', $event)"
    >
      <template v-if="props.raterType === 'role'">
        <option v-for="role in options.roles" :key="role" :value="role">{{ role }}</option>
      </template>
      <template v-else>
        <option v-for="item in props.raterType === 'user' ? options.users : options.designations" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
      </template>
    </AppSelect>
  </div>
</template>
