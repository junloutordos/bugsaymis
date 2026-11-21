<script setup>
import GenericGroupForm from '@/Components/Settings/GenericGroupForm.vue'

defineProps({ group: { type: Object, required: true } })
</script>

<template>
  <GenericGroupForm :group="group" />
</template>
