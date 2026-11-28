<script setup>
/* Steps for browsers that Atlas cannot install from a button. */
import { computed } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { usePwaInstall } from '@/Composables/usePwaInstall'
import { helpContent } from '@/Utils/pwaInstall.js'

const { mode, helpOpen, markInstalled, closeHelp } = usePwaInstall()
const help = computed(() => helpContent(mode.value, navigator.userAgent))

const alreadyInstalled = () => {
  markInstalled()
  closeHelp()
}
</script>

<template>
  <AppModal :show="helpOpen && !!help" :title="help?.title" size="sm" @close="closeHelp">
    <ol v-if="help?.steps" class="space-y-3">
      <li v-for="(step, i) in help.steps" :key="step.menu" class="flex items-center gap-3">
        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-sm font-semibold tabular-nums text-indigo-700" aria-hidden="true">{{ i + 1 }}</span>
        <p class="text-sm leading-7 text-slate-700">
          {{ step.lead }}
          <span class="ml-0.5 whitespace-nowrap rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 font-semibold text-slate-800">{{ step.menu }}</span>
        </p>
      </li>
    </ol>
    <p v-if="help?.text" class="text-sm leading-relaxed text-slate-700">{{ help.text }}</p>
    <p v-if="help?.note" class="mt-4 rounded-lg bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-500">{{ help.note }}</p>
    <template #footer>
      <AppButton v-if="mode === 'safari'" variant="ghost" @click="alreadyInstalled">Already installed</AppButton>
      <AppButton @click="closeHelp">Got it</AppButton>
    </template>
  </AppModal>
</template>
