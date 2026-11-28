<script setup>
/* Corner offer to install Atlas as a desktop app. Not a modal, so it never stacks on the login pop-ups. */
import AppButton from '@/Components/AppButton.vue'
import { usePwaInstall } from '@/Composables/usePwaInstall'

const { mode, cardVisible, install, notNow, openHelp } = usePwaInstall()
</script>

<template>
  <Transition
    enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
    enter-from-class="translate-y-2 opacity-0"
    leave-active-class="transition duration-100 ease-in motion-reduce:transition-none"
    leave-to-class="opacity-0"
  >
    <div
      v-if="cardVisible"
      role="region"
      aria-labelledby="install-app-title"
      class="fixed bottom-24 right-4 z-20 w-80 max-w-[calc(100vw-2rem)] rounded-xl bg-white p-4 shadow-lg ring-1 ring-slate-200 print:hidden"
    >
      <div class="flex items-start gap-3">
        <img src="/images/pwa/icon-192.png?v=1" alt="" class="h-11 w-11 shrink-0 rounded-xl ring-1 ring-slate-200" />
        <div class="min-w-0">
          <p id="install-app-title" class="text-sm font-semibold text-indigo-900">Install Atlas on this computer</p>
          <p class="mt-0.5 text-sm text-slate-500">Open it from your desktop or Dock.</p>
        </div>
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
