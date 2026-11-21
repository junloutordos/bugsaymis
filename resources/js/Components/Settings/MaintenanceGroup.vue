<script setup>
import GenericGroupForm from '@/Components/Settings/GenericGroupForm.vue'

defineProps({ group: { type: Object, required: true } })
defineEmits(['saved'])
</script>

<template>
  <GenericGroupForm :group="group" @saved="$emit('saved', $event)" />
</template>
