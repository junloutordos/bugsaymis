<script setup>
import { computed, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { usePwaInstall } from '@/Composables/usePwaInstall'
import TopbarMenu from '@/Components/Layout/TopbarMenu.vue'
import {
  AdjustmentsHorizontalIcon,
  BookOpenIcon,
  DocumentTextIcon,
  BugAntIcon,
  ChevronDownIcon,
  ComputerDesktopIcon,
  QuestionMarkCircleIcon,
  ShieldCheckIcon,
} from '@heroicons/vue/24/outline'

const emit = defineEmits(['report-error'])

const links = [
  { label: 'Help Center', hint: 'Guides for every module', href: () => route('docs.index'), icon: QuestionMarkCircleIcon },
  { label: 'Data privacy policy', hint: null, href: () => route('privacy.index'), icon: ShieldCheckIcon },
]

const qmsLinks = [
  { label: 'Campus QMS Manuals', href: 'https://drive.google.com/drive/folders/1Ih1R1s9bpLJxd-wFqPcVEqYTxBiim434' },
  { label: 'PSHS System QMS Manuals', href: 'https://drive.google.com/drive/folders/16XAkvSwQCPquxuMtgFmEOWEMAeUfOqwL' },
]

const qmsOpen = ref(false)

const page = usePage()

// Offered only once the campus has published them.
const policyLinks = computed(() => [
  page.props.policyLinks?.terms && { label: 'Terms of use', href: route('policies.terms'), icon: DocumentTextIcon },
  page.props.policyLinks?.choices && page.props.auth?.user?.isEmployee && { label: 'My privacy choices', href: route('policies.choices'), icon: AdjustmentsHorizontalIcon },
].filter(Boolean))

const { mode, install, openHelp } = usePwaInstall()
const canOfferInstall = computed(() => !!page.props.auth?.user?.isEmployee && mode.value !== 'hidden')
const installApp = () => (mode.value === 'prompt' ? install() : openHelp())

const itemClass = 'group flex w-full items-start gap-3 px-3 py-2 text-left transition-colors hover:bg-slate-50 focus:bg-slate-50 focus:outline-none'
</script>

<template>
  <TopbarMenu width-class="w-64">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        data-menu-trigger
        class="inline-flex h-9 items-center gap-1.5 rounded-xl px-2 text-slate-500 transition-all duration-150 hover:bg-slate-100 hover:text-slate-800 active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:px-2.5"
        :class="{ 'bg-slate-100 text-slate-700': open }"
        aria-haspopup="menu"
        :aria-expanded="open"
        @click="toggle"
      >
        <QuestionMarkCircleIcon class="h-5 w-5" />
        <span class="hidden text-xs font-medium lg:inline">Help</span>
      </button>
    </template>

    <template #default="{ close }">
      <a
        v-for="link in links.slice(0, 1)"
        :key="link.label"
        :href="link.href()"
        target="_blank"
        rel="noopener noreferrer"
        :class="itemClass"
        @click="close()"
      >
        <component :is="link.icon" class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="min-w-0">
          <span class="block text-sm font-medium text-slate-700">{{ link.label }}</span>
          <span v-if="link.hint" class="block text-xs text-slate-400">{{ link.hint }}</span>
        </span>
      </a>
      <button type="button" :class="itemClass" :aria-expanded="qmsOpen" @click="qmsOpen = !qmsOpen">
        <BookOpenIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="min-w-0 flex-1">
          <span class="block text-sm font-medium text-slate-700">QMS manuals</span>
          <span class="block text-xs text-slate-400">Opens Google Drive</span>
        </span>
        <ChevronDownIcon class="mt-1 h-4 w-4 shrink-0 text-slate-400 transition-transform" :class="{ 'rotate-180': qmsOpen }" />
      </button>
      <div v-if="qmsOpen" class="bg-slate-50/60 py-1">
        <a
          v-for="q in qmsLinks"
          :key="q.label"
          :href="q.href"
          target="_blank"
          rel="noopener noreferrer"
          class="block py-1.5 pl-10 pr-3 text-sm text-slate-600 transition-colors hover:bg-slate-100 hover:text-indigo-600 focus:bg-slate-100 focus:outline-none"
          @click="close()"
        >{{ q.label }}</a>
      </div>
      <a
        v-for="link in links.slice(1)"
        :key="link.label"
        :href="link.href()"
        target="_blank"
        rel="noopener noreferrer"
        :class="itemClass"
        @click="close()"
      >
        <component :is="link.icon" class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="min-w-0">
          <span class="block text-sm font-medium text-slate-700">{{ link.label }}</span>
          <span v-if="link.hint" class="block text-xs text-slate-400">{{ link.hint }}</span>
        </span>
      </a>
      <a v-for="link in policyLinks" :key="link.label" :href="link.href" :class="itemClass" @click="close()">
        <component :is="link.icon" class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="block text-sm font-medium text-slate-700">{{ link.label }}</span>
      </a>
      <button v-if="canOfferInstall" type="button" :class="itemClass" @click="close(); installApp()">
        <ComputerDesktopIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="min-w-0">
          <span class="block text-sm font-medium text-slate-700">Install desktop app</span>
          <span class="block text-xs text-slate-400">Open Atlas in its own window</span>
        </span>
      </button>
      <div class="my-1.5 border-t border-slate-100" role="separator"></div>
      <button type="button" :class="itemClass" @click="close(); emit('report-error')">
        <BugAntIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="min-w-0">
          <span class="block text-sm font-medium text-slate-700">Help &amp; Report</span>
          <span class="block text-xs text-slate-400">Something not working? We'll check it first</span>
        </span>
      </button>
    </template>
  </TopbarMenu>
</template>
