<script setup>
import { Link } from '@inertiajs/vue3'
import NotificationBell from '@/Components/NotificationBell.vue'
import HelpMenu from '@/Components/Layout/HelpMenu.vue'
import ThemeMenu from '@/Components/Layout/ThemeMenu.vue'
import HelpInfoButton from '@/Components/Help/HelpInfoButton.vue'
import UserMenu from '@/Components/Layout/UserMenu.vue'
import DynaLauncher from '@/Components/Dyna/DynaLauncher.vue'
import { Bars3Icon, ChatBubbleLeftRightIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

defineProps({
  title:           { type: String, default: '' },
  // Sidebar group that contains the current page (e.g. "Human Resources").
  context:         { type: String, default: '' },
  user:            { type: Object, required: true },
  roleName:        { type: String, default: 'Guest' },
  chatUnreadCount: { type: Number, default: 0 },
  sidebarOpen:     { type: Boolean, default: true },
  scrolled:        { type: Boolean, default: false },
})

const emit = defineEmits(['toggle-sidebar', 'report-error', 'open-profile'])

const iconButton = 'relative inline-flex h-9 w-9 items-center justify-center rounded-xl text-slate-500 transition-all duration-150 hover:bg-slate-100 hover:text-slate-800 active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 motion-reduce:transition-none motion-reduce:active:scale-100'
</script>

<template>
  <header
    :style="{ top: 'var(--imp-banner-h, 0px)' }"
    class="sticky top-0 z-20 h-14 border-b bg-white/80 px-4 backdrop-blur-xl backdrop-saturate-150 transition-shadow duration-200 md:px-6 lg:px-8"
    :class="scrolled ? 'border-slate-200 shadow-[0_8px_24px_-14px_rgba(15,23,42,0.22)]' : 'border-slate-200/70'"
  >
    <div class="flex h-full items-center justify-between gap-3">
      <div class="flex min-w-0 items-center gap-3">
        <button
          type="button"
          :class="iconButton"
          aria-label="Toggle sidebar"
          aria-controls="app-sidebar"
          :aria-expanded="sidebarOpen"
          @click="emit('toggle-sidebar')"
        >
          <Bars3Icon class="h-5 w-5" />
        </button>

        <nav v-if="title" aria-label="Current location" class="hidden min-w-0 md:block">
          <ol class="flex min-w-0 items-center gap-1.5 text-sm">
            <template v-if="context && context !== title">
              <li class="shrink-0 text-slate-400">{{ context }}</li>
              <li class="shrink-0 text-slate-300" aria-hidden="true"><ChevronRightIcon class="h-3 w-3" /></li>
            </template>
            <li class="truncate font-heading text-[15px] font-semibold tracking-tight text-slate-900" aria-current="page">{{ title }}</li>
          </ol>
        </nav>
      </div>

      <div class="flex min-w-0 items-center gap-0.5 sm:gap-1">
        <HelpInfoButton variant="topbar" />
        <ThemeMenu />
        <HelpMenu @report-error="emit('report-error')" />

        <span class="mx-1.5 hidden h-5 w-px bg-slate-200/80 sm:block" aria-hidden="true"></span>

        <NotificationBell v-if="user?.id" :user-id="user.id" />

        <Link :href="route('chat.index')" :class="iconButton" aria-label="Messenger">
          <ChatBubbleLeftRightIcon class="h-5 w-5" />
          <span
            v-if="chatUnreadCount > 0"
            class="absolute -right-0.5 -top-0.5 flex min-w-4 items-center justify-center rounded-full bg-amber-400 px-1 text-[10px] font-bold leading-4 text-slate-900 ring-2 ring-white"
          >
            {{ chatUnreadCount > 99 ? '99+' : chatUnreadCount }}<span class="sr-only"> unread messages</span>
          </span>
        </Link>

        <!-- Dyna sits between Messenger and the account menu. -->
        <DynaLauncher v-if="$page.props.dyna?.allowed" class="ml-1" />

        <span class="mx-1.5 hidden h-5 w-px bg-slate-200/80 sm:block" aria-hidden="true"></span>

        <UserMenu :user="user" :role-name="roleName" @open-profile="emit('open-profile')" />
      </div>
    </div>
  </header>
</template>
