<script setup>
import GuideBlock from './blocks/GuideBlock.vue'
import FlowBlock from './blocks/FlowBlock.vue'
import TableBlock from './blocks/TableBlock.vue'
import MetricsBlock from './blocks/MetricsBlock.vue'
import ReportBlock from './blocks/ReportBlock.vue'

defineProps({ blocks: { type: Array, default: () => [] } })
const emit = defineEmits(['ask'])
const components = { guide: GuideBlock, flow: FlowBlock, table: TableBlock, metrics: MetricsBlock, report: ReportBlock }
</script>

<template>
  <div v-if="blocks.length" class="my-3 space-y-3">
    <component :is="components[b.type]" v-for="(b, i) in blocks.filter((x) => components[x.type])" :key="i" :block="b" @ask="(q) => emit('ask', q)" />
  </div>
</template>
