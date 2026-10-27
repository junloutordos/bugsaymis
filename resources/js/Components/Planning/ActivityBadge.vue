<script setup>
import AppBadge from '@/Components/AppBadge.vue'
import { STATUS_META } from '@/Composables/planningFormat.js'

defineProps({ status: { type: String, required: true } })
</script>

<template>
  <AppBadge :color="STATUS_META[status]?.color ?? 'slate'">{{ STATUS_META[status]?.label ?? status }}</AppBadge>
</template>
