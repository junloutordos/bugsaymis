<script setup>
import { defineAsyncComponent, onBeforeUnmount, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { SparklesIcon } from '@heroicons/vue/24/outline'

const DynaPanel = defineAsyncComponent(() => import('./DynaPanel.vue'))
const page = usePage()
const open = ref(false)
const loaded = ref(false)

const toggle = () => { loaded.value = true; open.value = !open.value }
// Cmd/Ctrl+J opens Dyna from anywhere (preventDefault stops the browser's downloads shortcut).
const onKey = (e) => {
  if ((e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'j') {
    e.preventDefault()
    toggle()
  }
}
onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>

<template>
  <button
    v-if="page.component !== 'Atlas/Dyna'" type="button" :aria-expanded="open" aria-label="Ask Dyna (Ctrl or Cmd + J)" title="Ask Dyna (Ctrl/Cmd + J)"
    class="relative inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-indigo-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
    @click="toggle"
  ><SparklesIcon class="h-5 w-5" /></button>
  <DynaPanel v-if="loaded" :show="open" @close="open = false" />
</template>
