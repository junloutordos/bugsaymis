<script setup>
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import DynaIcon from './DynaIcon.vue'
import { useDynaVoice } from '@/Composables/useDynaVoice'
import { useDynaChat } from '@/Composables/useDynaChat'

const DynaPanel = defineAsyncComponent(() => import('./DynaPanel.vue'))
const page = usePage()
const open = ref(false)
const button = ref(null)
const loaded = ref(false)
const chat = useDynaChat()
const voice = useDynaVoice()
// The icon shows Dyna working: thinking while an answer is being written, speaking/listening during a voice session.
const iconState = computed(() => (voice.active.value ? (['speaking', 'listening', 'thinking'].includes(voice.state.value) ? voice.state.value : 'idle') : chat.sending.value ? 'thinking' : 'idle'))

// Closing returns focus to the button that opened Dyna.
const close = () => { open.value = false; nextTick(() => button.value?.focus()) }

const toggle = () => {
  loaded.value = true
  open.value = !open.value
  if (open.value) chat.markBriefingSeen()
}
// Cmd/Ctrl+J opens Dyna from anywhere (preventDefault stops the browser's downloads shortcut).
const onKey = (e) => {
  if ((e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'j') {
    e.preventDefault()
    toggle()
  }
}
onMounted(() => {
  document.addEventListener('keydown', onKey)
  chat.loadBriefing()
})
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>

<template>
  <button
    v-if="page.component !== 'Atlas/Dyna'" ref="button" type="button" :aria-expanded="open" aria-label="Ask Dyna (Ctrl or Cmd + J)" title="Ask Dyna (Ctrl/Cmd + J)"
    class="relative inline-flex h-9 w-9 items-center justify-center rounded-lg transition-transform hover:scale-105 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 motion-reduce:transition-none motion-reduce:hover:scale-100"
    @click="toggle"
  >
    <DynaIcon variant="chip" class="h-8 w-8" :state="iconState" :level="voice.state.value === 'speaking' ? voice.outLevel.value : voice.micLevel.value" />
    <span v-if="chat.briefing.value.unseen && !open" class="absolute -right-0.5 -top-0.5 h-2.5 w-2.5 rounded-full bg-amber-400 ring-2 ring-white" aria-hidden="true" />
    <span v-if="chat.briefing.value.unseen && !open" class="sr-only">You have a briefing from Dyna</span>
  </button>
  <DynaPanel v-if="loaded" :show="open" @close="close" />
</template>
