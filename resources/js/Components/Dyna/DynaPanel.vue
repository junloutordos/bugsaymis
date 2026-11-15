<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { ArrowsPointingOutIcon, ClockIcon, PencilSquareIcon, XMarkIcon, ArrowLeftIcon } from '@heroicons/vue/24/outline'
import DynaIcon from './DynaIcon.vue'
import { useDynaChat } from '@/Composables/useDynaChat'
import DynaChat from './DynaChat.vue'
import DynaHistoryList from './DynaHistoryList.vue'

const props = defineProps({ show: { type: Boolean, default: false } })
const emit = defineEmits(['close'])

const chat = useDynaChat()
const showHistory = ref(false)
const chatRef = ref(null)
const closeBtn = ref(null)
const aside = ref(null)

// On phones the sheet is as tall as what is really visible, so the message box stays above the on-screen keyboard.
const viewportHeight = ref(null)
const syncViewport = () => { viewportHeight.value = window.innerWidth < 640 && window.visualViewport ? window.visualViewport.height : null }

const iconBtn = 'inline-flex h-11 w-11 items-center justify-center rounded-lg sm:h-8 sm:w-8 text-slate-500 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500'
// Keep Tab inside the open panel so keyboard users do not wander onto the page behind it.
const trap = (e) => {
  const nodes = [...(aside.value?.querySelectorAll('button, [href], input, textarea, select, [tabindex]:not([tabindex="-1"])') ?? [])].filter((n) => !n.disabled && n.offsetParent !== null)
  if (!nodes.length) return
  const first = nodes[0]
  const last = nodes[nodes.length - 1]
  if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
}
const onKey = (e) => { if (e.key === 'Escape' && props.show) emit('close') }
const expand = () => { emit('close'); router.visit(route('dyna.web.index')) }
const fresh = () => { chat.newChat(); showHistory.value = false; nextTick(() => chatRef.value?.focus()) }

watch(() => props.show, (v) => { if (v) { showHistory.value = false; nextTick(() => chatRef.value?.focus()) } })
onMounted(() => {
  document.addEventListener('keydown', onKey)
  syncViewport()
  window.visualViewport?.addEventListener('resize', syncViewport)
  window.addEventListener('orientationchange', syncViewport)
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKey)
  window.visualViewport?.removeEventListener('resize', syncViewport)
  window.removeEventListener('orientationchange', syncViewport)
})
</script>

<template>
  <Teleport to="body">
    <Transition name="dyna-slide">
      <div v-if="show" class="fixed inset-0 z-[60] flex justify-end" role="presentation">
        <div class="absolute inset-0 bg-slate-900/20 md:hidden" aria-hidden="true" @click="emit('close')" />
        <aside
          ref="aside"
          class="relative flex h-full w-full flex-col bg-white shadow-2xl ring-1 ring-slate-200 sm:w-[440px]"
          role="dialog" aria-modal="true" aria-label="Dyna assistant" @keydown.tab="trap"
          :style="{ top: 'var(--imp-banner-h, 0px)', height: viewportHeight ? `calc(${viewportHeight}px - var(--imp-banner-h, 0px))` : 'calc(100% - var(--imp-banner-h, 0px))' }"
        >
          <header class="flex h-14 shrink-0 items-center justify-between gap-2 border-b border-slate-200/70 px-3 pt-[env(safe-area-inset-top,0px)] sm:pt-0" :style="{ height: 'calc(3.5rem + env(safe-area-inset-top, 0px))' }">
            <div class="flex min-w-0 items-center gap-2">
              <button v-if="showHistory" type="button" :class="iconBtn" aria-label="Back to chat" @click="showHistory = false"><ArrowLeftIcon class="h-5 w-5" /></button>
              <DynaIcon v-else variant="chip" class="h-8 w-8" :state="chat.sending.value ? 'thinking' : 'idle'" />
              <h2 class="font-heading text-sm font-semibold text-slate-900">{{ showHistory ? 'Chat history' : 'Dyna' }}</h2>
            </div>
            <div class="flex items-center">
              <button type="button" :class="iconBtn" aria-label="New chat" @click="fresh"><PencilSquareIcon class="h-5 w-5" /></button>
              <button type="button" :class="iconBtn" aria-label="Chat history" :aria-pressed="showHistory" @click="showHistory = !showHistory"><ClockIcon class="h-5 w-5" /></button>
              <button type="button" :class="[iconBtn, 'hidden sm:inline-flex']" aria-label="Open full page" @click="expand"><ArrowsPointingOutIcon class="h-5 w-5" /></button>
              <button ref="closeBtn" type="button" :class="iconBtn" aria-label="Close Dyna" @click="emit('close')"><XMarkIcon class="h-5 w-5" /></button>
            </div>
          </header>

          <DynaHistoryList v-if="showHistory" class="pt-3" @picked="showHistory = false" />
          <DynaChat v-show="!showHistory" ref="chatRef" compact />
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.dyna-slide-enter-active, .dyna-slide-leave-active { transition: opacity 160ms ease; }
.dyna-slide-enter-active aside, .dyna-slide-leave-active aside { transition: transform 200ms ease; }
.dyna-slide-enter-from, .dyna-slide-leave-to { opacity: 0; }
.dyna-slide-enter-from aside, .dyna-slide-leave-to aside { transform: translateX(24px); }
@media (prefers-reduced-motion: reduce) {
  .dyna-slide-enter-active, .dyna-slide-leave-active, .dyna-slide-enter-active aside, .dyna-slide-leave-active aside { transition: none; }
}
</style>
