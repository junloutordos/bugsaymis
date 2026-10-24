<script setup>
// The "i" button. `topbar` sits in the admin topbar, `header` in the student portal header,
// `floating` is the fallback HelpHost shows on layout-less pages (kiosks, public forms).
import { computed, onBeforeUnmount, onMounted } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { InformationCircleIcon } from '@heroicons/vue/24/outline'
import { guide, hasUnseen, inlineTriggers, toggleGuide } from '@/Composables/useHelpGuide'

const props = defineProps({
  variant: { type: String, default: 'topbar' }, // topbar | header | floating
})

const page = usePage()
const ctx = computed(() => page.props.help)
const unseen = computed(() => hasUnseen(ctx.value))

onMounted(() => { if (props.variant !== 'floating') inlineTriggers.value++ })
onBeforeUnmount(() => { if (props.variant !== 'floating') inlineTriggers.value-- })

const classes = computed(() => ({
  topbar: 'relative inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-indigo-50 hover:text-indigo-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
  header: 'relative inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-indigo-50 hover:text-indigo-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
  floating: 'fixed bottom-4 left-4 z-30 inline-flex h-11 w-11 items-center justify-center rounded-full bg-indigo-600 text-white shadow-lg ring-4 ring-white/80 transition-colors hover:bg-indigo-700 focus:outline-none focus-visible:ring-indigo-300 print:hidden',
}[props.variant]))
</script>

<template>
  <button
    v-if="ctx"
    type="button"
    :class="[classes, guide.open && variant !== 'floating' ? 'bg-indigo-50 text-indigo-600' : '']"
    aria-haspopup="dialog"
    aria-controls="help-guide-panel"
    :aria-expanded="guide.open"
    :aria-label="`How ${ctx.title} works`"
    title="How this page works (press ?)"
    data-help-trigger
    @click="toggleGuide(ctx)"
  >
    <InformationCircleIcon class="h-5 w-5" />
    <span
      v-if="unseen && !guide.open"
      class="absolute right-1.5 top-1.5 flex h-2 w-2"
      aria-hidden="true"
    >
      <span class="absolute inline-flex h-full w-full rounded-full bg-indigo-400 opacity-75 motion-safe:animate-ping"></span>
      <span class="relative inline-flex h-2 w-2 rounded-full bg-indigo-500 ring-2 ring-white"></span>
    </span>
    <span v-if="unseen && !guide.open" class="sr-only">New guide available</span>
  </button>
</template>
