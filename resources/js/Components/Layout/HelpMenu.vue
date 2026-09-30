<script setup>
import TopbarMenu from '@/Components/Layout/TopbarMenu.vue'
import {
  BookOpenIcon,
  BugAntIcon,
  QuestionMarkCircleIcon,
  ShieldCheckIcon,
} from '@heroicons/vue/24/outline'

const emit = defineEmits(['report-error'])

const links = [
  { label: 'Help documentation', hint: 'Guides for every module', href: () => route('docs.index'), icon: QuestionMarkCircleIcon },
  { label: 'QMS manuals', hint: 'Opens Google Drive', href: () => 'https://drive.google.com/drive/folders/16XAkvSwQCPquxuMtgFmEOWEMAeUfOqwL', icon: BookOpenIcon },
  { label: 'Data privacy policy', hint: null, href: () => route('privacy.index'), icon: ShieldCheckIcon },
]

const itemClass = 'group flex w-full items-start gap-3 px-3 py-2 text-left transition-colors hover:bg-slate-50 focus:bg-slate-50 focus:outline-none'
</script>

<template>
  <TopbarMenu width-class="w-64">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        data-menu-trigger
        class="inline-flex h-9 items-center gap-1.5 rounded-lg px-2 text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:px-2.5"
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
        v-for="link in links"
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
      <div class="my-1.5 border-t border-slate-100" role="separator"></div>
      <button type="button" :class="itemClass" @click="close(); emit('report-error')">
        <BugAntIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400 group-hover:text-indigo-600" />
        <span class="min-w-0">
          <span class="block text-sm font-medium text-slate-700">Report an error</span>
          <span class="block text-xs text-slate-400">Something not working? Tell the MIS team</span>
        </span>
      </button>
    </template>
  </TopbarMenu>
</template>
