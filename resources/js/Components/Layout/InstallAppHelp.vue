<script setup>
/* Steps for browsers that Atlas cannot install from a button. */
import { computed } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { usePwaInstall } from '@/Composables/usePwaInstall'

const { mode, helpOpen, markInstalled, closeHelp } = usePwaInstall()

const copy = {
  safari: "In Safari's menu bar, choose File, then Add to Dock. This needs macOS Sonoma or later. If you don't see it, use Chrome or Edge.",
  'chromium-manual': 'Atlas may already be installed. Check your Start menu or Applications. Otherwise, click the install icon in the address bar, or use the browser menu to install this page as an app.',
  unsupported: "This browser can't install Atlas. Open Atlas in Google Chrome or Microsoft Edge.",
}
const text = computed(() => copy[mode.value])

const alreadyInstalled = () => {
  markInstalled()
  closeHelp()
}
</script>

<template>
  <AppModal :show="helpOpen && !!text" title="Install Atlas on this computer" size="sm" @close="closeHelp">
    <p class="text-sm leading-relaxed text-slate-600">{{ text }}</p>
    <template #footer>
      <AppButton v-if="mode === 'safari'" variant="secondary" @click="alreadyInstalled">Already installed</AppButton>
      <AppButton @click="closeHelp">Close</AppButton>
    </template>
  </AppModal>
</template>
