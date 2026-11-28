<script setup>
/* Steps for browsers that Atlas cannot install from a button. */
import { computed } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { usePwaInstall } from '@/Composables/usePwaInstall'
import { HELP_COPY } from '@/Utils/pwaInstall.js'

const { mode, helpOpen, markInstalled, closeHelp } = usePwaInstall()

const text = computed(() => HELP_COPY[mode.value])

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
