<script setup>
/* Corner offer to install Atlas as a desktop app. Not a modal, so it never stacks on the login pop-ups. */
import { XMarkIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import { usePwaInstall } from '@/Composables/usePwaInstall'
import { cardText } from '@/Utils/pwaInstall.js'

const { mode, cardVisible, install, notNow, openHelp } = usePwaInstall()
const text = cardText(navigator.userAgent)
</script>

<template>
  <Transition
    enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
    enter-from-class="translate-y-3 opacity-0"
    leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
    leave-to-class="translate-y-3 opacity-0"
  >
    <div
      v-if="cardVisible"
      role="region"
      aria-labelledby="install-app-title"
      class="fixed bottom-4 right-4 z-20 w-[22rem] max-w-[calc(100vw-2rem)] rounded-xl border border-slate-200 bg-white p-4 shadow-lg print:hidden"
    >
      <div class="flex items-start gap-3.5">
        <!-- the bare mark, nudged 3% left to sit optically centred (same as the app icon) -->
        <img src="/images/atlas-mark.png" alt="" class="h-12 w-12 shrink-0 -translate-x-[3%]" />
        <div class="min-w-0 flex-1">
          <p id="install-app-title" class="font-heading text-sm font-semibold text-indigo-900">Install Atlas on this computer</p>
          <p class="mt-1 text-sm leading-relaxed text-slate-600">{{ text }}</p>
        </div>
        <button type="button" class="-m-1 shrink-0 rounded-lg p-1 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" aria-label="Dismiss" @click="notNow">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>
      <div class="mt-3 flex justify-end gap-2">
        <AppButton variant="ghost" size="sm" @click="notNow">Not now</AppButton>
        <AppButton size="sm" @click="mode === 'prompt' ? install() : openHelp()">
          {{ mode === 'prompt' ? 'Install' : 'Show me how' }}
        </AppButton>
      </div>
    </div>
  </Transition>
</template>
