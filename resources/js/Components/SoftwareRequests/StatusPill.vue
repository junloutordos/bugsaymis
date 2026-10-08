<script setup>
import { computed } from 'vue'
import AppBadge from '@/Components/AppBadge.vue'
import { STATUS_META } from './meta'

const props = defineProps({ status: { type: String, required: true } })
const meta = computed(() => STATUS_META[props.status] ?? { label: props.status, color: 'slate' })
</script>

<template>
  <AppBadge :color="meta.color">{{ meta.label }}</AppBadge>
</template>
