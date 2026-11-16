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
    :class="['group relative hidden h-10 items-center gap-2 rounded-full border bg-white py-1 pl-1 pr-3.5 shadow-[0_1px_2px_rgba(15,23,42,0.06)] transition-all duration-200 sm:inline-flex',
      'hover:-translate-y-px hover:border-sky-300 hover:shadow-[0_6px_16px_-6px_rgba(0,136,240,0.35)] active:translate-y-0 active:scale-[0.98] focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500 focus-visible:ring-offset-1',
      'motion-reduce:transition-none motion-reduce:hover:translate-y-0 motion-reduce:active:scale-100',
      open ? 'border-sky-300 shadow-[0_6px_16px_-6px_rgba(0,136,240,0.35)]' : 'border-slate-200']"
    @click="toggle"
  >
    <DynaIcon variant="chip" class="h-8 w-8" :state="iconState" :level="voice.state.value === 'speaking' ? voice.outLevel.value : voice.micLevel.value" />
    <span class="font-heading text-sm font-semibold tracking-tight text-slate-800">Dyna</span>
    <span v-if="chat.briefing.value.unseen && !open" class="absolute -right-0.5 -top-0.5 h-2.5 w-2.5 rounded-full bg-amber-400 ring-2 ring-white" aria-hidden="true" />
    <span v-if="chat.briefing.value.unseen && !open" class="sr-only">You have a briefing from Dyna</span>
  </button>
  <!-- Phones: a floating circle within thumb reach (the crowded top bar keeps its other icons). Teleported because the
       top bar's backdrop blur would otherwise become its containing block. The white ring is drawn as a border of the
       button itself (3px on a 56px circle, about 5%) so it stays perfectly concentric with the blue circle. -->
  <Teleport v-if="page.component !== 'Atlas/Dyna'" to="body">
    <button
      v-show="!open" type="button" aria-label="Ask Dyna"
      class="fixed bottom-[calc(1rem+env(safe-area-inset-bottom,0px))] right-4 z-40 flex h-[3.75rem] w-[3.75rem] items-center justify-center rounded-full border-[3px] border-white bg-white p-0 shadow-[0_6px_18px_-4px_rgba(0,104,214,0.45)] transition-transform active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500 focus-visible:ring-offset-2 sm:hidden"
      @click="toggle"
    >
      <DynaIcon variant="chip" class="!block h-full w-full" :state="iconState" :level="voice.state.value === 'speaking' ? voice.outLevel.value : voice.micLevel.value" />
      <span v-if="chat.briefing.value.unseen" class="absolute -right-0.5 -top-0.5 h-3 w-3 rounded-full bg-amber-400 ring-2 ring-white" aria-hidden="true" />
    </button>
  </Teleport>
  <DynaPanel v-if="loaded" :show="open" @close="close" />
</template>
