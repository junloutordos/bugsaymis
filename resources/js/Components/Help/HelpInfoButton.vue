<script setup>
// The "i" button. `topbar` sits in the admin topbar, `header` in the student portal header,
// `floating` is the fallback HelpHost shows on layout-less pages (kiosks, public forms).
// topbar and header show the "How this Module Works" label from lg up so it reads as a different thing
// from the neighbouring "Help" menu; below that they stay icon-only (36px / 32px, as before).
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
  topbar: 'relative inline-flex h-9 items-center justify-center gap-1.5 rounded-xl px-2 text-slate-500 transition-all duration-150 active:scale-95 hover:bg-indigo-50 hover:text-indigo-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 lg:px-2.5',
  header: 'relative inline-flex h-8 items-center justify-center gap-1.5 rounded-lg px-1.5 text-slate-500 transition-colors hover:bg-indigo-50 hover:text-indigo-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 lg:px-2.5',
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
    :aria-label="`How this Module Works: ${ctx.title}`"
    title="How this Module Works (press ?)"
    data-help-trigger
    @click="toggleGuide(ctx)"
  >
    <span class="relative inline-flex">
      <InformationCircleIcon class="h-5 w-5" />
      <span
        v-if="unseen && !guide.open"
        class="absolute -right-0.5 -top-0.5 flex h-2 w-2"
        aria-hidden="true"
      >
        <span class="absolute inline-flex h-full w-full rounded-full bg-indigo-400 opacity-75 motion-safe:animate-ping"></span>
        <span class="relative inline-flex h-2 w-2 rounded-full bg-indigo-500 ring-2 ring-white"></span>
      </span>
    </span>
    <span v-if="variant !== 'floating'" class="hidden whitespace-nowrap text-xs font-medium lg:inline">How this Module Works</span>
    <span v-if="unseen && !guide.open" class="sr-only">New guide available</span>
  </button>
</template>
