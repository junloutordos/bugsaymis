<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import TopbarMenu from '@/Components/Layout/TopbarMenu.vue'
import { storageUrl } from '@/Composables/useStorage.js'
import { ArrowRightStartOnRectangleIcon, UserCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  user:     { type: Object, required: true },
  roleName: { type: String, default: 'Guest' },
})

const emit = defineEmits(['open-profile'])

const photoFailed = ref(false)
const photo = computed(() => storageUrl(props.user.profile_picture))
const initials = computed(() =>
  String(props.user.name ?? '?')
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0].toUpperCase())
    .join('') || '?'
)

const signOut = () => router.post(route('logout'))

const itemClass = 'flex w-full items-center gap-3 px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 focus:bg-slate-50 focus:outline-none'
</script>

<template>
  <TopbarMenu width-class="w-64">
    <template #trigger="{ open, toggle }">
      <button
        type="button"
        data-menu-trigger
        class="group flex min-w-0 items-center gap-2.5 rounded-xl px-1.5 py-1 transition-colors hover:bg-slate-100/80 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 md:px-2"
        :class="{ 'bg-slate-50': open }"
        aria-haspopup="menu"
        :aria-expanded="open"
        :aria-label="`Account menu for ${user.name}`"
        @click="toggle"
      >
        <img
          v-if="photo && !photoFailed"
          :src="photo"
          alt=""
          @error="photoFailed = true"
          class="h-8 w-8 shrink-0 rounded-full object-cover ring-2 ring-slate-200 transition group-hover:ring-indigo-300"
        />
        <span
          v-else
          class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700 ring-2 ring-slate-200 transition group-hover:ring-indigo-300"
          aria-hidden="true"
        >{{ initials }}</span>
        <span class="hidden min-w-0 text-left md:block">
          <span class="block truncate text-sm font-medium leading-none text-slate-800">{{ user.name }}</span>
          <span class="mt-0.5 block truncate text-[11px] leading-none text-slate-500">{{ roleName }}</span>
        </span>
      </button>
    </template>

    <template #default="{ close }">
      <div class="px-3 pb-2 pt-1.5">
        <p class="truncate text-sm font-semibold text-slate-800">{{ user.name }}</p>
        <p class="truncate text-xs text-slate-500">{{ roleName }}</p>
      </div>
      <div class="border-t border-slate-100 pt-1.5" role="separator"></div>
      <button type="button" :class="itemClass" @click="close(); emit('open-profile')">
        <UserCircleIcon class="h-4 w-4 shrink-0 text-slate-400" />
        My profile
      </button>
      <button type="button" :class="itemClass" @click="signOut">
        <ArrowRightStartOnRectangleIcon class="h-4 w-4 shrink-0 text-slate-400" />
        Sign out
      </button>
    </template>
  </TopbarMenu>
</template>
