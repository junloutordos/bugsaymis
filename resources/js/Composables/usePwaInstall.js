// Imported for its side effect in app.js: the browser fires the install event once, often before any page mounts.
import { computed, markRaw, reactive, ref } from 'vue'
import { installMode, isDesktopTarget, shouldShowCard } from '@/Utils/pwaInstall.js'
import { createInstallController } from '@/Utils/pwaInstallController.js'
import { notifySuccess } from '@/Composables/useConfirm.js'

const hasWindow = typeof window !== 'undefined'

const browserStorage = {
  getItem: (key) => window.localStorage.getItem(key),
  setItem: (key, value) => window.localStorage.setItem(key, value),
}

const controller = createInstallController({
  storage: browserStorage,
  wrap: reactive,
  onInstalled: () => notifySuccess('Atlas is installed'),
})
const standalone = ref(false)
const helpOpen = ref(false)

if (hasWindow) {
  const display = window.matchMedia('(display-mode: standalone)')
  standalone.value = display.matches
  display.addEventListener?.('change', (e) => { standalone.value = e.matches })

  window.addEventListener('beforeinstallprompt', (event) => {
    // Phones, tablets and Linux keep the browser's own behaviour.
    if (isDesktopTarget(navigator.userAgent, navigator.maxTouchPoints)) controller.capture(markRaw(event))
  })
  window.addEventListener('appinstalled', () => controller.appInstalled())
}

const mode = computed(() => installMode({
  userAgent: hasWindow ? navigator.userAgent : '',
  maxTouchPoints: hasWindow ? navigator.maxTouchPoints : 0,
  standalone: standalone.value,
  hasPrompt: !!controller.state.promptEvent,
}))

const cardVisible = computed(() => shouldShowCard({
  mode: mode.value,
  dismissedUntil: controller.state.dismissedUntil,
  installed: controller.state.installed,
  now: Date.now(),
}))

export function usePwaInstall() {
  return {
    mode,
    cardVisible,
    helpOpen,
    install: controller.install,
    notNow: controller.notNow,
    markInstalled: controller.markInstalled,
    openHelp: () => { helpOpen.value = true },
    closeHelp: () => { helpOpen.value = false },
  }
}
