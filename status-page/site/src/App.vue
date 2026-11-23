<script setup>
// Placeholder shell for Task 6: wires the data layer. The real UI replaces this in Task 7.
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { startPolling } from './data/load.js'
import { mergeFeed } from './data/merge.js'

const raw = ref(null)
const vm = computed(() => (raw.value ? mergeFeed(raw.value.status, raw.value.incidents, raw.value.override) : null))
let stop
onMounted(() => { stop = startPolling((d) => { raw.value = d }) })
onUnmounted(() => stop?.())
</script>

<template>
  <main class="p-6 text-slate-900">
    <p v-if="!vm">Loading…</p>
    <p v-else>{{ vm.overall }}</p>
  </main>
</template>
