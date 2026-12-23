<template>
  <!-- Styled by the print page's stylesheet -->
  <div class="pn-node">
    <div class="pn-row" :style="{ paddingLeft: depth * 14 + 'px' }">
      <span class="pn-badge" :style="{ background: typeColors[node.type] || '#f1f5f9', color: typeText[node.type] || '#475569' }">
        {{ node.type }}
      </span>
      <span class="pn-name">{{ node.name }}</span>
      <span v-if="node.short_name" class="pn-short">({{ node.short_name }})</span>
      <span class="pn-code">{{ node.code }}</span>
      <span v-if="node.current_head && node.current_head[0]" class="pn-head">
        {{ node.current_head[0].user?.name }}
      </span>
    </div>
    <PrintNode
      v-for="child in node.children ?? []"
      :key="child.id"
      :node="child"
      :depth="depth + 1"
      :type-colors="typeColors"
      :type-text="typeText"
    />
  </div>
</template>

<script setup>
defineOptions({ name: 'PrintNode' })
defineProps({
  node:       { type: Object, required: true },
  depth:      { type: Number, default: 0 },
  typeColors: { type: Object, default: () => ({}) },
  typeText:   { type: Object, default: () => ({}) },
})
</script>
