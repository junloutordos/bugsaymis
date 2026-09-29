import { RocketLaunchIcon, WrenchScrewdriverIcon, SparklesIcon } from '@heroicons/vue/24/outline'

// Shared between WhatsNewModal.vue and Pages/Changelog/Index.vue so a release's
// features/fixes/improvements always render with the same icon + color language
// wherever they're shown.
export const CHANGE_GROUPS = [
  { key: 'features',     label: 'Features',     icon: RocketLaunchIcon,      dot: 'bg-indigo-500' },
  { key: 'fixes',        label: 'Fixes',        icon: WrenchScrewdriverIcon, dot: 'bg-slate-400' },
  { key: 'improvements', label: 'Improvements', icon: SparklesIcon,          dot: 'bg-slate-300' },
]
