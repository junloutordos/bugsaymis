<script setup>
import { watch, onBeforeUnmount } from 'vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { stepUpOpen } from '@/Composables/useStepUp'

const props = defineProps({
  show:     { type: Boolean, default: false },
  title:    { type: String, default: '' },
  subtitle: { type: String, default: null },
  width:    { type: String, default: 'max-w-4xl' },
})
const emit = defineEmits(['close'])

// Esc cancels the step-up box when it is open; it must not also close the panel (and the form) behind it.
const onKey = (e) => { if (e.key === 'Escape' && !stepUpOpen.value) emit('close') }
watch(() => props.show, (open) => {
  document.removeEventListener('keydown', onKey)
  if (open) document.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150 ease-in"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div v-if="show" class="fixed inset-0 z-50 flex justify-end" role="dialog" aria-modal="true" :aria-label="title">
        <div class="absolute inset-0 bg-slate-900/40 backdrop-blur-sm" @click="emit('close')" />
        <div :class="['relative z-10 flex h-full w-full flex-col bg-white shadow-2xl ring-1 ring-slate-200', width]">
          <header class="flex items-start justify-between gap-4 border-b border-slate-100 px-6 py-5">
            <div class="min-w-0">
              <h2 class="font-heading text-base font-semibold text-slate-900 truncate">{{ title }}</h2>
              <p v-if="subtitle" class="mt-0.5 text-sm text-slate-500 truncate">{{ subtitle }}</p>
            </div>
            <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" aria-label="Close panel" @click="emit('close')">
              <XMarkIcon class="h-5 w-5" aria-hidden="true" />
            </button>
          </header>
          <div class="flex-1 overflow-y-auto px-6 py-5"><slot /></div>
          <footer v-if="$slots.footer" class="border-t border-slate-100 bg-slate-50/60 px-6 py-4"><slot name="footer" /></footer>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
