<script setup>
defineProps({ node: { type: Object, required: true }, selected: { type: String, default: null } })
defineEmits(['select'])
defineOptions({ name: 'ChainTree' })

const summary = (node) => {
  if (node.key === 'supervisor') return "Each person's own supervisor"
  if (node.vacant) return 'No holder this term: rows pass up the chain'
  if (node.holders.length === 1) return node.holders[0]
  return node.holders.length ? `${node.holders.length} holders` : 'Each committee has its own'
}
</script>

<template>
  <div>
    <button
      type="button"
      class="inline-block max-w-full rounded-lg border px-3 py-2 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :class="[
        node.vacant ? 'border-amber-300 bg-amber-50' : 'border-slate-200 bg-white hover:border-slate-300',
        selected === node.key ? 'ring-2 ring-indigo-500' : '',
      ]"
      :aria-pressed="selected === node.key"
      @click="$emit('select', node.key)"
    >
      <span class="block break-words text-sm font-semibold text-slate-900">{{ node.title }}</span>
      <span class="block break-words text-xs" :class="node.vacant ? 'text-amber-700' : 'text-slate-500'">{{ summary(node) }}</span>
    </button>
    <ul v-if="node.children.length" class="ml-2 border-l border-slate-200 sm:ml-4">
      <li v-for="child in node.children" :key="child.key" class="relative py-1 pl-3 sm:pl-5">
        <span class="absolute left-0 top-6 w-3 border-t border-slate-200 sm:w-5" aria-hidden="true"></span>
        <ChainTree :node="child" :selected="selected" @select="$emit('select', $event)" />
      </li>
    </ul>
  </div>
</template>
